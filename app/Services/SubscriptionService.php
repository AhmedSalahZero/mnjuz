<?php

namespace App\Services;

use App\Helpers\Email;
use App\Http\Resources\SubscriptionPlanResource;
use App\Models\BillingCredit;
use App\Models\BillingInvoice;
use App\Models\BillingTaxRate;
use App\Models\BillingTransaction;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\TaxRate;
use App\Models\Team;
use App\Models\User;
use App\Resolvers\PaymentPlatformResolver;
use App\Services\Subscription\PlanUsage;
use App\Support\RequestLookupCache;
use Carbon\Carbon;
use DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class SubscriptionService
{
    /** مدّة ثبات رصيد الأيام الباقية المعروض عند التحويل إلى بوّابة الدفع. */
    private const QUOTE_VALID_SECONDS = 24 * 60 * 60;

    public static function isSubscriptionActive(string $organizationId)
    {
        $subscription = Subscription::where('organization_id', $organizationId)->first();

        /*if($subscription->status != 'trial'){
            $billingDetails = self::calculateSubscriptionBillingDetails($organizationId, $subscription->plan_id);

            if($billingDetails['accountBalance'] < 0){
                return false;
            }
        }*/
        if ($subscription && !$subscription->hasEnded()) {
            return true;
        }
    
        return false;
    }

    public static function store($request, $organizationId, $planId, $userId)
    {
        $billingDetails = self::calculateSubscriptionBillingDetails($organizationId, $planId);

        $response = false;

        if($billingDetails['amountDue'] == 0){
            self::createBillingInvoice($billingDetails, $organizationId, $planId, $userId);
        } else {
            if (empty($request->method)) {
                return (object) [
                    'success' => false,
                    'error' => __('Please select a payment method.'),
                ];
            }

            $resolver = new PaymentPlatformResolver();

            if (! $resolver->isSupported($request->method)) {
                Log::warning('Unsupported payment platform selected', [
                    'method' => $request->method,
                    'organization_id' => $organizationId,
                    'user_id' => $userId,
                ]);

                return (object) [
                    'success' => false,
                    'error' => __('The selected payment method is not available. Please choose another method or contact support.'),
                ];
            }

            try {
                $paymentPlatform = $resolver->resolveService($request->method);
            } catch (\Throwable $e) {
                Log::warning('Payment platform resolution failed', [
                    'method' => $request->method,
                    'organization_id' => $organizationId,
                    'user_id' => $userId,
                    'error' => $e->getMessage(),
                ]);

                return (object) [
                    'success' => false,
                    'error' => $e->getMessage(),
                ];
            }

            session()->put('paymentPlatform', $request->method);

            $amountDue = str_replace(',', '', $billingDetails['amountDue']);
            $amountDue = (float)$amountDue;
            $response = $paymentPlatform->handlePayment($amountDue, $request->plan, ['quote' => $billingDetails['quote']]);

            return $response;
        }
    }

    /**
     * تجديد الاشتراك من رصيد الحساب متى كفى الرصيد.
     *
     * @param  bool  $useSessionCoupon  هل يُحسب كوبون الجلسة؟ انظر renewEndedFromBalance.
     * @return \App\Models\BillingInvoice|false الفاتورة الصادرة، أو false إن لم يُجدَّد.
     */
    public static function activateSubscriptionIfInactiveAndExpiredWithCredits($organizationId, $userId = 0, bool $useSessionCoupon = true)
    {
        // فحص بلا قفل أولاً: المنشأة التي لا تُجدَّد لا تقفل صفّها مع كل طلب.
        $subscription = Subscription::where('organization_id', $organizationId)->first();

        if (!self::renewalDetails($subscription, $useSessionCoupon)) {
            return false;
        }

        // ثم قفل الصفّ وإعادة الفحص. بلا القفل يقرأ طلبان في اللحظة نفسها
        // الاشتراك منتهياً، فيُخصم ثمن الباقة مرّتين.
        //
        // الفحص الثاني على الصفّ المقفول نفسه: القراءة العادية داخل معاملة
        // خارجية قد تُعيد نسخة أقدم من القفل.
        $invoice = DB::transaction(function () use ($organizationId, $userId, $useSessionCoupon) {
            $locked = Subscription::where('organization_id', $organizationId)->lockForUpdate()->first();
            $billingDetails = self::renewalDetails($locked, $useSessionCoupon);

            return $billingDetails
                ? self::createBillingInvoice($billingDetails, $organizationId, $locked->plan_id, $userId)
                : null;
        });

        if (!$invoice) {
            return false;
        }

        $team = Team::where('organization_id', $organizationId)
            ->whereIn('role', ['owner', 'manager'])
            ->orderByRaw("FIELD(role, 'owner', 'manager')")
            ->first();
        $user = $team ? User::where('id', $team->user_id)->first() : null;
        $plan = SubscriptionPlan::where('id', $invoice->plan_id)->first();

        // التجديد تمّ وحُفظ؛ فشل البريد لا يصحّ أن يُلغيه.
        if ($user && $plan) {
            try {
                Email::sendSubscriptionEmail('Subscription Renewal', $user, $plan);
            } catch (\Throwable $e) {
                Log::warning('Subscription renewal email failed', [
                    'organization_id' => $organizationId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $invoice;
    }

    /**
     * تجديد تلقائي عند فتح صفحة، إن انتهى الاشتراك والرصيد يغطّيه.
     *
     * الأمر المجدوَل يجدّد كل دقيقة، وهذا لمن يفتح المنصة قبله.
     *
     * - كوبون الجلسة لا يُحسب: اختاره المستخدم لشراء باقة، لا لهذا التجديد.
     * - لا يرمي خطأً: الصفحة تبقى على مسارها المعتاد إن تعذّر التجديد.
     *
     * @return bool هل الاشتراك ساري الآن؟
     */
    public static function renewEndedFromBalance(int $organizationId): bool
    {
        try {
            $invoice = self::activateSubscriptionIfInactiveAndExpiredWithCredits($organizationId, 0, false);

            if ($invoice) {
                Log::info('Subscription renewed from account balance', [
                    'organization_id' => $organizationId,
                    'invoice_id' => $invoice->id,
                    'plan_id' => $invoice->plan_id,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Subscription renewal from balance failed', [
                'organization_id' => $organizationId,
                'error' => $e->getMessage(),
            ]);
        }

        // يُقرأ من جديد: قد يكون طلب آخر هو الذي جدّده.
        return self::isSubscriptionActive((string) $organizationId);
    }

    /** حساب تجديد الاشتراك، أو null إن لم يكن مستحقّاً أو لم يكفِ الرصيد. */
    private static function renewalDetails(?Subscription $subscription, bool $useSessionCoupon): ?array
    {
        // تُستدعى من أمر مجدوَل يمرّ على كل المنشآت، فصفّ ناقص عند واحدة
        // لا يصحّ أن يُسقط الدفعة كلّها.
        if (!$subscription || !$subscription->plan_id) {
            return null;
        }

        // الاشتراك السارِي لا يُجدَّد قبل أوانه — إلّا التجربة.
        //
        // كان الشرط `valid_until >= now()` وحده، فأي دفعة أثناء تجربة سارية
        // تسقط: ومن يشترك يفعل ذلك **قبل** انتهاء تجربته لا بعدها. النتيجة أن
        // الحالة الطبيعية كانت هي الحالة المرفوضة.
        //
        // بالثانية الكاملة كما يحسب PlanUsage::carryOver: التجديد في ثانية
        // الانتهاء نفسها كان يحمل استهلاك الشهر السابق إلى الجديد.
        if ($subscription->status !== 'trial' && !$subscription->hasEnded(now()->startOfSecond())) {
            return null;
        }

        // باقة محذوفة: لا سعر لها ولا مدّة، فلا تُجدَّد.
        if (!SubscriptionPlan::where('id', $subscription->plan_id)->exists()) {
            return null;
        }

        $billingDetails = self::calculateSubscriptionBillingDetails(
            $subscription->organization_id,
            $subscription->plan_id,
            null,
            $useSessionCoupon
        );

        return $billingDetails['amountDue'] == 0 ? $billingDetails : null;
    }

    /**
     * @param  int|null  $previousPlanId  الباقة التي كانت سارية حين تكتب البوّابة
     *                                    الجديدة قبل الدفع (Stripe بوضع الاشتراك،
     *                                    Pabbly). null = باقة الاشتراك الآن.
     * @param  array{at: int, credit: float, invoice_id: int}|null  $quote  انظر quotedCredit
     * @return \App\Models\BillingInvoice|null الفاتورة الصادرة إن صدرت.
     */
    public static function updateSubscriptionPlan($organizationId, $planId, $userId, ?string $couponCode = null, ?int $previousPlanId = null, ?array $quote = null)
    {
        $plan = SubscriptionPlan::where('id', $planId)->first();

        if (!$plan) {
            Log::error('Subscription activation aborted: plan not found', [
                'organization_id' => $organizationId,
                'plan_id' => $planId,
            ]);

            return null;
        }

        $billingDetails = self::calculateSubscriptionBillingDetails($organizationId, $planId, $couponCode, quote: $quote);

        // الخروج هنا يعني: أُخذ المال ولم تُسلَّم الخدمة. كان يمرّ بلا أثر —
        // لا سطر في السجلّ ولا تنبيه — فلا يُكتشف إلّا بشكوى العميل.
        if ($billingDetails['amountDue'] != 0) {
            Log::error('Subscription activation aborted: balance does not cover the plan', [
                'organization_id' => $organizationId,
                'plan_id' => $planId,
                'coupon_code' => $couponCode,
                'net_amount' => $billingDetails['netAmount'] ?? null,
                'account_balance' => $billingDetails['accountBalance'] ?? null,
                'amount_due' => $billingDetails['amountDue'],
                'setup_fee' => $billingDetails['setupFee'] ?? null,
            ]);

            return null;
        }

        $invoice = self::createBillingInvoice($billingDetails, $organizationId, $planId, $userId, $previousPlanId);

        $team = Team::where('organization_id', $organizationId)
            ->whereIn('role', ['owner', 'manager'])
            ->orderByRaw("FIELD(role, 'owner', 'manager')")
            ->first();
        $user = $team ? User::where('id', $team->user_id)->first() : null;

        if ($user) {
            try {
                Email::sendSubscriptionEmail('Subscription Plan Purchase', $user, $plan);
            } catch (\Throwable $e) {
                Log::warning('Subscription purchase email failed', [
                    'organization_id' => $organizationId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $invoice;
    }

    /** @param int|null $previousPlanId انظر updateSubscriptionPlan */
    public static function createBillingInvoice($billingDetails, $organizationId, $planId, $userId, ?int $previousPlanId = null)
    {
        return DB::transaction(function () use ($billingDetails, $organizationId, $planId, $userId, $previousPlanId) {
            $netAmount = str_replace(',', '', $billingDetails['netAmount']);
            $netAmount = (float)$netAmount;
            $totalTaxAmount = str_replace(',', '', $billingDetails['totalTaxAmount']);
            $totalTaxAmount = (float)$totalTaxAmount;
            $setupFee = str_replace(',', '', (string) ($billingDetails['setupFee'] ?? 0));
            $setupFee = (float) $setupFee;

            // خصم الكوبون كان يُطبَّق على المبلغ المستحق فقط دون أن يُسجَّل على
            // الفاتورة، فتبقى بقيمتها كاملة رغم أن العميل دفع أقل — يختلّ بذلك
            // رصيد حسابه بفارق الخصم، وتصدر فاتورته الرسمية بأكثر مما سدّد.
            $discount = str_replace(',', '', (string) ($billingDetails['coupon']['discount'] ?? 0));
            $discount = min((float) $discount, $netAmount);
            $chargedAmount = round($netAmount - $discount, 2);

            $invoice = BillingInvoice::create([
                'organization_id' => $organizationId,
                'plan_id' => $planId,
                'subtotal' => $netAmount,
                'setup_fee' => $setupFee,
                'coupon_id' => $billingDetails['coupon']['id'] ?? null,
                'coupon_amount' => $discount,
                'tax' => $totalTaxAmount,
                'tax_type' => $billingDetails['isTaxInclusive'] === true ? 'inclusive' : 'exclusive',
                'total' => $chargedAmount,
            ]);

            foreach($billingDetails['taxRates'] as $taxRate){
                $taxRateAmount = str_replace(',', '', $taxRate['amount']);
                $taxrate = BillingTaxRate::create([
                    'invoice_id' => $invoice->id,
                    'rate' => $taxRateAmount,
                    'amount' => $taxRate['percentage'],
                ]);
            }

            // استخدام الكوبون يُسجَّل ويُعدّ مع الفاتورة نفسها: مرّة لكل منشأة،
            // وquantity_redeemed يزيد فعلاً (كان لا يزيد في أيّ مسار حيّ).
            if (!empty($billingDetails['coupon']['id']) && $discount > 0) {
                app(\App\Services\Billing\CouponRedemptionService::class)->recordPlanRedemption(
                    (int) $billingDetails['coupon']['id'],
                    (int) $organizationId,
                    $userId !== null ? (int) $userId : null,
                    $invoice,
                    $discount
                );
            }

            // الحركة بالمبلغ المُحصَّل لا بقيمة الفاتورة قبل الخصم، وإلا بقي
            // رصيد العميل مديناً بفارق الكوبون فارتفع استحقاق التجديد التالي.
            $invoiceBillingTransaction = BillingTransaction::create([
                'organization_id' => $organizationId,
                'entity_type' => 'invoice',
                'entity_id' => $invoice->id,
                'description' => 'Invoice',
                'amount' => -$chargedAmount,
                'created_by' => $userId,
            ]);

            $creditNew = str_replace(',', '', (string) ($billingDetails['credit']['new'] ?? 0));
            $creditNew = (float) $creditNew;

            if (abs($creditNew) > 0) {
                BillingCredit::create([
                    'organization_id' => $organizationId,
                    'description' => 'Credit memo',
                    'amount' => abs($creditNew)
                ]);

                $creditBillingTransaction = BillingTransaction::create([
                    'organization_id' => $organizationId,
                    'entity_type' => 'credit',
                    'entity_id' => $invoice->id,
                    'description' => 'Credit memo',
                    'amount' => $creditNew,
                    'created_by' => $userId,
                ]);
            }

            //Update subscription
            $plan = SubscriptionPlan::where('id', $planId)->first();

            // الدفع يبدأ شهر الحدود من لحظته، ويحمل إليه ما زاد من الشهر
            // الجاري على نصيب أيامه إن كان الاشتراك سارياً (PlanUsage::carryOver).
            // البداية والنهاية من لحظة واحدة: شهر الاستهلاك ينتهي مع valid_until
            // بالضبط، ولا تمرّ بينهما ثوانٍ تمنحه رصيداً جديداً قبل التجديد.
            $paidAt = now();
            $startedAt = $paidAt->format('Y-m-d H:i:s');
            $carried = PlanUsage::carryOver((int) $organizationId, $startedAt, $previousPlanId);

            Subscription::where('organization_id', $organizationId)->update([
                'plan_id' => $planId,
                'start_date' => $startedAt,
                'valid_until' => date('Y-m-d H:i:s', strtotime('+1 ' . ($plan->period === 'monthly' ? 'month' : 'year'), $paidAt->getTimestamp())),
                'status' => 'active',
                'carried_usage' => $carried ? json_encode($carried) : null,
            ]);
            RequestLookupCache::forget('subscription:');

            return $invoice;
        });
    }

    /** @param array{at: int, credit: float, invoice_id: int}|null $quote انظر quotedCredit */
    public static function calculateSubscriptionBillingDetails($organizationId, $selectedPlanId, ?string $couponCode = null, bool $useSessionCoupon = true, ?array $quote = null)
    {
        $currentSubscription = Subscription::where('organization_id', $organizationId)->first();
        $subscriptionStatus = $currentSubscription->status;

        $selectedSubscriptionPlan = SubscriptionPlan::where('id', $selectedPlanId)->first();
        $isTaxInclusive = Setting::where('key', 'is_tax_inclusive')->first()->value === '1';

        $totalTaxPercentage = self::calculateTotalTaxPercentage();

        if($selectedSubscriptionPlan){
            $basePrice = ($subscriptionStatus == 'trial') ? $selectedSubscriptionPlan->price : $selectedSubscriptionPlan->price;
        } else {
            $basePrice = 0;
        }

        $grossAmount = $isTaxInclusive ? $basePrice - ($basePrice * $totalTaxPercentage / (100 + $totalTaxPercentage)) : $basePrice;

        $proratedCreditAmount = 0;
        $lastInvoice = null;

        if ($subscriptionStatus != 'trial') {
            // Calculate the unused amount for the current invoiced period as a credit to the user's account.
            // Setup fees are one-time and are not consumed by days, so exclude them from proration.
            $lastInvoice = BillingInvoice::where('organization_id', $organizationId)->orderBy('id', 'desc')->first();
            $lastInvoiceTotal = $lastInvoice
                ? max(0, (float) $lastInvoice->total - (float) $lastInvoice->setup_fee)
                : 0;
            $proratedAmount = self::quotedCredit($quote, $lastInvoice, $lastInvoiceTotal)
                ?? self::calculateProratedAmount($organizationId, $lastInvoiceTotal);

            //Calculate unutilized amount for current invoiced period
            $proratedCreditAmount = $proratedAmount;
        }

        //Get user's account credits and debits
        $accountBalance = BillingTransaction::where('organization_id', $organizationId)->sum('amount');
        $availableCredits = max(0, $accountBalance);
        $availableDebits = min(0, $accountBalance);

        // Calculate tax rates
        $taxCalculationResult = self::calculateTaxRates($grossAmount);

        // One-time setup fee: charged only on the organization's first ever paid subscription.
        // The signup subscription row never creates a BillingInvoice, so its absence is a reliable signal.
        $isFirstSubscription = !BillingInvoice::where('organization_id', $organizationId)->exists();
        $planMetadata = $selectedSubscriptionPlan ? (json_decode($selectedSubscriptionPlan->metadata, true) ?: []) : [];
        $setupFee = $isFirstSubscription ? (float) ($planMetadata['setup_fee'] ?? 0) : 0.0;

        // Calculate net amount after considering taxes (setup fee is a flat, untaxed one-time charge)
        $netAmount = $grossAmount + $taxCalculationResult['totalTaxAmount'] + $setupFee;

        // Calculate amount due considering credits, debits, taxes and the one-time setup fee.
        // Setup fee is added before subtracting the account balance so that, after payment is
        // recorded as a credit, the recomputed amountDue nets to 0 and the invoice is created.
        // السعر المستحقّ قبل خصم الرصيد. الخصم يُطبَّق عليه لا على ما تبقّى
        // بعد الرصيد.
        //
        // كان الترتيب معكوساً: يُطرَح الرصيد أوّلاً ثم تُحسب النسبة على الباقي —
        // فتتغيّر قيمة الخصم بتغيّر رصيد العميل. صاحب الرصيد الكبير ينال خصماً
        // ضئيلاً على نفس الباقة، والفاتورة تُصدَر بخصمٍ يخالف ما حُصِّل.
        //
        // ويؤكّده أن إصدار الفاتورة كان يفترض الترتيب الصحيح أصلاً:
        // chargedAmount = netAmount - discount. فالتصحيح يُوفّق بين الحسابين.
        $chargeableAmount = max(
            0,
            $grossAmount + $taxCalculationResult['totalTaxAmount'] + $setupFee - $proratedCreditAmount
        );

        $coupon = [];
        if ($chargeableAmount > 0) {
            // الكوبون الصريح يسبق الجلسة.
            //
            // الجلسة تحيا مع المتصفّح وتموت مع العودة من بوّابة الدفع، فالحساب
            // عند التفعيل كان يراها فارغة ويطلب السعر كاملاً بينما حُصِّل
            // المخفَّض — فيظهر فرقٌ يُسقط التفعيل بلا خطأ. تمريره صراحةً يجعل
            // الحسابين متطابقين مهما اختلف السياق.
            $couponCode = $couponCode ?: ($useSessionCoupon ? session('applied_coupon') : null);
            $couponData = \App\Models\Coupon::where('code', $couponCode)
                ->where('status', 'active')
                ->whereNull('deleted_at')
                ->first();

            // كوبون «إضافة دفعة» وحدها لا يخصم الباقة، وكوبونٌ استعملته المنشأة
            // مرّة لا يُعاد (مرّة لكل منشأة). الأقدم يبقى «plans» فيعمل كما كان.
            if ($couponData && (
                !\App\Services\Billing\CouponRedemptionService::appliesTo($couponData, \App\Models\CouponRedemption::CONTEXT_PLAN)
                || app(\App\Services\Billing\CouponRedemptionService::class)->usedBy($couponData, (int) $organizationId)
            )) {
                $couponData = null;
            }

            if ($couponData) {
                if (!\App\Services\Billing\CouponRedemptionService::isExhausted($couponData)) {
                    $discount = ($chargeableAmount * \App\Services\Billing\CouponRedemptionService::percentage($couponData)) / 100;
                    $discount = min($discount, $chargeableAmount);

                    $coupon = [
                        // المعرّف يُحفظ على الفاتورة، فبدونه لا يُعرف أي كوبون خُصم.
                        'id' => $couponData->id,
                        'code' => $couponData->code,
                        'type' => 'percentage',
                        'amount' => $couponData->percentage,
                        'discount' => number_format($discount, 2)
                    ];

                    $chargeableAmount = max(0, $chargeableAmount - $discount);
                }
            }
        }

        // الرصيد يُطرح أخيراً: هو تسديدٌ جزئي للسعر بعد الخصم لا وعاءٌ للخصم.
        $amountDue = max(0, $chargeableAmount - $accountBalance);

        $response = [
            'isTaxInclusive' => $isTaxInclusive,
            'basePrice' => number_format($basePrice, 2),
            'grossAmount' => number_format($grossAmount, 2),
            'taxRates' => $taxCalculationResult['taxRatesDetails'],
            'totalTaxAmount' => $taxCalculationResult['totalTaxAmount'],
            'netAmount' => number_format($netAmount, 2),
            'accountBalance' => number_format($accountBalance, 2),
            'credit' => [
                'available' => number_format($availableCredits, 2),
                'new' => number_format($proratedCreditAmount, 2),
                'total' => number_format($availableCredits + $proratedCreditAmount, 2)
            ],
            'debit' => [
                'available' => number_format($availableDebits, 2),
                'total' => number_format($availableDebits, 2)
            ],
            'coupon' => $coupon,
            'setupFee' => number_format($setupFee, 2),
            'isFirstSubscription' => $isFirstSubscription,
            'amountDue' => number_format($amountDue, 2),
            // يُحفظ مع نيّة الشراء ويعود مع الدفع (quotedCredit).
            'quote' => [
                'at' => now()->getTimestamp(),
                'credit' => (float) $proratedCreditAmount,
                'invoice_id' => (int) $lastInvoice?->id,
            ],
        ];

        return $response;
    }

    private static function calculateTotalTaxPercentage()
    {
        $activeTaxRates = TaxRate::where('status', 'active')->whereNull('deleted_at')->get();
        $totalTaxPercent = 0;

        foreach($activeTaxRates as $taxRate){
            $totalTaxPercent += $taxRate->percentage;
        }

        return $totalTaxPercent;
    }

    private static function calculateTaxRates($grossAmount)
    {
        $activeTaxRates = TaxRate::where('status', 'active')->whereNull('deleted_at')->get();
        $taxRatesDetails = [];
        $totalTaxAmount = 0;

        foreach($activeTaxRates as $taxRate){
            $taxAmount = $taxRate->percentage * $grossAmount / 100;
            $taxRatesDetails[] = array(
                'name' => $taxRate->name,
                'percentage' => $taxRate->percentage,
                'amount' => number_format($taxAmount, 2),
            );
            $totalTaxAmount += $taxAmount;
        }

        $response['taxRatesDetails'] = $taxRatesDetails;
        $response['totalTaxAmount'] = $totalTaxAmount;

        return $response;
    }

    /**
     * رصيد الأيام الباقية كما حُسب عند التحويل إلى بوّابة الدفع، أو null إن لم يصحّ.
     *
     * الرصيد ينقص كل منتصف ليل UTC. من بدأ الدفع 23:55 وأتمّه 00:05 كان رصيده
     * ينقص يوماً بينهما، فلا يكفي ما دفعه ولا تُفعَّل الباقة.
     *
     * - 24 ساعة فقط: لا يُدفع آخر الشهر بسعر أوّله.
     * - الفاتورة الأخيرة نفسها: التجديد أو الشراء بينهما يبدأ فترة جديدة.
     */
    private static function quotedCredit(?array $quote, ?BillingInvoice $lastInvoice, float $lastInvoiceTotal): ?float
    {
        if (!$quote || !$lastInvoice || $quote['invoice_id'] !== (int) $lastInvoice->id || $quote['credit'] < 0) {
            return null;
        }

        $age = now()->getTimestamp() - $quote['at'];

        if ($age < 0 || $age > self::QUOTE_VALID_SECONDS) {
            return null;
        }

        return min($quote['credit'], $lastInvoiceTotal);
    }

    private static function calculateProratedAmount($organizationId, $amount)
    {
        // Calculate the prorated amount based on the remaining days
        $periodInDays = self::subscriptionPeriodInDays($organizationId);

        if($periodInDays > 0){
            $amountPerDay = $amount / $periodInDays;
            $proratedAmount = $amountPerDay * self::subscriptionPeriodRemainingDays($organizationId);

            return $proratedAmount;
        }

        return 0;
    }

    private static function subscriptionPeriodInDays($organizationId)
    {
        $subscription = Subscription::where('organization_id', $organizationId)->first();
        // القيمتان الخام (UTC) كالأيام الباقية. الـ accessor بلا جلسة (webhook)
        // يعطي البداية UTC والنهاية بتوقيت المنشأة، فتختلف أيام الفترة والرصيد.
        $subscriptionStartDate = Carbon::parse($subscription->getRawOriginal('start_date'));
        $subscriptionEndDate = Carbon::parse($subscription->getRawOriginal('valid_until'));

        return $subscriptionStartDate->diffInDays($subscriptionEndDate);
    }

    private static function subscriptionPeriodRemainingDays($organizationId)
    {
        $subscription = Subscription::where('organization_id', $organizationId)->first();

        if ($subscription) {
            // القيمة الخام (UTC) كما هي now() أدناه. الـ accessor بتوقيت المنشأة:
            // نهاية 22:00 UTC تصير 01:00 من اليوم التالي في الرياض، فيُحسب يومٌ
            // باقٍ لاشتراك انتهى ويُضاف رصيده للعميل.
            $subscriptionEndDate = Carbon::parse($subscription->getRawOriginal('valid_until'))->endOfDay();
            
            if ($subscriptionEndDate->isPast()) {
                return 0;
            }

            return now()->endOfDay()->diffInDays($subscriptionEndDate);
        }
    
        return 0;
    }

    /**
     * الميزات المعدودة: مفتاحها في trial_limits.
     */
    private const COUNTED_FEATURES = [
        'canned_replies_limit' => 'automated_replies',
        'contacts_limit' => 'contacts',
        'campaign_limit' => 'campaigns',
        'message_limit' => 'messages',
        'team_limit' => 'users',
    ];

    /** عمر عدّ الرسائل المخزَّن — كما يفعل ProcessAutoReplyJob منذ زمن. */
    public const MESSAGE_USAGE_TTL = PlanUsage::MESSAGE_USAGE_TTL;

    public static function isSubscriptionFeatureLimitReached($organizationId, $feature)
    {
        $subscription = self::subscriptionWithPlan($organizationId);

        if (!$subscription) {
            return true;
        }

        if ($subscription->hasEnded()) {
            return true;
        }

        $subscriptionPlan = $subscription->plan;
        $featureLimit = null;

        if ($subscriptionPlan) {
            $subscriptionPlanLimits = json_decode($subscriptionPlan->metadata, true);

            if (!is_array($subscriptionPlanLimits) || !array_key_exists($feature, $subscriptionPlanLimits)) {
                return false;
            }

            $featureLimit = $subscriptionPlanLimits[$feature];
        }

        if (!isset(self::COUNTED_FEATURES[$feature])) {
            return false;
        }

        // الحدّ أولاً ثم العدّ: الباقة غير المحدودة (-1) لا تحتاج أن تعدّ شيئاً،
        // وكان العدّ يسبق المقارنة فيمسح رسائل المنشأة كلها بلا داعٍ.
        if ($subscription->status === 'trial' && !$subscription->hasEnded()) {
            $limit = optional(Setting::where('key', 'trial_limits')->first())->value;
            $usageLimit = $limit ? json_decode($limit, true)[self::COUNTED_FEATURES[$feature]] ?? '-1' : '-1';

            return $usageLimit == -1 ? false : self::featureUsage($organizationId, $feature, $subscription) >= $usageLimit;
        }

        if ($subscriptionPlan) {
            return $featureLimit == -1 ? false : self::featureUsage($organizationId, $feature, $subscription) >= $featureLimit;
        }

        return false;
    }

    /**
     * الاستهلاك الحالي لميزة معدودة: الرسائل والحملات في شهر الاشتراك الحالي
     * (من تاريخ الدفع)، والباقي إجمالاً. القواعد كلّها في PlanUsage.
     */
    private static function featureUsage($organizationId, string $feature, ?Subscription $subscription = null): int
    {
        return PlanUsage::used((int) $organizationId, $feature, $subscription);
    }

    /** مفتاح عدّ رسائل الشهر الحالي المخزَّن (دقيقة). */
    public static function messageUsageKey($organizationId): string
    {
        $subscription = Subscription::where('organization_id', $organizationId)->first();

        return PlanUsage::messageUsageKey(
            (int) $organizationId,
            $subscription ? PlanUsage::cycle($subscription)['start'] : now()
        );
    }

    /**
     * بلغت المنشأة حدّ رسائل شهرها واشتراكها فعّال؟
     *
     * لمنع الإرسال (EnsureMonthlyMessageLimit، الحملات، المسار المؤجَّل،
     * استبيان التقييم). الاشتراك المنتهي له فحوصه ورسالته، فلا يُخلط بالحدّ.
     */
    public static function hasReachedMonthlyMessageLimit(int $organizationId): bool
    {
        return self::isSubscriptionActive((string) $organizationId)
            && self::isSubscriptionFeatureLimitReached($organizationId, 'message_limit');
    }

    /**
     * اشتراك المنشأة مع باقته — مرّة واحدة لكل طلب ويب (RequestLookupCache).
     */
    public static function subscriptionWithPlan($organizationId): ?Subscription
    {
        return RequestLookupCache::remember(
            'subscription:' . (string) $organizationId,
            fn () => Subscription::with('plan')->where('organization_id', $organizationId)->first()
        );
    }

    /**
     * قيمة حدٍّ عدديّ في باقة المنشأة.
     *
     * isSubscriptionFeatureLimitReached تجيب «هل بلغنا الحدّ الآن؟»، وهذا لا
     * يكفي من يريد أن يضيف دفعة واحدة كبيرة — استيراد خمسين ألف جهة اتصال
     * يحتاج أن يعرف كم بقي. والقواعد هنا هي نفسها هناك.
     *
     * @return int|null null = بلا حدّ؛ 0 حين لا اشتراك أو انتهى (لا يُسمح بشيء).
     */
    public static function featureLimit($organizationId, string $feature): ?int
    {
        $trialKeys = [
            'contacts_limit' => 'contacts',
            'message_limit' => 'messages',
            'campaign_limit' => 'campaigns',
            'canned_replies_limit' => 'automated_replies',
            'team_limit' => 'users',
        ];

        $subscription = Subscription::where('organization_id', $organizationId)->first();

        if (!$subscription || $subscription->hasEnded()) {
            return 0;
        }

        if ($subscription->status === 'trial' && isset($trialKeys[$feature])) {
            $limits = json_decode((string) optional(Setting::where('key', 'trial_limits')->first())->value, true) ?: [];
            $limit = $limits[$trialKeys[$feature]] ?? -1;

            return (int) $limit === -1 ? null : max(0, (int) $limit);
        }

        return self::planFeatureLimit(SubscriptionPlan::find($subscription->plan_id), $feature);
    }

    /**
     * حدّ ميزة في باقة بعينها (بلا تجربة ولا انتهاء): null = بلا حدّ.
     *
     * featureLimit لاشتراك ساري، وPlanUsage::carryOver للباقة التي كانت سارية
     * قبل الدفع ولو كتبت البوّابة الجديدة قبله.
     */
    public static function planFeatureLimit(?SubscriptionPlan $plan, string $feature): ?int
    {
        $metadata = $plan ? (json_decode((string) $plan->metadata, true) ?: []) : [];

        if (!array_key_exists($feature, $metadata) || $metadata[$feature] === null || $metadata[$feature] === '') {
            return null;
        }

        return (int) $metadata[$feature] === -1 ? null : max(0, (int) $metadata[$feature]);
    }

    public static function isSubscriptionLimitReachedForInboundMessages($organizationId)
    {
        $subscription = Subscription::with('plan')->where('organization_id', $organizationId)->first();

        // If no subscription is found, assume the limit is reached
        if (!$subscription) {
            return true;
        }

        // If no subscription is found, assume the limit is reached
        if(isset($subscription->plan->metadata)){
            $subscriptionMetadata = json_decode($subscription->plan->metadata, true);
            
            // Check if receiving messages after expiration is allowed
            if(isset($subscriptionMetadata['receive_messages_after_expiration']) && $subscriptionMetadata['receive_messages_after_expiration']){
                return false;
            }
        }

        // Check if the subscription has expired
        if($subscription->hasEnded()){
            return true;
        }

        return false;
    }

    /**
     * Check if a plan feature flag is enabled for the organization (e.g. contact_categories_enabled).
     */
    public static function isSubscriptionFeatureEnabled(string $organizationId, string $featureKey): bool
    {
        $subscription = self::subscriptionWithPlan($organizationId);
        if (!$subscription || !$subscription->plan) {
            return false;
        }
        if ($subscription->hasEnded()) {
            return false;
        }
        $metadata = json_decode($subscription->plan->metadata, true);
        if (!is_array($metadata) || !array_key_exists($featureKey, $metadata)) {
            return false;
        }
        $value = $metadata[$featureKey];
        return $value === true || $value === 1 || $value === '1' || $value === 'enabled';
    }
}

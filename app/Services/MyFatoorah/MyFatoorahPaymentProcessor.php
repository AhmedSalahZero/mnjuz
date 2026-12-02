<?php

namespace App\Services\MyFatoorah;

use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\BillingTransaction;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MyFatoorahPaymentProcessor
{
    public function __construct(
        private readonly SubscriptionService $subscriptionService = new SubscriptionService(),
    ) {
    }

    /**
     * Record a verified payment and activate the subscription when applicable.
     */
    public function processVerifiedPayment(array $context): object
    {
        $paymentId = (string) ($context['payment_id'] ?? '');
        // فاتورة ماي فاتورة، لا صفّ في billing_invoices. كانت تُكتب في العمود
        // invoice_id فيحمل مفتاحاً أجنبياً لنظام آخر: كل بحث عن فاتورة الدفعة
        // يرجع فارغاً، فلا تصل الدفعة إلى منصة الفوترة أبداً.
        $gatewayInvoiceId = (string) ($context['gateway_invoice_id'] ?? $context['invoice_id'] ?? '');
        $amount = (float) ($context['amount'] ?? 0);
        $currency = (string) ($context['currency'] ?? MyFatoorahApiClient::resolveConfig()['currency']);
        $paymentMethod = (string) ($context['payment_method'] ?? '');
        $paymentStatus = (string) ($context['payment_status'] ?? 'paid');
        $organizationId = (int) ($context['organization_id'] ?? 0);
        $userId = (int) ($context['user_id'] ?? 0);
        $planId = $context['plan_id'] ?? null;
        $couponCode = $context['coupon_code'] ?? null;
        $topupCouponRef = $context['topup_coupon_ref'] ?? null;
        $quote = $context['quote'] ?? null;

        if ($paymentId === '' || $organizationId <= 0) {
            Log::warning('MyFatoorah payment context incomplete', $context);

            return (object) ['success' => false, 'message' => 'Incomplete payment context'];
        }

        if ($this->paymentAlreadyProcessed($paymentId, $gatewayInvoiceId)) {
            Log::info('MyFatoorah payment already processed', [
                'payment_id' => $paymentId,
                'gateway_invoice_id' => $gatewayInvoiceId,
            ]);

            return (object) ['success' => true, 'duplicate' => true];
        }

        DB::transaction(function () use (
            $paymentId,
            $gatewayInvoiceId,
            $amount,
            $currency,
            $paymentMethod,
            $paymentStatus,
            $organizationId,
            $userId,
            $planId,
            $couponCode,
            $topupCouponRef,
            $quote
        ) {
            $payment = BillingPayment::create([
                'organization_id' => $organizationId,
                'processor' => config('myfatoorah.processor'),
                'details' => $paymentId,
                'transaction_id' => $paymentId,
                'gateway_invoice_id' => $gatewayInvoiceId !== '' ? $gatewayInvoiceId : null,
                'payment_status' => $paymentStatus,
                'payment_method' => $paymentMethod !== '' ? $paymentMethod : null,
                'currency' => $currency,
                'amount' => $amount,
            ]);

            BillingTransaction::create([
                'organization_id' => $organizationId,
                'entity_type' => 'payment',
                'entity_id' => $payment->id,
                'description' => $this->buildDescription($paymentMethod),
                'amount' => $amount,
                'created_by' => $userId,
            ]);

            $isTopUpPayment = $planId === null || $planId === '' || $planId === 'topup';

            // خصم كوبون الشحن إلى الرصيد قبل التفعيل منه: اشتراك منتهٍ يتجدّد
            // من المدفوع والخصم معاً. مرّة واحدة مهما تكرّر التأكيد.
            if ($isTopUpPayment && $topupCouponRef) {
                app(\App\Services\Billing\CouponRedemptionService::class)
                    ->settleTopup($topupCouponRef, $organizationId, $payment->id, $amount, $userId);
            }

            $invoice = $isTopUpPayment
                ? $this->subscriptionService->activateSubscriptionIfInactiveAndExpiredWithCredits($organizationId, $userId)
                : $this->subscriptionService->updateSubscriptionPlan($organizationId, (int) $planId, $userId, $couponCode, quote: $quote);

            // الفاتورة تصدر بعد الدفعة في نفس المعاملة، فنربطها الآن. بلا ذلك
            // تبقى الدفعة بلا فاتورة فلا تُرحَّل إلى منصة الفوترة.
            if ($invoice instanceof BillingInvoice) {
                $payment->invoice_id = $invoice->id;
                $payment->save();

                return;
            }

            // شحن الرصيد لا يُصدر فاتورة، وهذا صحيح لا عطل.
            //
            // الدفعة بلا خطة تنشّط الاشتراك إن كان منتهياً — فتُصدر فاتورة —
            // وإلّا تُضاف إلى رصيد الحساب وحده (قيدها في billing_transactions
            // هو ما يُحتسب منه الرصيد). فمن دفع مرّتين في دقيقة: الأولى جدّدت
            // والثانية شحنت رصيداً. تسجيلها خطأً يُطلق تنبيهاً عن حالة سليمة
            // ويُغرق السجلّ فيضيع الخطأ الحقيقي بينه.
            $isTopUp = $planId === null || $planId === '' || $planId === 'topup';

            if ($isTopUp) {
                Log::info('Payment credited to account balance without an invoice', [
                    'payment_id' => $payment->id,
                    'organization_id' => $organizationId,
                    'amount' => $amount,
                    'currency' => $currency,
                ]);

                return;
            }

            // أمّا شراء خطة بلا فاتورة فعطلٌ حقيقي: المال دخل والخدمة لم
            // تُسلَّم. كان هذا يمرّ صامتاً فلا يُكتشف إلّا حين يشتكي العميل —
            // وكثيرون لا يشتكون.
            Log::error('Payment processed without producing an invoice', [
                'payment_id' => $payment->id,
                'organization_id' => $organizationId,
                'plan_id' => $planId,
                'coupon_code' => $couponCode,
                'amount' => $amount,
                'currency' => $currency,
                'gateway_invoice_id' => $gatewayInvoiceId,
            ]);
        });

        return (object) ['success' => true, 'duplicate' => false];
    }

    public function buildCustomerReference(int $organizationId, int $userId, mixed $planId = null): string
    {
        $planSegment = $planId === null ? 'topup' : (string) $planId;

        return "{$organizationId}_{$userId}_{$planSegment}";
    }

    public function parseCustomerReference(?string $reference): array
    {
        if (empty($reference)) {
            return [
                'organization_id' => null,
                'user_id' => null,
                'plan_id' => null,
            ];
        }

        $parts = explode('_', $reference);

        return [
            'organization_id' => isset($parts[0]) ? (int) $parts[0] : null,
            'user_id' => isset($parts[1]) ? (int) $parts[1] : null,
            'plan_id' => isset($parts[2]) && $parts[2] !== 'topup' ? $parts[2] : null,
        ];
    }

    public function buildSendPaymentPayload(float $amount, int $organizationId, int $userId, mixed $planId = null, array $context = []): array
    {
        $config = MyFatoorahApiClient::resolveConfig();
        $user = User::find($userId);

        $planSegment = $planId === null ? 'topup' : (string) $planId;
        $reference = $this->buildCustomerReference($organizationId, $userId, $planId);
        $mobile = $this->normalizeMobileNumber($user?->phone);

        return [
            'InvoiceValue' => round($amount, 2),
            'DisplayCurrencyIso' => $config['currency'],
            'CustomerName' => trim(($user?->first_name ?? '') . ' ' . ($user?->last_name ?? '')) ?: 'Customer',
            'CustomerEmail' => $user?->email ?: 'customer@example.com',
            'CustomerMobile' => $mobile,
            'MobileCountryCode' => '966',
            'CustomerReference' => $reference,
            'UserDefinedField' => json_encode([
                'organization_id' => $organizationId,
                'user_id' => $userId,
                'plan_id' => $planSegment,
                'requested_amount' => round($amount, 2),
                'requested_currency' => $config['currency'],
                // الكوبون يُحفظ مع نيّة الشراء لا في الجلسة.
                //
                // السعر يُحسب مرّتين: هنا عند التحويل إلى البوّابة، وثانيةً عند
                // العودة لتفعيل الاشتراك. والكوبون كان يُقرأ من الجلسة، والعودة
                // من البوّابة قد تصل بلا جلسة — فيختلف الحسابان: يُحصَّل مبلغ
                // مخفَّض ثم يُطلَب الكامل، فيبدو العميل مديناً بالفرق ويسقط
                // التفعيل صامتاً. حِفظه هنا يجعل الحسابين يريان الشيء نفسه.
                // كوبون صفحة الباقات للباقات وحدها: كان يُحمَل في الشحن أيضاً
                // فيُطبَّق على تجديدٍ لم يُدفع به.
                'coupon_code' => $planId !== null ? (session('applied_coupon') ?: null) : null,
                // حجز كوبون «إضافة دفعة»: يُسوّى خصمُه بعد التأكيد.
                'topup_coupon_ref' => $context['coupon_ref'] ?? null,
                // رصيد الأيام الباقية الذي خُصم من السعر، لشراء الباقة وحده.
                'quote' => $planId !== null ? ($context['quote'] ?? null) : null,
            ]),
            'CallBackUrl' => url('/payment/myfatoorah/success'),
            'ErrorUrl' => url('/payment/myfatoorah/error'),
            'Language' => $config['language'],
            'NotificationOption' => 'LNK',
            'InvoiceItems' => [
                [
                    'ItemName' => $planId ? 'Subscription Plan' : 'Account Top-up',
                    'Quantity' => 1,
                    'UnitPrice' => round($amount, 2),
                ],
            ],
        ];
    }

    /**
     * @deprecated Use buildSendPaymentPayload() — ExecutePayment requires PaymentMethodId.
     */
    public function buildExecutePaymentPayload(float $amount, int $organizationId, int $userId, mixed $planId = null): array
    {
        return $this->buildSendPaymentPayload($amount, $organizationId, $userId, $planId);
    }

    private function normalizeMobileNumber(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        if (str_starts_with($digits, '966')) {
            $digits = substr($digits, 3);
        }

        $digits = ltrim($digits, '0');

        return substr($digits, 0, 11) ?: '500000000';
    }

    private function paymentAlreadyProcessed(string $paymentId, string $gatewayInvoiceId): bool
    {
        return BillingPayment::where('processor', config('myfatoorah.processor'))
            ->where(function ($query) use ($paymentId, $gatewayInvoiceId) {
                $query->where('details', $paymentId)
                    ->orWhere('transaction_id', $paymentId);

                // إعادة محاولة الدفع تُنتج PaymentId جديداً تحت نفس فاتورة
                // البوابة، فالمطابقة عليها تمنع تسجيل الدفعة مرتين.
                if ($gatewayInvoiceId !== '') {
                    $query->orWhere('gateway_invoice_id', $gatewayInvoiceId);
                }
            })
            ->exists();
    }

    private function buildDescription(?string $paymentMethod): string
    {
        $label = 'MyFatoorah Payment';

        if (!empty($paymentMethod)) {
            $label .= ' (' . $paymentMethod . ')';
        }

        return $label;
    }
}

<?php

namespace Tests\Feature\Subscription;

use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\BillingTransaction;
use App\Models\Coupon;
use App\Models\PaymentGateway;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\TaxRate;
use App\Services\SubscriptionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\MobileApi\MobileChannelsTestCase;

/**
 * السعر المعروض عند التحويل إلى البوّابة هو السعر عند عودة الدفع.
 *
 * كان رصيد الأيام الباقية يُحسب مرّتين. عميل ضغط الدفع 23:55 UTC ودفع 00:05:
 * نقص رصيده يوماً بينهما، فلم يكفِ المدفوع ولم تُفعَّل الباقة.
 */
class UpgradeQuoteTest extends MobileChannelsTestCase
{
    private SubscriptionPlan $pro;

    /** @var array<string, array<string, mixed>> الفواتير المفتوحة لدى البوّابة */
    private array $gateway = [];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Setting::updateOrCreate(['key' => 'is_tax_inclusive'], ['value' => '1']);
        PaymentGateway::updateOrCreate(['name' => 'MyFatoorah'], [
            'is_active' => 1,
            'metadata' => json_encode([
                'api_key' => 'test', 'webhook_secret' => 'secret', 'currency' => 'SAR',
                'base_url' => 'https://gateway.test',
            ]),
        ]);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/v2/SendPayment')) {
                $id = 'P' . (count($this->gateway) + 1);
                $this->gateway[$id] = $request->data();

                return Http::response(['IsSuccess' => true, 'Data' => ['InvoiceId' => $id, 'InvoiceURL' => 'https://gateway.test/' . $id]]);
            }

            $id = $request->data()['Key'];
            $sent = $this->gateway[$id];

            return Http::response(['IsSuccess' => true, 'Data' => [
                'InvoiceId' => 'I' . $id,
                'InvoiceStatus' => 'Paid',
                'CustomerReference' => $sent['CustomerReference'],
                'UserDefinedField' => $sent['UserDefinedField'],
                'InvoiceValue' => $sent['InvoiceValue'],
                'InvoiceTransactions' => [['PaymentId' => $id, 'PaymentGateway' => 'mada', 'TransactionStatus' => 'Succss']],
            ]]);
        });

        $this->plan->update(['price' => 575]);
        $this->pro = SubscriptionPlan::create(['name' => 'Pro', 'price' => 1300, 'period' => 'monthly', 'status' => 'active', 'metadata' => '{}']);
        $this->paidPeriod('2026-12-10 12:00:00', '2027-01-10 12:00:00');
        $this->owner->forceFill(['current_web_organization_id' => $this->organization->id])->save();
    }

    private function paidPeriod(string $start, string $end, float $total = 575): void
    {
        BillingInvoice::where('organization_id', $this->organization->id)->delete();
        BillingInvoice::create([
            'organization_id' => $this->organization->id, 'plan_id' => $this->plan->id,
            'subtotal' => $total, 'tax_type' => 'inclusive', 'total' => $total,
        ]);
        Subscription::where('organization_id', $this->organization->id)->update([
            'plan_id' => $this->plan->id, 'status' => 'active', 'start_date' => $start, 'valid_until' => $end,
        ]);
    }

    private function at(string $time): static
    {
        $this->travelTo(Carbon::parse($time));

        return $this;
    }

    /** يضغط المالك الدفع في صفحة الباقات. */
    private function quote(?SubscriptionPlan $plan = null, array $session = []): string
    {
        $this->actingAs($this->owner, 'user')
            ->withSession(array_merge(['current_organization' => $this->organization->id], $session))
            ->postJson('/subscription', ['plan' => ($plan ?? $this->pro)->id, 'method' => 'MyFatoorah', 'redirect_json' => true])
            ->assertOk()->assertJsonPath('success', true);

        return array_key_last($this->gateway);
    }

    /** عودة المتصفّح من البوّابة. */
    private function payByBrowser(string $id): void
    {
        $this->get('/payment/myfatoorah/success?paymentId=' . $id)->assertOk();
    }

    /** إشعار البوّابة: بلا جلسة ولا مستخدم. */
    private function payByWebhook(string $id): void
    {
        auth('user')->logout();
        $this->flushSession();
        $body = ['Event' => ['Name' => 'PAYMENT_STATUS_CHANGED'], 'Data' => [
            'Invoice' => ['Id' => 'I' . $id], 'Transaction' => ['PaymentId' => $id, 'Status' => 'SUCCESS'],
            'Amount' => ['Value' => '1', 'Currency' => 'SAR'],
        ]];
        $signature = base64_encode(hash_hmac('sha256', "{$id},I{$id},SUCCESS,1,SAR", 'secret', true));

        $this->postJson('/webhook/myfatoorah', $body, ['myfatoorah-signature' => $signature])->assertOk();
    }

    private function changeQuote(string $id, mixed $quote): void
    {
        $intent = json_decode($this->gateway[$id]['UserDefinedField'], true);
        $intent['quote'] = $quote;
        $this->gateway[$id]['UserDefinedField'] = json_encode($intent);
    }

    private function amount(string $id): float
    {
        return (float) $this->gateway[$id]['InvoiceValue'];
    }

    private function planId(): int
    {
        return (int) Subscription::where('organization_id', $this->organization->id)->value('plan_id');
    }

    private function balance(): float
    {
        return round((float) BillingTransaction::where('organization_id', $this->organization->id)->sum('amount'), 2);
    }

    private function invoices(): int
    {
        return BillingInvoice::where('organization_id', $this->organization->id)->count();
    }

    private function assertActivated(string $id): void
    {
        $this->assertSame($this->pro->id, $this->planId());
        $this->assertSame(2, $this->invoices());
        $this->assertSame(0.0, $this->balance());
        $payment = BillingPayment::where('transaction_id', $id)->sole();
        $this->assertSame((string) BillingInvoice::latest('id')->value('id'), (string) $payment->invoice_id);
    }

    /** المال وصل ولم تُفعَّل الباقة: الدفعة مسجّلة والمبلغ رصيد. */
    private function assertOnlyCredited(string $id): void
    {
        $this->assertSame($this->plan->id, $this->planId());
        $this->assertSame(1, $this->invoices());
        $this->assertSame(1, BillingPayment::where('transaction_id', $id)->count());
        $this->assertSame($this->amount($id), $this->balance());
    }

    // ------------------------------------------------- عبور منتصف الليل

    /** @dataProvider returns */
    public function test_an_upgrade_paid_after_midnight_is_activated(string $paidAt, string $pay): void
    {
        $id = $this->at('2026-12-23 23:55:00')->quote();
        $this->assertSame(966.13, $this->amount($id));

        $this->at($paidAt)->{$pay}($id);

        $this->assertActivated($id);
    }

    public static function returns(): array
    {
        return [
            'browser, before midnight' => ['2026-12-23 23:58:00', 'payByBrowser'],
            'browser, after midnight' => ['2026-12-24 00:05:00', 'payByBrowser'],
            'webhook, after midnight' => ['2026-12-24 00:05:00', 'payByWebhook'],
        ];
    }

    public function test_an_upgrade_started_from_the_api_is_activated_after_midnight(): void
    {
        $this->at('2026-12-23 23:55:00');
        $this->owner->forceFill(['current_mobile_organization_id' => $this->organization->id])->save();
        \Laravel\Sanctum\Sanctum::actingAs($this->owner);
        $this->withSession(['current_organization' => $this->organization->id])
            ->postJson('/api/payments/myfatoorah/init', ['plan_id' => $this->pro->id])
            ->assertOk()->assertJsonPath('success', true);
        $id = array_key_last($this->gateway);

        $this->at('2026-12-24 00:05:00')->payByBrowser($id);

        $this->assertActivated($id);
    }

    /** تجديد مبكر للباقة نفسها. */
    public function test_renewing_the_same_plan_early_is_activated_after_midnight(): void
    {
        $id = $this->at('2026-12-23 23:55:00')->quote($this->plan);

        $this->at('2026-12-24 00:05:00')->payByBrowser($id);

        $this->assertSame(2, $this->invoices());
        $this->assertSame(0.0, $this->balance());
        $this->assertSame('2027-01-24 00:05:00', Subscription::where('organization_id', $this->organization->id)->first()->getRawOriginal('valid_until'));
    }

    public function test_an_upgrade_is_activated_when_the_subscription_ended_before_the_payment(): void
    {
        $this->paidPeriod('2026-11-24 00:02:00', '2026-12-24 00:02:00');
        $id = $this->at('2026-12-23 23:55:00')->quote();
        $this->assertSame(1280.83, $this->amount($id));

        $this->at('2026-12-24 00:05:00')->payByBrowser($id);

        $this->assertActivated($id);
    }

    /** @dataProvider couponPrices */
    public function test_an_upgrade_with_a_coupon_is_activated_after_midnight(float $price): void
    {
        $this->pro->update(['price' => $price]);
        Coupon::create(['code' => 'TEN', 'name' => 'TEN', 'percentage' => 10, 'quantity' => 10, 'quantity_redeemed' => 0, 'status' => 'active', 'applies_to' => 'plans']);
        $id = $this->at('2026-12-23 23:55:00')->quote(null, ['applied_coupon' => 'TEN']);

        $this->at('2026-12-24 00:05:00')->payByWebhook($id);

        $this->assertSame($this->pro->id, $this->planId());
        $this->assertSame(2, $this->invoices());
    }

    public static function couponPrices(): array
    {
        return ['1300' => [1300], '999.99' => [999.99], '1234.56' => [1234.56]];
    }

    public function test_an_upgrade_with_exclusive_tax_is_activated_after_midnight(): void
    {
        Setting::updateOrCreate(['key' => 'is_tax_inclusive'], ['value' => '0']);
        TaxRate::create(['name' => 'VAT', 'percentage' => 15, 'status' => 'active']);
        $id = $this->at('2026-12-23 23:55:00')->quote();

        $this->at('2026-12-24 00:05:00')->payByWebhook($id);

        $this->assertActivated($id);
    }

    public function test_a_yearly_subscription_is_upgraded_after_midnight(): void
    {
        $this->paidPeriod('2026-02-09 13:17:39', '2027-02-09 10:17:39', 6900);
        $this->pro->update(['price' => 13000]);
        $id = $this->at('2026-12-23 23:55:00')->quote();

        $this->at('2026-12-24 00:05:00')->payByWebhook($id);

        $this->assertActivated($id);
    }

    // ------------------------------------------------- حدود السعر

    public function test_the_price_holds_for_24_hours(): void
    {
        $id = $this->at('2026-12-22 23:55:00')->quote();

        $this->at('2026-12-23 23:55:00')->payByWebhook($id);

        $this->assertActivated($id);
    }

    public function test_the_price_is_calculated_again_after_24_hours(): void
    {
        $id = $this->at('2026-12-22 23:55:00')->quote();

        $this->at('2026-12-23 23:55:01')->payByWebhook($id);

        $this->assertOnlyCredited($id);
    }

    /** @dataProvider badQuotes */
    public function test_a_missing_or_wrong_quote_is_ignored_and_the_payment_is_recorded(mixed $quote): void
    {
        $id = $this->at('2026-12-23 23:55:00')->quote();
        $this->changeQuote($id, $quote);

        $this->at('2026-12-24 00:05:00')->payByWebhook($id);

        $this->assertOnlyCredited($id);
    }

    public static function badQuotes(): array
    {
        $at = Carbon::parse('2026-12-23 23:55:00', 'UTC')->getTimestamp();

        return [
            'opened before the deploy' => [null],
            'text' => ['x'],
            'incomplete' => [['at' => $at]],
            'lists inside' => [['at' => [$at], 'credit' => [1], 'invoice_id' => [1]]],
            'another invoice' => [['at' => $at, 'credit' => 333.87, 'invoice_id' => 999999]],
        ];
    }

    public function test_a_negative_credit_is_ignored(): void
    {
        $id = $this->at('2026-12-23 23:55:00')->quote();
        $quote = json_decode($this->gateway[$id]['UserDefinedField'], true)['quote'];
        $this->changeQuote($id, array_merge($quote, ['credit' => -50]));

        $this->at('2026-12-23 23:58:00')->payByWebhook($id);

        $this->assertActivated($id);
    }

    public function test_a_subscription_without_an_end_is_upgraded_after_midnight(): void
    {
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => null]);
        $id = $this->at('2026-12-23 23:55:00')->quote();
        $this->assertSame(1300.0, $this->amount($id));

        $this->at('2026-12-24 00:05:00')->payByWebhook($id);

        $this->assertActivated($id);
        $this->assertSame(0, BillingTransaction::where('entity_type', 'credit')->count());
    }

    public function test_a_quote_from_the_future_is_ignored(): void
    {
        $id = $this->at('2026-12-23 23:55:00')->quote();
        $quote = json_decode($this->gateway[$id]['UserDefinedField'], true)['quote'];
        $this->changeQuote($id, array_merge($quote, ['at' => Carbon::parse('2026-12-24 00:05:01')->getTimestamp()]));

        $this->at('2026-12-24 00:05:00')->payByWebhook($id);

        $this->assertOnlyCredited($id);
    }

    public function test_the_credit_is_never_more_than_the_last_invoice(): void
    {
        $id = $this->at('2026-12-23 23:55:00')->quote();
        $quote = json_decode($this->gateway[$id]['UserDefinedField'], true)['quote'];
        $this->changeQuote($id, array_merge($quote, ['credit' => 99999]));

        $this->at('2026-12-24 00:05:00')->payByWebhook($id);

        $this->assertSame(575.0, (float) BillingTransaction::where('entity_type', 'credit')->sum('amount'));
    }

    // ------------------------------------------------- فاتورة بين السعر والدفع

    /** الرصيد جدّد الباقة بين السعر والدفع: رصيد السعر القديم لا يُستعمل. */
    public function test_a_renewal_between_the_price_and_the_payment_uses_the_new_period(): void
    {
        $this->paidPeriod('2026-11-23 12:00:00', '2026-12-23 12:00:00');
        BillingTransaction::create(['organization_id' => $this->organization->id, 'entity_type' => 'payment', 'entity_id' => 1, 'description' => 'x', 'amount' => 575, 'created_by' => 1]);
        $id = $this->at('2026-12-23 11:59:00')->quote();
        $this->assertSame(725.0, $this->amount($id));

        $this->at('2026-12-23 12:01:00')->artisan('subscriptions:renew-from-credits')->assertSuccessful();
        $this->at('2026-12-23 12:05:00')->payByWebhook($id);

        $this->assertSame($this->pro->id, $this->planId());
        $this->assertSame(3, $this->invoices());
        $this->assertSame(0.0, $this->balance());
    }

    /** سعران مفتوحان دُفعا: الثاني يُحسب من الباقة التي اشتراها الأوّل. */
    public function test_the_second_of_two_paid_prices_does_not_reuse_the_old_credit(): void
    {
        $this->at('2026-12-23 23:50:00');
        $first = $this->quote();
        $second = $this->quote($this->plan);

        $this->at('2026-12-23 23:55:00')->payByWebhook($first);
        $this->at('2026-12-24 00:05:00')->payByWebhook($second);

        $credits = BillingTransaction::where('entity_type', 'credit')->orderBy('id')->pluck('amount')->map(fn ($a) => (float) $a)->all();
        $this->assertSame(333.87, $credits[0]);
        // 30 يوماً من 31 من باقة 1300 التي دُفعت قبل دقائق.
        $this->assertSame(1258.06, $credits[1]);
    }

    // ------------------------------------------------- ما لا يتغيّر

    public function test_the_browser_and_the_webhook_record_one_payment(): void
    {
        $id = $this->at('2026-12-23 23:55:00')->quote();

        $this->at('2026-12-24 00:05:00')->payByBrowser($id);
        $this->payByWebhook($id);

        $this->assertActivated($id);
    }

    public function test_a_top_up_carries_no_quote(): void
    {
        $this->at('2026-12-23 23:55:00');
        $payload = app(\App\Services\MyFatoorah\MyFatoorahPaymentProcessor::class)
            ->buildSendPaymentPayload(900, $this->organization->id, $this->owner->id, null, ['quote' => ['at' => 1, 'credit' => 1, 'invoice_id' => 1]]);

        $this->assertNull(json_decode($payload['UserDefinedField'], true)['quote'] ?? null);
    }

    /** النيّة حقل واحد لدى البوّابة، فلا تطول. */
    public function test_the_stored_intent_stays_short(): void
    {
        Coupon::create(['code' => str_repeat('C', 14), 'name' => 'c', 'percentage' => 10, 'quantity' => 10, 'quantity_redeemed' => 0, 'status' => 'active', 'applies_to' => 'plans']);
        $id = $this->at('2026-12-23 23:55:00')->quote(null, ['applied_coupon' => str_repeat('C', 14)]);

        $this->assertLessThan(400, strlen($this->gateway[$id]['UserDefinedField']));
    }
}

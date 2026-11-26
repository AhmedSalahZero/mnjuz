<?php

namespace Tests\Feature\Billing;

use App\Models\Chat;
use App\Models\Organization;
use App\Models\PaymentGateway;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\Subscription\PlanUsage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\MobileApi\MobileChannelsTestCase;

/**
 * بوّابتان تكتبان الباقة الجديدة قبل أن يُحسب الدفع: Stripe بوضع الاشتراك
 * (checkout.session.completed ثم invoice.paid) وPabbly. المحمول من الشهر
 * الجاري يُقاس بحدّ الباقة التي كانت سارية، لا بالجديدة.
 *
 * الشهر 1 نوفمبر ← 1 ديسمبر، والدفع في يومه العاشر (ثلثه). الباقة السارية
 * 300 رسالة (نصيبها 100)، والجديدة 1000 (نصيبها 333). استُهلك 250: يُحمل
 * 150 بالسارية، ولا شيء بالجديدة.
 */
class GatewayPlanSwitchCarryTest extends MobileChannelsTestCase
{
    private SubscriptionPlan $bigger;

    protected function planMetadata(): array
    {
        return array_merge(parent::planMetadata(), ['message_limit' => 300, 'campaign_limit' => 30]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Cache::flush();
        Setting::updateOrCreate(['key' => 'is_tax_inclusive'], ['value' => '0']);
        $this->travelTo('2026-11-11 12:00:00');
        Subscription::where('organization_id', $this->organization->id)->update([
            'start_date' => '2026-11-01 12:00:00',
            'valid_until' => '2026-12-01 12:00:00',
        ]);
        $this->bigger = SubscriptionPlan::create([
            'name' => 'Bigger',
            'price' => 0,
            'period' => 'monthly',
            'metadata' => json_encode(array_merge(parent::planMetadata(), ['message_limit' => 1000, 'campaign_limit' => 100])),
        ]);

        $contact = $this->whatsappContact();
        Chat::insert(array_map(fn () => [
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'contact_id' => $contact->id,
            'wam_id' => 'wamid.' . Str::random(16),
            'type' => 'outbound',
            'status' => 'delivered',
            'metadata' => '{}',
            'created_at' => '2026-11-10 12:00:00',
        ], range(1, 250)));
    }

    private function messagesUsed(): int
    {
        Cache::flush();

        return PlanUsage::used($this->organization->id, 'message_limit');
    }

    private function stripe(array $event): void
    {
        $payload = json_encode(['id' => 'evt_' . Str::random(8), 'object' => 'event'] + $event);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_test');

        (new \App\Services\StripeService())->handleWebhook(Request::create('/webhook/stripe', 'POST', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            'CONTENT_TYPE' => 'application/json',
        ], $payload));
    }

    private function stripeGateway(): void
    {
        PaymentGateway::create(['name' => 'Stripe', 'metadata' => json_encode(['secret_key' => 'sk_test_x', 'webhook_secret' => 'whsec_test'])]);
    }

    private function invoicePaid(): void
    {
        $this->stripe(['type' => 'invoice.paid', 'data' => ['object' => [
            'object' => 'invoice', 'id' => 'in_' . Str::random(8), 'customer' => 'cus_1', 'total' => 0,
        ]]]);
    }

    private function organizationMetadata(): array
    {
        return json_decode((string) Organization::find($this->organization->id)->metadata, true) ?: [];
    }

    public function test_a_stripe_plan_switch_measures_the_carry_with_the_previous_plan(): void
    {
        $this->stripeGateway();

        $this->stripe(['type' => 'checkout.session.completed', 'data' => ['object' => [
            'object' => 'checkout.session',
            'mode' => 'subscription',
            'customer' => 'cus_1',
            'metadata' => [
                'organization_id' => (string) $this->organization->id,
                'user_id' => (string) $this->owner->id,
                'plan_id' => (string) $this->bigger->id,
            ],
        ]]]);
        $this->assertSame($this->bigger->id, (int) Subscription::where('organization_id', $this->organization->id)->value('plan_id'));

        $this->invoicePaid();

        $this->assertSame(150, $this->messagesUsed());
        $this->assertArrayNotHasKey('plan_before_checkout', $this->organizationMetadata());
    }

    private function checkoutFor(int $planId): void
    {
        $this->stripe(['type' => 'checkout.session.completed', 'data' => ['object' => [
            'object' => 'checkout.session',
            'mode' => 'subscription',
            'customer' => 'cus_1',
            'metadata' => [
                'organization_id' => (string) $this->organization->id,
                'user_id' => (string) $this->owner->id,
                'plan_id' => (string) $planId,
            ],
        ]]]);
    }

    /** الباقة نفسها (تجديد عبر الدفع): لا أثر يُحفظ، فلا شيء يُقرأ بعد شهر. */
    public function test_a_stripe_checkout_for_the_same_plan_keeps_no_previous_plan(): void
    {
        $this->stripeGateway();

        $this->checkoutFor($this->plan->id);

        $this->assertArrayNotHasKey('plan_before_checkout', $this->organizationMetadata());
    }

    /** اشتراكٌ بلا باقة قبل الدفع: لا أثر (plan_id: 0 يجعل المحمول صفراً). */
    public function test_a_stripe_checkout_without_a_previous_plan_keeps_none(): void
    {
        $this->stripeGateway();
        Subscription::where('organization_id', $this->organization->id)->update(['plan_id' => null]);

        $this->checkoutFor($this->bigger->id);

        $this->assertArrayNotHasKey('plan_before_checkout', $this->organizationMetadata());
    }

    /** أثرٌ قديم (جاء invoice.paid قبل الاشتراك بأيام): لا يُقرأ، ويُمسح. */
    public function test_a_stale_previous_plan_from_stripe_is_ignored(): void
    {
        $this->stripeGateway();
        $this->organization->update(['metadata' => json_encode(array_merge($this->organizationMetadata(), [
            'stripe_id' => 'cus_1',
            'plan_before_checkout' => ['plan_id' => $this->bigger->id, 'at' => now()->subDays(3)->toIso8601String()],
        ]))]);

        $this->invoicePaid();

        // بالسارية (300) لا بالأثر القديم (1000 = 0).
        $this->assertSame(150, $this->messagesUsed());
        $this->assertArrayNotHasKey('plan_before_checkout', $this->organizationMetadata());
    }

    public function test_a_pabbly_plan_switch_measures_the_carry_with_the_previous_plan(): void
    {
        Http::fake(['payments.pabbly.com/*' => Http::response([
            'status' => 'success',
            'data' => [
                'subscription' => [
                    'id' => 'sub_1', 'customer_id' => 'cust_1', 'plan_id' => 'pp_1',
                    'gateway_type' => 'stripe', 'gateway_name' => 'Stripe', 'amount' => 0,
                ],
                'plan' => ['plan_code' => (string) $this->bigger->uuid],
            ],
        ])]);

        Setting::updateOrCreate(['key' => 'pabbly_api_key'], ['value' => 'key_test']);
        Setting::updateOrCreate(['key' => 'pabbly_secret_key'], ['value' => 'secret_test']);

        $this->actingAs($this->owner, 'user')
            ->withSession(['current_organization' => $this->organization->id])
            ->get('/billing?hostedpage=hp_1')
            ->assertRedirect('/billing');

        $this->assertSame($this->bigger->id, (int) Subscription::where('organization_id', $this->organization->id)->value('plan_id'));
        $this->assertSame(150, $this->messagesUsed());
    }
}

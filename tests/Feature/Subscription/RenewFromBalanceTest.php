<?php

namespace Tests\Feature\Subscription;

use App\Models\BillingInvoice;
use App\Models\BillingTransaction;
use App\Models\Coupon;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\Feature\MobileApi\MobileChannelsTestCase;

/**
 * منشأة رصيدها يغطّي باقتها لا تتوقّف عند نهاية اشتراكها.
 *
 * من الإنتاج (30 نوفمبر 2026): اشتراك انتهى 15:00:01، وأمر التجديد يعمل على
 * رأس كل ساعة، فجُدّد 16:00:01. وبين الوقتين رأى الموظف «انتهى اشتراك
 * المنشأة» ورصيد المنشأة 6,325 ريالاً.
 */
class RenewFromBalanceTest extends MobileChannelsTestCase
{
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Setting::updateOrCreate(['key' => 'is_tax_inclusive'], ['value' => '1']);
        $this->plan->update(['price' => 575]);
        $this->agent = $this->member('agent');
    }

    private function endsAt(string $time, ?string $start = null): void
    {
        Subscription::where('organization_id', $this->organization->id)->update([
            'valid_until' => \Carbon\Carbon::parse($time)->format('Y-m-d H:i:s'),
            'start_date' => \Carbon\Carbon::parse($start ?? '-30 days')->format('Y-m-d H:i:s'),
        ]);
    }

    private function ended(): void
    {
        $this->endsAt(now()->subSecond()->format('Y-m-d H:i:s'));
    }

    private function balance(float $amount): void
    {
        BillingTransaction::create([
            'organization_id' => $this->organization->id,
            'entity_type' => 'payment',
            'entity_id' => 1,
            'description' => 'bank Transaction',
            'amount' => $amount,
            'created_by' => $this->owner->id,
        ]);
    }

    private function remaining(): float
    {
        return (float) BillingTransaction::where('organization_id', $this->organization->id)->sum('amount');
    }

    private function invoices(): int
    {
        return BillingInvoice::where('organization_id', $this->organization->id)->count();
    }

    private function isActive(): bool
    {
        return SubscriptionService::isSubscriptionActive((string) $this->organization->id);
    }

    private function web(User $user, array $session = []): static
    {
        $user->forceFill(['current_web_organization_id' => $this->organization->id])->save();

        return $this->actingAs($user, 'user')
            ->withSession(array_merge(['current_organization' => $this->organization->id], $session));
    }

    // ------------------------------------------------- الأمر المجدوَل

    public function test_the_renewal_command_runs_every_minute_with_a_short_mutex(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'subscriptions:renew-from-credits'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
    }

    public function test_the_command_renews_once_for_the_plan_price(): void
    {
        $this->balance(6325);
        $this->ended();

        $this->artisan('subscriptions:renew-from-credits')->assertSuccessful();
        $this->artisan('subscriptions:renew-from-credits')->assertSuccessful();

        $this->assertTrue($this->isActive());
        $this->assertSame(1, $this->invoices());
        $this->assertSame(5750.0, $this->remaining());
    }

    /** @dataProvider balances */
    public function test_the_balance_must_cover_the_price(float $price, float $balance, bool $renews): void
    {
        $this->plan->update(['price' => $price]);
        if ($balance > 0) {
            $this->balance($balance);
        }
        $this->ended();

        $this->artisan('subscriptions:renew-from-credits')->assertSuccessful();

        $this->assertSame($renews, $this->isActive());
        $this->assertSame($renews ? 1 : 0, $this->invoices());
    }

    public static function balances(): array
    {
        return [
            'no balance' => [575, 0, false],
            'one halala short' => [575, 574.99, false],
            'exact' => [575, 575, true],
            'free plan, no balance' => [0, 0, true],
        ];
    }

    public function test_a_deleted_plan_is_skipped_without_an_error(): void
    {
        $this->balance(6325);
        $this->ended();
        $this->plan->delete();

        $this->assertFalse(SubscriptionService::activateSubscriptionIfInactiveAndExpiredWithCredits($this->organization->id));
        $this->artisan('subscriptions:renew-from-credits')->assertSuccessful();
        $this->assertSame(0, $this->invoices());
        $this->assertSame(6325.0, $this->remaining());
    }

    public function test_the_renewal_stays_when_the_email_fails(): void
    {
        // القالب غير موجود، فإرسال البريد يرمي خطأً.
        Setting::updateOrCreate(['key' => 'smtp_email_active'], ['value' => '1']);
        $this->balance(6325);
        $this->ended();

        $this->artisan('subscriptions:renew-from-credits')->assertSuccessful();

        $this->assertTrue($this->isActive());
        $this->assertSame(1, $this->invoices());
    }

    // ------------------------------------------------- خصم واحد

    /**
     * طلبان في اللحظة نفسها: الثاني قرأ الاشتراك منتهياً قبل أن يجدّده الأوّل.
     * التجديد المنافس يُنفَّذ هنا بعد أوّل قراءة للرصيد في الطلب.
     */
    public function test_a_renewal_that_lost_the_race_does_not_charge_again(): void
    {
        $this->balance(6325);
        $this->ended();
        $raced = false;

        DB::listen(function ($query) use (&$raced) {
            if (!$raced && str_contains($query->sql, 'sum(') && str_contains($query->sql, 'billing_transactions')) {
                $raced = true;
                SubscriptionService::activateSubscriptionIfInactiveAndExpiredWithCredits($this->organization->id);
            }
        });

        SubscriptionService::activateSubscriptionIfInactiveAndExpiredWithCredits($this->organization->id);

        $this->assertTrue($raced);
        $this->assertSame(1, $this->invoices());
        $this->assertSame(5750.0, $this->remaining());
    }

    /** قراءة الاشتراك التي يُبنى عليها الخصم تقفل الصفّ، فيتوقّف الطلب الثاني عندها. */
    public function test_the_row_is_locked_before_the_charge(): void
    {
        $this->balance(6325);
        $this->ended();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });

        $this->artisan('subscriptions:renew-from-credits')->assertSuccessful();

        $first = fn (string ...$parts) => collect($queries)
            ->search(fn ($sql) => collect($parts)->every(fn ($part) => str_contains($sql, $part)));
        $lock = $first('subscriptions', 'for update');
        $charge = $first('insert into', 'billing_invoices');

        $this->assertIsInt($lock);
        $this->assertIsInt($charge);
        $this->assertLessThan($charge, $lock);
    }

    /**
     * الصفحة تُفتح في ثانية الانتهاء نفسها. حدود الشهر تُحسب بالثواني الكاملة،
     * فكان الاشتراك يُجدَّد منتهياً ويُحمل استهلاكه كأنه ما زال سارياً.
     */
    public function test_the_renewal_waits_for_the_second_after_the_end_and_carries_no_usage(): void
    {
        $this->plan->update(['metadata' => json_encode(['message_limit' => 100])]);
        $this->balance(6325);
        $this->endsAt('2026-12-30 16:00:01', '2026-12-10 10:00:00');
        $contact = $this->whatsappContact();
        for ($i = 0; $i < 100; $i++) {
            DB::table('chats')->insert([
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'organization_id' => $this->organization->id, 'contact_id' => $contact->id,
                'type' => 'outbound', 'status' => 'sent', 'metadata' => '{}',
                'created_at' => '2026-12-15 10:00:00',
            ]);
        }

        $this->travelTo(\Carbon\Carbon::parse('2026-12-30 16:00:01.900000'));
        $this->web($this->owner)->get('/settings/usage')->assertRedirect(route('user.billing.index'));
        $this->assertSame(0, $this->invoices());

        $this->travelTo(\Carbon\Carbon::parse('2026-12-30 16:00:02'));
        $this->web($this->owner)->get('/settings/usage')->assertOk();
        $this->assertSame(1, $this->invoices());
        $this->assertNull(DB::table('subscriptions')->where('organization_id', $this->organization->id)->value('carried_usage'));
    }

    // ------------------------------------------------- الويب

    public function test_an_agent_opens_the_chats_when_the_balance_covers_the_renewal(): void
    {
        $this->balance(6325);
        $this->ended();

        $this->web($this->agent)->get('/chats')->assertOk();

        $this->assertSame(1, $this->invoices());
        $this->assertSame(5750.0, $this->remaining());
    }

    public function test_the_owner_is_not_sent_to_billing_when_the_balance_covers_the_renewal(): void
    {
        $this->balance(6325);
        $this->ended();

        $this->web($this->owner)->get('/settings/usage')->assertOk();

        $this->assertSame(1, $this->invoices());
    }

    public function test_an_agent_is_still_stopped_when_the_balance_is_short(): void
    {
        $this->balance(574.99);
        $this->ended();

        $this->web($this->agent)->get('/chats')->assertRedirect(route('user.billing.index'));
        $this->web($this->agent)->get('/billing')
            ->assertStatus(403)
            ->assertSee(__('The organization subscription has expired'), false)
            ->assertSee(url('/chats'), false);
        $this->assertSame(0, $this->invoices());
    }

    /** الموظف يحدّث الصفحة التي ظهرت له (عنوانها /billing). */
    public function test_refreshing_the_expired_page_renews_and_returns_to_the_chats(): void
    {
        $this->balance(6325);
        $this->ended();

        $this->web($this->agent)->get('/billing')->assertRedirect('/chats');
        $this->web($this->agent)->get('/chats')->assertOk();
        $this->assertSame(1, $this->invoices());
    }

    /** الأمر المجدوَل جدّده والصفحة مفتوحة: التحديث يعيد الموظف إلى عمله. */
    public function test_refreshing_the_expired_page_after_the_command_renewed_returns_to_the_chats(): void
    {
        $this->balance(6325);
        $this->ended();
        $this->artisan('subscriptions:renew-from-credits')->assertSuccessful();

        $this->web($this->agent)->get('/billing')->assertRedirect('/chats');
        // /billing وحدها: إرسال الدفع وبقيّة الصفحات تبقى ممنوعة.
        $this->web($this->agent)->post('/billing')->assertForbidden();
        $this->web($this->agent)->post('/pay')->assertForbidden();
        $this->web($this->agent)->get('/settings/usage')->assertForbidden();
        $this->assertSame(1, $this->invoices());
    }

    public function test_a_coupon_in_the_session_is_not_spent_on_an_automatic_renewal(): void
    {
        $coupon = Coupon::create([
            'code' => 'SAVE20', 'name' => 'SAVE20', 'percentage' => 20, 'quantity' => 10,
            'quantity_redeemed' => 0, 'status' => 'active', 'applies_to' => 'plans',
        ]);
        $this->balance(6325);
        $this->ended();

        $this->web($this->agent, ['applied_coupon' => 'SAVE20'])->get('/chats')->assertOk();

        $this->assertSame(5750.0, $this->remaining());
        $this->assertSame(0, (int) $coupon->fresh()->quantity_redeemed);
    }

    /** كوبون الجلسة لا يكفي ليجدّد رصيداً ناقصاً. */
    public function test_a_coupon_in_the_session_does_not_make_a_short_balance_enough(): void
    {
        Coupon::create([
            'code' => 'SAVE20', 'name' => 'SAVE20', 'percentage' => 20, 'quantity' => 10,
            'quantity_redeemed' => 0, 'status' => 'active', 'applies_to' => 'plans',
        ]);
        $this->balance(500);
        $this->ended();

        $this->web($this->agent, ['applied_coupon' => 'SAVE20'])->get('/chats')
            ->assertRedirect(route('user.billing.index'));
        $this->assertSame(0, $this->invoices());
    }

    public function test_an_error_while_renewing_sends_to_billing_and_charges_nothing(): void
    {
        $this->balance(6325);
        $this->ended();
        BillingInvoice::creating(fn () => throw new \RuntimeException('waz down'));

        try {
            $this->web($this->agent)->get('/chats')->assertRedirect(route('user.billing.index'));
        } finally {
            BillingInvoice::flushEventListeners();
        }

        $this->assertSame(6325.0, $this->remaining());
        $this->assertSame(0, $this->invoices());
    }

    // ------------------------------------------------- رصيد اليوم الزائد

    /**
     * نهاية 22:00 UTC هي 01:00 من اليوم التالي في الرياض. كان اليوم التالي
     * يُحسب يوماً باقياً، فيُضاف رصيد يوم (19.17) مع كل تجديد.
     *
     * @dataProvider endTimes
     */
    public function test_renewing_an_ended_subscription_gives_no_day_credit(string $start, string $end, string $now): void
    {
        BillingInvoice::create([
            'organization_id' => $this->organization->id, 'plan_id' => $this->plan->id,
            'subtotal' => 575, 'tax_type' => 'inclusive', 'total' => 575,
        ]);
        $this->balance(6325);
        $this->endsAt($end, $start);
        $this->travelTo($now);

        $this->artisan('subscriptions:renew-from-credits')->assertSuccessful();

        $this->assertSame(2, $this->invoices());
        $this->assertSame(0, BillingTransaction::where('entity_type', 'credit')->count());
        $this->assertSame(5750.0, $this->remaining());
    }

    public static function endTimes(): array
    {
        return [
            'after midnight in Riyadh' => ['2026-11-23 22:00:01', '2026-12-23 22:00:01', '2026-12-23 22:01:00'],
            'afternoon' => ['2026-11-30 16:00:01', '2026-12-30 16:00:01', '2026-12-30 16:01:00'],
        ];
    }

    /** عرض السعر قبل النهاية وعودة الدفع بعدها: المبلغ نفسه. */
    public function test_the_upgrade_quote_does_not_change_when_the_subscription_ends(): void
    {
        BillingInvoice::create([
            'organization_id' => $this->organization->id, 'plan_id' => $this->plan->id,
            'subtotal' => 575, 'tax_type' => 'inclusive', 'total' => 575,
        ]);
        $upgrade = SubscriptionPlan::create(['name' => 'Pro', 'price' => 1300, 'period' => 'monthly', 'metadata' => '{}']);
        $this->endsAt('2026-12-23 22:00:01', '2026-11-23 22:00:01');
        $quote = fn () => SubscriptionService::calculateSubscriptionBillingDetails($this->organization->id, $upgrade->id)['amountDue'];

        $this->travelTo('2026-12-23 21:58:00');
        $before = $quote();
        $this->travelTo('2026-12-23 22:03:00');

        $this->assertSame('1,300.00', $before);
        $this->assertSame($before, $quote());
    }

    /**
     * ترقية بعد الدفع بخمس دقائق: الرصيد هو ما دُفع بالضبط، في أي توقيت،
     * ومن المتصفّح (بجلسة) ومن webhook (بلا جلسة).
     *
     * @dataProvider timezones
     */
    public function test_the_unused_credit_is_never_more_than_what_was_paid(string $timezone, string $start, string $end): void
    {
        DB::table('organizations')->where('id', $this->organization->id)
            ->update(['metadata' => json_encode(['timezone' => $timezone])]);
        BillingInvoice::create([
            'organization_id' => $this->organization->id, 'plan_id' => $this->plan->id,
            'subtotal' => 575, 'tax_type' => 'inclusive', 'total' => 575,
        ]);
        $this->endsAt($end, $start);
        $this->travelTo(\Carbon\Carbon::parse($start)->addMinutes(5));
        $credit = fn () => SubscriptionService::calculateSubscriptionBillingDetails($this->organization->id, $this->plan->id)['credit']['new'];

        session()->forget('current_organization');
        $this->assertSame('575.00', $credit());

        session()->put('current_organization', $this->organization->id);
        $this->assertSame('575.00', $credit());
    }

    public static function timezones(): array
    {
        return [
            'Riyadh' => ['Asia/Riyadh', '2026-11-23 22:00:01', '2026-12-23 22:00:01'],
            'New York, early' => ['America/New_York', '2026-11-23 02:00:01', '2026-12-23 02:00:01'],
            'New York, late' => ['America/New_York', '2026-11-23 22:00:01', '2026-12-23 22:00:01'],
            'New York, clock change' => ['America/New_York', '2026-10-15 12:00:00', '2026-11-15 12:00:00'],
            'Cairo, clock change' => ['Africa/Cairo', '2026-10-15 12:00:00', '2026-11-15 12:00:00'],
        ];
    }

    /** بداية الاشتراك بعد ساعة نهايته بثلاث ساعات (20 منشأة في الإنتاج): المعروض هو المحسوب بعد الدفع. */
    public function test_the_credit_shown_is_the_credit_at_activation(): void
    {
        DB::table('organizations')->where('id', $this->organization->id)
            ->update(['metadata' => json_encode(['timezone' => 'Asia/Riyadh'])]);
        BillingInvoice::create([
            'organization_id' => $this->organization->id, 'plan_id' => $this->plan->id,
            'subtotal' => 6900, 'tax_type' => 'inclusive', 'total' => 6900,
        ]);
        $this->endsAt('2026-12-19 15:06:39', '2025-12-19 18:06:39');
        $this->travelTo('2026-12-02 10:00:00');
        $credit = fn () => SubscriptionService::calculateSubscriptionBillingDetails($this->organization->id, $this->plan->id)['credit']['new'];

        session()->put('current_organization', $this->organization->id);
        $shown = $credit();
        session()->forget('current_organization');

        $this->assertSame('322.25', $shown);
        $this->assertSame($shown, $credit());
    }
}

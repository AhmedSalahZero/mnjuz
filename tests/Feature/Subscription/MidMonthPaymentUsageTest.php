<?php

namespace Tests\Feature\Subscription;

use App\Models\Campaign;
use App\Models\Chat;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\Subscription\PlanUsage;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\MobileApi\MobileChannelsTestCase;

/**
 * الدفع والاشتراك ساري يبدأ شهراً جديداً، ويحمل معه ما استُهلك فوق نصيب
 * الأيام التي مضت: المحمول = المستهلك − (الحدّ × ما مضى من الشهر).
 *
 * لو بدأ من صفر لكانت إعادة شراء الباقة في يومها الثالث تكلّف عُشر سعرها
 * وتُعيد الرصيد كاملاً. ولو حمل كل شيء لبدأ من يجدّد قبل نهاية شهره بيومين
 * شهره الجديد ممتلئاً.
 *
 * الشهر هنا 1 نوفمبر 12:00 ← 1 ديسمبر 12:00 (ثلاثون يوماً)، والدفع في يومه
 * العاشر (ثلثه): حدّ 300 رسالة نصيبه 100، وحدّ 30 حملة نصيبه 10. والباقة
 * بسعر صفر: الرصيد يغطّيها فتصدر الفاتورة مباشرة كما تصدر بعد عودة البوّابة.
 */
class MidMonthPaymentUsageTest extends MobileChannelsTestCase
{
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
    }

    private ?\App\Models\Contact $chatContact = null;

    /**
     * جهة اتصال واحدة للاختبار: whatsappContact() رقمها عشوائي من 900، وجهتان
     * في اختبار واحد تتصادمان أحياناً على (organization_id, phone).
     */
    private function chats(int $count, array $attributes = []): void
    {
        $contact = $this->chatContact ??= $this->whatsappContact();
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $rows[] = array_merge([
                'uuid' => (string) Str::uuid(),
                'organization_id' => $this->organization->id,
                'contact_id' => $contact->id,
                'wam_id' => 'wamid.' . Str::random(16),
                'type' => 'outbound',
                'status' => 'delivered',
                'metadata' => json_encode(['type' => 'text', 'text' => ['body' => 'عرض']]),
                'created_at' => now()->subDay()->format('Y-m-d H:i:s'),
            ], $attributes);
        }

        Chat::insert($rows);
    }

    private function campaigns(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            Campaign::create([
                'uuid' => (string) Str::uuid(),
                'organization_id' => $this->organization->id,
                'name' => 'حملة ' . $i,
                'channel' => 'telegram',
                'template_id' => null,
                'contact_group_id' => 0,
                'metadata' => '[]',
                'status' => 'completed',
                'scheduled_at' => now()->subDays(2),
                'created_by' => $this->owner->id,
                'created_at' => now()->subDays(2)->format('Y-m-d H:i:s'),
            ]);
        }
    }

    private function pay(?SubscriptionPlan $plan = null): void
    {
        SubscriptionService::updateSubscriptionPlan($this->organization->id, ($plan ?? $this->plan)->id, $this->owner->id);
        Cache::flush();
    }

    private function messagesUsed(): int
    {
        return PlanUsage::used($this->organization->id, 'message_limit');
    }

    private function messagesReached(): bool
    {
        return SubscriptionService::isSubscriptionFeatureLimitReached($this->organization->id, 'message_limit');
    }

    private function subscription(): Subscription
    {
        return Subscription::where('organization_id', $this->organization->id)->first();
    }

    private function planWith(array $limits, string $period = 'monthly'): SubscriptionPlan
    {
        return SubscriptionPlan::create([
            'name' => 'Plan ' . Str::random(4),
            'price' => 0,
            'period' => $period,
            'metadata' => json_encode(array_merge(parent::planMetadata(), $limits)),
        ]);
    }

    /**
     * من صفحة الباقات في الويب (الباقة الحالية مختارة سلفاً): استهلك الـ 300
     * كلّها في عشرة أيام ثم اشترى الباقة نفسها. نصيب الأيام العشرة 100،
     * فيُحمل 200 ويبقى له 100 في الشهر الجديد.
     */
    public function test_rebuying_the_same_plan_after_using_it_all_keeps_the_excess(): void
    {
        $this->chats(300);
        $this->assertTrue($this->messagesReached());

        $this->actingAs($this->owner, 'user')
            ->withSession(['current_organization' => $this->organization->id])
            ->post('/subscription', ['plan' => $this->plan->id])
            ->assertRedirect();
        Cache::flush();

        // الدفع حدث فعلاً: شهر جديد من الآن، وينتهي مع valid_until الجديد.
        $subscription = $this->subscription();
        $this->assertSame('2026-11-11 12:00:00', $subscription->getRawOriginal('start_date'));
        $this->assertSame('2026-12-11 12:00:00', $subscription->getRawOriginal('valid_until'));
        $this->assertSame(200, $this->messagesUsed());
        $this->assertFalse($this->messagesReached());
        // والمحمول حسابٌ داخلي: لا يصل الصفحات مع الاشتراك.
        $this->assertArrayNotHasKey('carried_usage', $subscription->toArray());
    }

    /**
     * تجديدٌ مبكر قبل نهاية الشهر بيومين، وقد استهلك 290 من 300: نصيب ما مضى
     * (28 يوماً) 280، فيُحمل 10 فقط. لا يبدأ الشهر الجديد ممتلئاً.
     */
    public function test_an_early_renewal_carries_only_what_went_over_the_share_of_the_days(): void
    {
        $this->chats(290);
        $this->travelTo('2026-11-29 12:00:00');

        $this->pay();

        $this->assertSame(10, $this->messagesUsed());
        $messages = collect(PlanUsage::summary($this->organization->id)['limits'])->keyBy('key')['messages'];
        $this->assertSame(290, $messages['remaining']);
    }

    /** استهلاكٌ دون نصيب الأيام: لا شيء يُحمل. */
    public function test_usage_within_the_share_of_the_days_carries_nothing(): void
    {
        $this->chats(60);

        $this->pay();

        $this->assertSame(0, $this->messagesUsed());
    }

    /** الترقية: الزائد على نصيب الأيام بحدّ الباقة القديمة، والمتبقّي من حدّ الجديدة. */
    public function test_an_upgrade_counts_the_excess_of_the_old_plan(): void
    {
        $this->chats(250);

        $this->pay($this->planWith(['message_limit' => 1000, 'campaign_limit' => 100]));

        $this->assertSame(150, $this->messagesUsed());
        $messages = collect(PlanUsage::summary($this->organization->id)['limits'])->keyBy('key')['messages'];
        $this->assertSame(['used' => 150, 'limit' => 1000, 'remaining' => 850], array_intersect_key($messages, array_flip(['used', 'limit', 'remaining'])));
    }

    /** من باقة بلا حدّ: لا نصيب يُتجاوز، فلا شيء يُحمل. */
    public function test_leaving_an_unlimited_plan_carries_nothing(): void
    {
        $this->plan->update(['metadata' => json_encode(array_merge(json_decode($this->plan->metadata, true), ['message_limit' => -1]))]);
        $this->chats(500);

        $this->pay($this->planWith(['message_limit' => 300, 'campaign_limit' => 30]));

        $this->assertSame(0, $this->messagesUsed());
    }

    /** «لا تعدّ قبل الحاجة»: من باقة بلا حدّ لا عدّ لرسائل الشهر في معاملة الدفع. */
    public function test_an_unlimited_old_plan_counts_nothing(): void
    {
        $this->plan->update(['metadata' => json_encode(array_merge(json_decode($this->plan->metadata, true), ['message_limit' => -1, 'campaign_limit' => -1]))]);
        $this->chats(10);

        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->pay();
        $queries = collect(\Illuminate\Support\Facades\DB::getQueryLog())->pluck('query');
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->assertSame([], $queries->filter(fn (string $sql) => preg_match('/count\(\*\).*from [`"]?(chats|campaigns)[`"]?/i', $sql))->values()->all());
    }

    /**
     * رسائل ثانية الدفع نفسها: الشهر الجديد يبدأ عند ثانيته، فهي له. المحمول
     * يُعدّ حتى لحظة الدفع، فلا تُحسب مرّتين.
     */
    public function test_messages_in_the_payment_second_count_once(): void
    {
        $this->chats(300);
        $this->chats(10, ['created_at' => now()->format('Y-m-d H:i:s')]);

        $this->pay();

        // 300 − 100 محمولة، و10 في الشهر الجديد.
        $this->assertSame(210, $this->messagesUsed());
    }

    /**
     * النصيب بالأعداد الصحيحة: 29% من 100 = 29 لا 28. floor(100 × 0.29)
     * بالكسور العشرية تعطي 28 فيُحمل واحدٌ زائد.
     */
    public function test_the_share_of_the_days_is_exact(): void
    {
        $this->plan->update(['metadata' => json_encode(array_merge(json_decode($this->plan->metadata, true), ['message_limit' => 100]))]);
        $this->chats(50, ['created_at' => '2026-11-02 12:00:00']);
        // 751,680 ثانية من 2,592,000 = 29% بالضبط.
        $this->travelTo('2026-11-10 04:48:00');

        $this->pay();

        $this->assertSame(21, $this->messagesUsed());
    }

    /**
     * بوّابةٌ تكتب الباقة الجديدة قبل الدفع (Stripe بوضع الاشتراك، Pabbly):
     * النصيب بحدّ الباقة التي كانت سارية، تمرّره البوّابة.
     */
    public function test_the_share_uses_the_plan_in_force_before_a_gateway_wrote_the_new_one(): void
    {
        $this->chats(250);
        $bigger = $this->planWith(['message_limit' => 1000, 'campaign_limit' => 100]);
        Subscription::where('organization_id', $this->organization->id)->update(['plan_id' => $bigger->id]);

        SubscriptionService::updateSubscriptionPlan($this->organization->id, $bigger->id, $this->owner->id, null, $this->plan->id);
        Cache::flush();

        // 250 − 100 (نصيب 300 في ثلث الشهر)، لا 250 − 333 = 0.
        $this->assertSame(150, $this->messagesUsed());
    }

    /**
     * العدّ صادرٌ ووارد، والمنع على الإرسال وحده: بعد بلوغ الحدّ تبقى رسائل
     * العملاء تصل فيزيد العدّ عليه. ما فوق الحدّ لا يُحمل إلى شهرٍ مدفوع.
     */
    public function test_messages_above_the_limit_do_not_carry(): void
    {
        $this->chats(300);
        $this->chats(40, ['type' => 'inbound']);
        $this->assertSame(340, $this->messagesUsed());

        $this->pay();

        // min(340, 300) − 100، لا 340 − 100.
        $this->assertSame(200, $this->messagesUsed());
    }

    /** الرسائل بعد الدفع تُضاف إلى ما حُمل منه. */
    public function test_messages_after_the_payment_add_to_the_carried_usage(): void
    {
        $this->chats(300);
        $this->pay();

        $this->chats(99, ['created_at' => now()->addMinute()->format('Y-m-d H:i:s')]);
        $this->travelTo(now()->addMinutes(2));
        Cache::flush();

        $this->assertSame(299, $this->messagesUsed());
        $this->assertFalse($this->messagesReached());

        $this->chats(1, ['created_at' => now()->format('Y-m-d H:i:s')]);
        Cache::flush();

        $this->assertTrue($this->messagesReached());
    }

    /** دفعتان متقاربتان: الثانية تحمل ما حملته الأولى (نصيب ساعة من الشهر الجديد صفر). */
    public function test_two_payments_in_one_month_carry_everything(): void
    {
        $this->chats(300);
        $this->pay();

        $this->travelTo(now()->addHour());
        $this->chats(5, ['created_at' => now()->subMinute()->format('Y-m-d H:i:s')]);
        $this->pay();

        $this->assertSame(205, $this->messagesUsed());
    }

    /** العدّ المخزَّن (دقيقة) قد يكون قديماً: المحمول يُعدّ من الجدول مباشرة. */
    public function test_the_carried_count_is_read_fresh_not_from_the_cache(): void
    {
        $this->chats(150);
        $this->assertSame(150, $this->messagesUsed());

        // 150 رسالة بعد آخر عدّ، والعدّ المخزَّن ما زال 150.
        $this->chats(150);

        SubscriptionService::updateSubscriptionPlan($this->organization->id, $this->plan->id, $this->owner->id);
        Cache::flush();

        $this->assertSame(200, $this->messagesUsed());
    }

    public function test_the_month_before_is_not_carried(): void
    {
        $this->chats(400, ['created_at' => '2026-10-25 12:00:00']);
        $this->chats(120);

        $this->pay();

        $this->assertSame(20, $this->messagesUsed());
    }

    public function test_a_payment_after_the_subscription_ended_starts_from_zero(): void
    {
        $this->chats(300);
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => now()->subMinute()->format('Y-m-d H:i:s')]);

        $this->pay();

        $this->assertSame(0, $this->messagesUsed());
        $this->assertFalse($this->messagesReached());
    }

    public function test_paying_during_a_trial_starts_from_zero(): void
    {
        $this->chats(300);
        Subscription::where('organization_id', $this->organization->id)->update(['status' => 'trial']);
        // حدّ للتجربة: لولا استثناؤها لحُمل 300 − 100 = 200.
        Setting::create(['key' => 'trial_limits', 'value' => json_encode(['messages' => 300, 'campaigns' => 30, 'contacts' => -1, 'automated_replies' => -1, 'users' => -1])]);

        $this->pay();

        $this->assertSame(0, $this->messagesUsed());
    }

    /**
     * ما يُحمل للشهر الأول بعد الدفع وحده: الشهر التالي يبدأ من صفر. باقة
     * سنوية، ففي الشهرية ينتهي الاشتراك مع الشهر الأول.
     */
    public function test_the_carry_ends_with_the_first_month(): void
    {
        $this->chats(300);
        $this->pay($this->planWith(['message_limit' => 300, 'campaign_limit' => 30], 'yearly'));
        $this->assertSame(200, $this->messagesUsed());

        $this->travelTo('2027-01-01 12:00:00');
        Cache::flush();

        $this->assertSame(0, $this->messagesUsed());
    }

    /** start_date كتبه غير الدفع (تجديد مجاني بعد الانتهاء، تعديل يدوي): لا يُحمل شيء. */
    public function test_a_carry_from_another_start_is_ignored(): void
    {
        $this->chats(300);
        $this->pay();
        $this->assertSame(200, $this->messagesUsed());

        $this->travelTo(now()->addMinutes(5));
        Subscription::where('organization_id', $this->organization->id)->update(['start_date' => now()->format('Y-m-d H:i:s')]);
        Cache::flush();

        $this->assertSame(0, $this->messagesUsed());
    }

    /** الحملات بالقاعدة نفسها: 30 في عشرة أيام ونصيبها 10، فيُحمل 20. وحملة ثانية الدفع للشهر الجديد وحده. */
    public function test_campaigns_carry_the_same_way(): void
    {
        $this->campaigns(30);
        Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'ثانية الدفع',
            'channel' => 'telegram', 'template_id' => null, 'contact_group_id' => 0, 'metadata' => '[]',
            'status' => 'completed', 'scheduled_at' => now(), 'created_by' => $this->owner->id,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);
        $this->assertTrue(SubscriptionService::isSubscriptionFeatureLimitReached($this->organization->id, 'campaign_limit'));

        $this->pay();

        $this->assertSame(21, PlanUsage::used($this->organization->id, 'campaign_limit'));
        $this->assertFalse(SubscriptionService::isSubscriptionFeatureLimitReached($this->organization->id, 'campaign_limit'));
    }
}

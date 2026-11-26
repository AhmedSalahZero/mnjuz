<?php

namespace Tests\Feature\Subscription;

use App\Models\Campaign;
use App\Models\Chat;
use App\Models\Setting;
use App\Models\Subscription;
use App\Services\ChatImport\ChatImportLimits;
use App\Services\Messaging\Channel;
use App\Services\Subscription\PlanUsage;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\MobileApi\MobileChannelsTestCase;

/**
 * حدّا الرسائل والحملات شهريان من تاريخ الدفع، وجهات الاتصال إجمالية.
 *
 * الدفع هنا قبل عشرة أيام: الشهر الحالي من «قبل عشرة أيام» إلى ما بعد
 * عشرين يوماً، وما قبله شهر سابق.
 */
class MonthlyLimitsTest extends MobileChannelsTestCase
{
    private string $monthStart;

    protected function planMetadata(): array
    {
        return array_merge(parent::planMetadata(), ['message_limit' => 5, 'campaign_limit' => 2, 'contacts_limit' => 3]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $paidAt = now()->subDays(10)->startOfMinute();
        $this->monthStart = $paidAt->format('Y-m-d H:i:s');
        Subscription::where('organization_id', $this->organization->id)->update(['start_date' => $this->monthStart]);
    }

    private ?\App\Models\Contact $chatContact = null;

    /**
     * جهة اتصال واحدة للاختبار: whatsappContact() رقمها عشوائي من 900، وجهتان
     * في اختبار واحد تتصادمان أحياناً على (organization_id, phone).
     */
    private function chats(int $count, array $attributes = []): void
    {
        $contact = $this->chatContact ??= $this->whatsappContact();

        for ($i = 0; $i < $count; $i++) {
            Chat::create(array_merge([
                'organization_id' => $this->organization->id,
                'contact_id' => $contact->id,
                'wam_id' => 'wamid.' . Str::random(12),
                'type' => 'inbound',
                'status' => 'delivered',
                'metadata' => json_encode(['type' => 'text', 'text' => ['body' => 'مرحبا']]),
                'created_at' => now()->subDay(),
            ], $attributes));
        }

        Cache::flush();
    }

    private function messagesReached(): bool
    {
        return SubscriptionService::isSubscriptionFeatureLimitReached($this->organization->id, 'message_limit');
    }

    public function test_only_this_months_messages_count(): void
    {
        // شهر سابق: لا يُحسب مهما كثر.
        $this->chats(20, ['created_at' => now()->subDays(11)]);
        $this->chats(4);

        $this->assertSame(4, PlanUsage::used($this->organization->id, 'message_limit'));
        $this->assertFalse($this->messagesReached());

        $this->chats(1);
        $this->assertTrue($this->messagesReached());
    }

    /** مسح المحادثة لا يُرجع رصيد الشهر. */
    public function test_deleted_messages_still_count(): void
    {
        $this->chats(5, ['deleted_at' => now()]);

        $this->assertSame(5, PlanUsage::used($this->organization->id, 'message_limit'));
        $this->assertTrue($this->messagesReached());
    }

    /** المحادثات المستوردة تاريخ قديم، لا استهلاك هذا الشهر. */
    public function test_imported_messages_do_not_count(): void
    {
        $this->chats(5, ['chat_import_id' => 77]);

        $this->assertSame(0, PlanUsage::used($this->organization->id, 'message_limit'));
        $this->assertFalse($this->messagesReached());
    }

    /** الوارد والصادر وكل القنوات تُحسب كما كانت. */
    public function test_inbound_outbound_and_every_channel_count(): void
    {
        $this->chats(1, ['type' => 'inbound']);
        $this->chats(1, ['type' => 'outbound', 'status' => 'sent']);
        $this->chats(1, ['channel' => Channel::TELEGRAM, 'wam_id' => 'tg:1:2:3']);

        $this->assertSame(3, PlanUsage::used($this->organization->id, 'message_limit'));
    }

    public function test_the_month_resets_at_the_payment_time(): void
    {
        $this->chats(5);
        $this->assertTrue($this->messagesReached());

        // بعد شهر من الدفع: عدّاد جديد، وما مضى لا يُحسب.
        $this->travelTo(now()->addMonth()->subDays(9));
        Cache::flush();

        $this->assertSame(0, PlanUsage::used($this->organization->id, 'message_limit'));
        $this->assertFalse($this->messagesReached());
    }

    /**
     * المفتاح المخزَّن يحمل بداية الشهر: الشهر الجديد لا يقرأ عدّ السابق.
     * الشهر هنا ينتهي بعد 30 ثانية، والعدّ يُخزَّن 60: بعد 40 ثانية ما زال
     * العدّ القديم مخزَّناً، فلو كان المفتاح واحداً لبقيت 5.
     */
    public function test_the_cached_count_belongs_to_its_month(): void
    {
        // منتصف الشهر: «قبل شهر + 30 ثانية» ينتهي بعد 30 ثانية بالضبط، لا قرب آخره.
        $this->travelTo('2026-11-15 12:00:00');
        Subscription::where('organization_id', $this->organization->id)
            ->update(['start_date' => now()->subMonthNoOverflow()->addSeconds(30)->format('Y-m-d H:i:s')]);
        $this->chats(5, ['created_at' => now()]);
        $this->assertTrue($this->messagesReached());

        $this->travelTo(now()->addSeconds(40));

        $this->assertFalse($this->messagesReached());
    }

    public function test_an_unlimited_plan_is_never_reached(): void
    {
        $this->plan->update(['metadata' => json_encode(array_merge(json_decode($this->plan->metadata, true), ['message_limit' => -1, 'campaign_limit' => -1]))]);
        $this->chats(10);

        $this->assertFalse($this->messagesReached());
        $this->assertFalse(SubscriptionService::isSubscriptionFeatureLimitReached($this->organization->id, 'campaign_limit'));
    }

    public function test_trial_limits_are_monthly_too(): void
    {
        Subscription::where('organization_id', $this->organization->id)->update(['status' => 'trial']);
        Setting::create(['key' => 'trial_limits', 'value' => json_encode(['messages' => 2, 'campaigns' => -1, 'contacts' => -1, 'automated_replies' => -1, 'users' => -1])]);

        $this->chats(3, ['created_at' => now()->subDays(11)]);
        $this->chats(1);
        $this->assertFalse($this->messagesReached());

        $this->chats(1);
        $this->assertTrue($this->messagesReached());
    }

    public function test_campaigns_count_only_this_month_and_deleted_ones_count(): void
    {
        $campaign = fn (array $attributes) => Campaign::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'name' => 'حملة',
            'channel' => 'telegram',
            'template_id' => null,
            'contact_group_id' => 0,
            'metadata' => '[]',
            'status' => 'completed',
            'scheduled_at' => now(),
            'created_by' => $this->owner->id,
        ], $attributes));

        $campaign(['created_at' => now()->subDays(12)->format('Y-m-d H:i:s')]);
        $campaign(['created_at' => now()->subDays(11)->format('Y-m-d H:i:s')]);
        $campaign([]);
        $this->assertSame(1, PlanUsage::used($this->organization->id, 'campaign_limit'));
        $this->assertFalse(SubscriptionService::isSubscriptionFeatureLimitReached($this->organization->id, 'campaign_limit'));

        $campaign(['deleted_at' => now()]);
        $this->assertSame(2, PlanUsage::used($this->organization->id, 'campaign_limit'));
        $this->assertTrue(SubscriptionService::isSubscriptionFeatureLimitReached($this->organization->id, 'campaign_limit'));
    }

    /** جهات الاتصال رقم إجمالي لا يتصفّر. */
    public function test_contacts_stay_a_total(): void
    {
        $this->whatsappContact(['created_at' => now()->subMonths(3)]);
        $this->whatsappContact(['created_at' => now()->subMonths(2)]);
        $this->whatsappContact();

        $this->assertSame(3, PlanUsage::used($this->organization->id, 'contacts_limit'));
        $this->assertTrue(SubscriptionService::isSubscriptionFeatureLimitReached($this->organization->id, 'contacts_limit'));
    }

    // ───────────────────── الاستيراد ─────────────────────

    /** ملفٌ أكبر من حدّ الشهر يُرفض، ولو لم يُستهلك شيء. */
    public function test_an_import_larger_than_the_monthly_limit_is_refused(): void
    {
        $this->assertNotNull(ChatImportLimits::check($this->organization->id, 0, 6));
        $this->assertNull(ChatImportLimits::check($this->organization->id, 0, 5));
    }

    /** المستورد لا يُحسب من الشهر: استهلاك الشهر لا يمنع استيراداً في الحدّ. */
    public function test_this_months_usage_does_not_block_an_import(): void
    {
        $this->chats(5);

        $this->assertNull(ChatImportLimits::check($this->organization->id, 0, 5));
    }

    // ───────────────────── تاريخ إنشاء الحملة ─────────────────────

    /** كان created_at «ON UPDATE CURRENT_TIMESTAMP»: كل تعديل يكتبه من جديد. */
    public function test_updating_a_campaign_keeps_its_creation_time(): void
    {
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'name' => 'حملة',
            'template_id' => null,
            'contact_group_id' => 0,
            'metadata' => '[]',
            'status' => 'scheduled',
            'scheduled_at' => now(),
            'created_by' => $this->owner->id,
        ]);
        $createdAt = $campaign->fresh()->getRawOriginal('created_at');
        $this->assertNotNull($createdAt);

        $this->travelTo(now()->addDays(3));
        $campaign->update(['status' => 'completed']);
        DB::table('campaigns')->where('id', $campaign->id)->update(['deleted_at' => now()]);

        $this->assertSame($createdAt, $campaign->fresh()->getRawOriginal('created_at'));
    }

    /** الحملة تحمل وقت إنشائها بتوقيت UTC كبقيّة التواريخ التي يكتبها PHP. */
    public function test_a_new_campaign_is_stamped_in_utc(): void
    {
        $this->travelTo('2026-11-20 08:15:00');

        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'name' => 'حملة',
            'template_id' => null,
            'contact_group_id' => 0,
            'metadata' => '[]',
            'status' => 'scheduled',
            'scheduled_at' => now(),
            'created_by' => $this->owner->id,
        ]);

        $this->assertSame('2026-11-20 08:15:00', $campaign->fresh()->getRawOriginal('created_at'));
    }

    /** الحملات القديمة: ما بعد scheduled_at أثرُ تعديل، فيُصحَّح إليه. */
    public function test_the_migration_restores_old_creation_times_from_the_schedule(): void
    {
        $touched = DB::table('campaigns')->insertGetId([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'أُعيد إرسالها',
            'template_id' => 0, 'contact_group_id' => 0, 'metadata' => '[]', 'status' => 'completed',
            'scheduled_at' => '2026-10-10 09:00:00', 'created_at' => '2026-11-22 18:00:00', 'created_by' => $this->owner->id,
        ]);
        $waiting = DB::table('campaigns')->insertGetId([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'مجدولة لم تُمسّ',
            'template_id' => 0, 'contact_group_id' => 0, 'metadata' => '[]', 'status' => 'scheduled',
            'scheduled_at' => '2026-12-05 09:00:00', 'created_at' => '2026-11-20 12:00:00', 'created_by' => $this->owner->id,
        ]);

        $migration = require base_path('database/migrations/2026_11_24_100100_keep_campaigns_created_at_on_update.php');
        $migration->backfill();

        $this->assertSame('2026-10-10 09:00:00', DB::table('campaigns')->where('id', $touched)->value('created_at'));
        $this->assertSame('2026-11-20 12:00:00', DB::table('campaigns')->where('id', $waiting)->value('created_at'));
    }
}

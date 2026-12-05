<?php

namespace Tests\Feature\Lumora;

use App\Models\Addon;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\LumoraConnection;
use App\Models\LumoraSyncedBooking;
use App\Models\LumoraSyncedClient;
use App\Models\LumoraSyncState;
use App\Models\Subscription;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Campaigns\CampaignTestCase;

/**
 * حملة جمهورها «عملاء لامورا»: الجمهور يُحسب من النسخة المحلية وقت الحفظ،
 * وتُحفظ الحملة «جهات محددة» كما هي، فالإرسال لا يتغيّر.
 *
 * سارة (+966511000001) لها جهة اتصال. هدى ونورة في لامورا فقط.
 */
class LumoraCampaignTest extends CampaignTestCase
{
    private const BRANCH = '018f3a10-0000-7000-8000-000000000003';
    private const BRANCH_2 = '018f3a10-0000-7000-8000-000000000004';

    private LumoraConnection $connection;
    private Contact $sara;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-01 09:00:00');
        Addon::where('name', 'Lumora')->update(['is_active' => 1]);
        $this->plan(['contacts_limit' => -1]);
        Http::preventStrayRequests();
        Http::fake(fn ($request) => $this->lumora($request));

        $branch = fn ($id, $name) => ['id' => $id, 'name' => $name, 'timezone' => 'Asia/Riyadh'];
        $this->connection = LumoraConnection::create([
            'organization_id' => $this->organization->id, 'client_id' => 'client-1', 'client_secret' => 's', 'app_id' => 'app-1', 'app_name' => 'Mnjz',
            'scopes' => ['branches:read', 'clients:read', 'bookings:read', 'client_tags:read', 'client_groups:read', 'client_segments:read'],
            'available_branches' => [$branch(self::BRANCH, 'العليا'), $branch(self::BRANCH_2, 'الملقا')],
            'branches' => [$branch(self::BRANCH, 'العليا'), $branch(self::BRANCH_2, 'الملقا')],
            'status' => 'active', 'version' => 1, 'connected_by' => $this->owner->id,
        ]);
        foreach ([self::BRANCH, self::BRANCH_2] as $id) {
            foreach (['clients', 'bookings'] as $kind) {
                LumoraSyncState::create(['connection_id' => $this->connection->id, 'branch_id' => $id, 'kind' => $kind, 'completed_at' => now()->subMinutes(12)]);
            }
        }

        $this->sara = $this->customer('+966511000001', 'سارة');
        $this->client('c-sara', '+966511000001', 'سارة أحمد', ['tag_ids' => ['vip'], 'last_visit_at' => now()->subDays(90)]);
        $this->client('c-huda', '+966511000002', 'هدى علي', ['tag_ids' => ['vip'], 'group_ids' => ['g-1'], 'last_visit_at' => now()->subDays(10)]);
        $this->client('c-noura', '+966511000003', 'نورة', ['segment_ids' => ['s-1'], 'last_visit_at' => now()->subDays(70)]);
        $this->client('c-maha', '+966511000004', 'مها', ['tag_ids' => ['vip']], self::BRANCH_2);
        $this->booking('b-1', 'c-huda', '+966511000002', 'no_show', now()->subDays(5));
        $this->booking('b-2', 'c-noura', '+966511000003', 'completed', now()->subDays(40));
    }

    /** أسماء القوائم في لامورا الوهمية. */
    private array $names = [];

    private function lumora($request)
    {
        if (str_contains($request->url(), '/oauth/token')) {
            return Http::response(['token_type' => 'Bearer', 'access_token' => 't', 'expires_in' => 900]);
        }
        foreach ($this->names as $path => $rows) {
            if (str_contains($request->url(), $path)) {
                return Http::response(['data' => $rows, 'meta' => ['next_cursor' => null, 'has_more' => false]]);
            }
        }

        return Http::response(['data' => [], 'meta' => ['next_cursor' => null, 'has_more' => false]]);
    }

    private function plan(array $limits): void
    {
        Subscription::where('organization_id', $this->organization->id)->first()->plan
            ->update(['metadata' => json_encode($limits + ['addons' => ['Lumora' => true, 'Flow builder' => true], 'message_limit' => -1])]);
        Cache::flush();
        \App\Support\RequestLookupCache::forget('subscription:');
        \App\Support\RequestLookupCache::forget('addon:');
    }

    private function client(string $id, string $phone, string $name, array $merge = [], string $branch = self::BRANCH): void
    {
        LumoraSyncedClient::create(array_merge([
            'organization_id' => $this->organization->id, 'connection_id' => $this->connection->id, 'branch_id' => $branch,
            'client_id' => $id, 'phone_e164' => $phone, 'name' => $name, 'tag_ids' => [], 'group_ids' => [], 'segment_ids' => [],
        ], $merge));
    }

    private function booking(string $id, string $client, string $phone, string $status, $start): void
    {
        LumoraSyncedBooking::create([
            'organization_id' => $this->organization->id, 'connection_id' => $this->connection->id, 'branch_id' => self::BRANCH,
            'booking_id' => $id, 'reference' => 'LUM-' . $id, 'client_id' => $client, 'phone_e164' => $phone, 'status' => $status,
            'start_at' => $start, 'end_at' => $start,
        ]);
    }

    private function preview(array $filters)
    {
        return $this->actingAs($this->owner)->withSession(['current_organization' => $this->organization->id])
            ->postJson('/campaigns/lumora/preview', ['lumora_audience' => $filters]);
    }

    private function form(array $filters, array $overrides = []): array
    {
        $form = $this->webForm($this->template(), 'ignored');
        unset($form['contacts']);

        return array_merge($form, ['audience' => 'contacts', 'lumora_audience' => json_encode($filters)], $overrides);
    }

    private function latestCampaign(): ?Campaign
    {
        return Campaign::where('organization_id', $this->organization->id)->latest('id')->first();
    }

    // ───────────────────── المعاينة ─────────────────────

    /** @return array<string, array{0: array, 1: list<string>}> */
    public static function filters(): array
    {
        return [
            'tag' => [['tag_ids' => ['vip']], ['+966511000001', '+966511000002', '+966511000004']],
            'tag in one branch' => [['branch_ids' => [self::BRANCH], 'tag_ids' => ['vip']], ['+966511000001', '+966511000002']],
            'group' => [['group_ids' => ['g-1']], ['+966511000002']],
            'segment' => [['segment_ids' => ['s-1']], ['+966511000003']],
            'away 60 days' => [['last_visit_days' => 60], ['+966511000001', '+966511000003']],
            'no show this week' => [['booking_status' => 'no_show', 'booking_from' => '2026-11-24', 'booking_to' => '2026-12-01'], ['+966511000002']],
            'completed last month' => [['booking_status' => 'completed', 'booking_from' => '2026-10-01', 'booking_to' => '2026-10-31'], ['+966511000003']],
            'two filters' => [['tag_ids' => ['vip'], 'last_visit_days' => 60], ['+966511000001']],
        ];
    }

    /** @dataProvider filters */
    public function test_each_filter_picks_its_customers(array $filters, array $phones): void
    {
        $this->preview($filters)->assertOk()->assertJsonPath('matched', count($phones));

        $this->createFromWeb($this->form($filters))->assertRedirect('/campaigns');

        $recipients = Contact::whereIn('id', $this->latestCampaign()->recipientContactIds())->orderBy('phone')->pluck('phone')->all();
        $this->assertSame($phones, $recipients);
    }

    public function test_the_preview_splits_existing_new_and_over_the_limit(): void
    {
        // في المنشأة جهتان (سارة وMaitha)، فيتسع الحد لواحدة جديدة.
        $this->plan(['contacts_limit' => 3]);

        $this->preview(['tag_ids' => ['vip']])->assertOk()->assertJson([
            'matched' => 3,
            'existing' => 1,
            'to_create' => 1,
            'over_limit' => 1,
            'synced_at' => now()->subMinutes(12)->toIso8601String(),
            'sync_running' => false,
        ]);
    }

    /** جولة لاحقة على أكثر من صفحة ليست «المزامنة الأولى». */
    public function test_a_later_sync_on_several_pages_is_not_the_first_sync(): void
    {
        LumoraSyncState::where('connection_id', $this->connection->id)->first()->update(['cursor' => 'page-2']);

        $this->preview(['tag_ids' => ['vip']])->assertOk()->assertJsonPath('sync_running', false);
    }

    // ───────────────────── الحفظ ─────────────────────

    public function test_saving_creates_the_missing_contacts_and_keeps_the_filters(): void
    {
        $filters = ['tag_ids' => ['vip'], 'branch_ids' => [self::BRANCH]];
        $this->createFromWeb($this->form($filters))->assertRedirect('/campaigns');

        $campaign = $this->latestCampaign();
        $this->assertSame('contacts', $campaign->audience);
        $this->assertSame(Campaign::NO_CONTACT_GROUP, (int) $campaign->getRawOriginal('contact_group_id'));
        $huda = Contact::where('phone', '+966511000002')->sole();
        $this->assertSame('هدى علي', $huda->first_name);
        $this->assertSame([(int) $this->sara->id, (int) $huda->id], $campaign->recipientContactIds());
        $saved = array_intersect_key(json_decode($campaign->metadata, true)['lumora_audience'], $filters);
        ksort($saved);
        $this->assertSame(['branch_ids' => [self::BRANCH], 'tag_ids' => ['vip']], $saved);
    }

    public function test_only_the_matched_customers_receive_it(): void
    {
        $this->createFromWeb($this->form(['segment_ids' => ['s-1']]))->assertRedirect();
        $this->schedulerMinute();
        $this->dispatcherTick();

        $this->assertSame(['+966511000003'], array_column($this->templatesSent(), 'to'));
    }

    public function test_new_contacts_stop_at_the_plan_limit(): void
    {
        $this->plan(['contacts_limit' => 3]);

        $this->createFromWeb($this->form(['tag_ids' => ['vip']]))->assertRedirect('/campaigns');

        // سارة وواحدة جديدة. الثالثة فوق الحد.
        $this->assertSame(3, Contact::where('organization_id', $this->organization->id)->count());
        $this->assertCount(2, $this->latestCampaign()->recipientContactIds());
    }

    public function test_a_failed_save_leaves_no_new_contacts(): void
    {
        $before = Contact::where('organization_id', $this->organization->id)->count();
        Campaign::creating(fn () => throw new \RuntimeException('disk full'));

        $this->createFromWeb($this->form(['tag_ids' => ['vip']]))->assertStatus(500);

        $this->assertSame($before, Contact::where('organization_id', $this->organization->id)->count());
        $this->assertNull($this->latestCampaign());
    }

    public function test_a_deleted_contact_is_not_brought_back(): void
    {
        $this->sara->delete();

        $this->createFromWeb($this->form(['tag_ids' => ['vip'], 'branch_ids' => [self::BRANCH]]))->assertRedirect('/campaigns');

        $this->assertSame(['+966511000002'], Contact::whereIn('id', $this->latestCampaign()->recipientContactIds())->pluck('phone')->all());
        $this->assertSame(1, Contact::withTrashed()->where('phone', '+966511000001')->count());
    }

    public function test_no_match_is_refused(): void
    {
        $this->createFromWeb($this->form(['tag_ids' => ['nobody']]))->assertJsonValidationErrors('lumora_audience');
        $this->assertNull($this->latestCampaign());
    }

    /** باقي الشهر رسالتان والجمهور ثلاث: الرفض نفسه كـ«جهات محددة»، ولا جهات جديدة. */
    public function test_the_monthly_message_limit_is_checked_like_selected_contacts(): void
    {
        $this->plan(['contacts_limit' => -1, 'message_limit' => 2]);
        $before = Contact::where('organization_id', $this->organization->id)->count();

        $this->createFromWeb($this->form(['tag_ids' => ['vip']]))->assertJsonValidationErrors('lumora_audience');

        $this->assertNull($this->latestCampaign());
        $this->assertSame($before, Contact::where('organization_id', $this->organization->id)->count());
    }

    /** الوحيدة المطابقة ألغت اشتراكها التسويقي: لا حملة تفشل لاحقاً. */
    public function test_an_audience_that_can_receive_nothing_is_refused(): void
    {
        $this->sara->forceFill(['marketing_opted_out_at' => now()])->save();

        $this->createFromWeb($this->form(['tag_ids' => ['vip'], 'last_visit_days' => 60]))->assertJsonValidationErrors('lumora_audience');
        $this->assertNull($this->latestCampaign());
    }

    /** هدى محفوظة بصيغة قديمة («966511000002» بلا +): تُعدّ موجودة، ولا جهة ثانية لها. */
    public function test_a_contact_saved_in_an_old_format_is_reused(): void
    {
        $huda = $this->customer('966511000002', 'هدى');
        DB::table('contacts')->where('id', $huda->id)->update(['phone' => '966511000002']);

        $this->preview(['group_ids' => ['g-1']])->assertJsonPath('existing', 1)->assertJsonPath('to_create', 0);
        $this->createFromWeb($this->form(['group_ids' => ['g-1']]))->assertRedirect('/campaigns');

        $this->assertSame([(int) $huda->id], $this->latestCampaign()->recipientContactIds());
        $this->assertSame(1, Contact::where('organization_id', $this->organization->id)->where('phone', 'like', '%511000002')->count());
    }

    /** الموظف حذف جهة هدى وكان رقمها محفوظاً بلا «+»: لا تُنشأ لها جهة جديدة. */
    public function test_a_deleted_contact_in_an_old_format_is_not_created_again(): void
    {
        $huda = $this->customer('966511000002', 'هدى');
        DB::table('contacts')->where('id', $huda->id)->update(['phone' => '966511000002']);
        $huda->delete();

        $this->preview(['group_ids' => ['g-1']])->assertJsonPath('to_create', 0)->assertJsonPath('blocked', 1);
        $this->createFromWeb($this->form(['group_ids' => ['g-1']]))->assertJsonValidationErrors('lumora_audience');

        $this->assertSame(1, Contact::withTrashed()->where('organization_id', $this->organization->id)->where('phone', 'like', '%511000002')->count());
    }

    /** فرع القاهرة: حجز 23:30 بتوقيت القاهرة يوم 1 ديسمبر داخل الفترة التي تنتهي 1 ديسمبر. */
    public function test_the_booking_dates_use_each_branch_timezone(): void
    {
        $branches = $this->connection->branches;
        $branches[1]['timezone'] = 'Africa/Cairo';
        $this->connection->update(['branches' => $branches]);
        $this->client('c-cairo', '+966511000009', 'ريم', [], self::BRANCH_2);
        LumoraSyncedBooking::create([
            'organization_id' => $this->organization->id, 'connection_id' => $this->connection->id, 'branch_id' => self::BRANCH_2,
            'booking_id' => 'b-cairo', 'reference' => 'LUM-cairo', 'client_id' => 'c-cairo', 'phone_e164' => '+966511000009', 'status' => 'no_show',
            'start_at' => '2026-12-01 21:30:00', 'end_at' => '2026-12-01 22:00:00',
        ]);

        $this->preview(['booking_status' => 'no_show', 'booking_from' => '2026-11-24', 'booking_to' => '2026-12-01'])->assertJsonPath('matched', 2);
    }

    /** لامورا بطيئة وقت فتح فورم الحملة: ملف العميل في المحادثة لا يُعرض «متوقفة». */
    public function test_slow_filter_names_do_not_mark_lumora_down(): void
    {
        // فرعان × ثلاث قوائم × 1.5 ثانية: أكثر من ميزانية القراءة (8 ثوانٍ) لطلب واحد.
        $this->names = ['/client-tags' => [['id' => 'vip', 'name' => 'VIP']]];
        Http::fake(function ($request) {
            if (!str_contains($request->url(), '/oauth/token')) {
                usleep(1_500_000);
            }

            return $this->lumora($request);
        });

        $this->actingAs($this->owner)->withSession(['current_organization' => $this->organization->id])
            ->getJson('/campaigns/lumora/options')->assertOk();

        $this->assertFalse(Cache::has('lumora_down_' . $this->connection->id . '_' . $this->connection->version));
    }

    public function test_only_whatsapp_campaigns_can_use_lumora(): void
    {
        $this->createFromWeb($this->form(['tag_ids' => ['vip']], ['channel' => 'telegram', 'message' => 'hi']))->assertJsonValidationErrors('lumora_audience');
    }

    public function test_without_the_addon_lumora_is_not_offered_or_accepted(): void
    {
        Subscription::where('organization_id', $this->organization->id)->first()->plan->update(['metadata' => json_encode(['addons' => ['Flow builder' => true], 'message_limit' => -1])]);
        Cache::flush();

        $this->preview(['tag_ids' => ['vip']])->assertNotFound();
        $this->createFromWeb($this->form(['tag_ids' => ['vip']]))->assertJsonValidationErrors('lumora_audience');
        $this->actingAs($this->owner)->withSession(['current_organization' => $this->organization->id])
            ->get('/campaigns/create')->assertInertia(fn (Assert $page) => $page->where('lumoraAudience', null));
    }

    public function test_the_form_gets_the_branches_and_filter_names(): void
    {
        $this->names = [
            '/client-tags' => [['id' => 'vip', 'name' => 'VIP']],
            '/client-groups' => [['id' => 'g-1', 'name' => 'موظفات']],
            '/client-segments' => [['id' => 's-1', 'name' => 'غائبات']],
        ];

        $this->actingAs($this->owner)->withSession(['current_organization' => $this->organization->id])
            ->getJson('/campaigns/lumora/options')->assertOk()
            ->assertJsonPath('branches.0.name', 'العليا')
            ->assertJsonPath('statuses', ['pending', 'confirmed', 'completed', 'cancelled', 'no_show'])
            ->assertJsonPath('branches.0.tags', [['id' => 'vip', 'name' => 'VIP']])
            ->assertJsonPath('branches.0.groups', [['id' => 'g-1', 'name' => 'موظفات']])
            ->assertJsonPath('branches.0.segments', [['id' => 's-1', 'name' => 'غائبات']]);
    }

    public function test_the_campaign_page_shows_the_lumora_filters(): void
    {
        $this->createFromWeb($this->form(['tag_ids' => ['vip'], 'last_visit_days' => 30]))->assertRedirect();

        $this->actingAs($this->owner)->withSession(['current_organization' => $this->organization->id])
            ->get('/campaigns/' . $this->latestCampaign()->uuid)
            ->assertInertia(fn (Assert $page) => $page->where('lumoraAudience.last_visit_days', 30));
    }
}

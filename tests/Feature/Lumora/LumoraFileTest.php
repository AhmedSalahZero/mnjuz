<?php

namespace Tests\Feature\Lumora;

use App\Models\ActivityLog;
use App\Models\Chat;
use App\Models\ChatTicket;
use App\Models\Contact;
use App\Models\LumoraConnection;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** ملف العميل من لامورا داخل المحادثة. */
class LumoraFileTest extends LumoraTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->saraWrote();
        $this->connect();
    }

    public function test_the_file_shows_what_the_design_shows(): void
    {
        $this->bookings = [$this->booking('b1')];

        $this->file()->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('state', 'ok')
            ->assertJsonPath('customer.name', 'سارة أحمد')
            ->assertJsonPath('customer.phone', '+966500000001')
            ->assertJsonPath('customer.total_bookings', 5)
            ->assertJsonPath('customer.total_spent', 3840)
            ->assertJsonPath('customer.favorite_branch', 'الفرع الرئيسي')
            ->assertJsonPath('customer.country', 'SA')
            ->assertJsonPath('customer.tags.0.name', 'VIP')
            ->assertJsonPath('customer.groups.0.name', 'عملاء دائمون')
            ->assertJsonPath('customer.emergency_contacts.0.name', 'هدى')
            ->assertJsonPath('bookings.items.0.services', ['صبغة'])
            ->assertJsonPath('bookings.items.0.employees', ['منى'])
            ->assertJsonPath('bookings.items.0.start_at', '2026-12-20T17:30:00Z')
            ->assertJsonPath('branch.timezone', 'Asia/Riyadh')
            ->assertJsonPath('can_book', true);
    }

    /** القائمة المسموحة بالحرف: حقل جديد من لامورا لا يتسرّب. */
    public function test_nothing_else_from_lumora_reaches_the_browser(): void
    {
        $response = $this->file();
        $this->assertEqualsCanonicalizing([
            'name', 'phone', 'email', 'avatar_url', 'gender', 'date_of_birth', 'preferred_language', 'notes', 'referral_code', 'country',
            'last_visit_at', 'total_bookings', 'total_spent', 'favorite_branch', 'tags', 'groups', 'addresses', 'emergency_contacts',
        ], array_keys($response->json('customer')));
        foreach (['health_profile', 'Nuts', 'Knee', 'لا يظهر'] as $hidden) {
            $this->assertStringNotContainsString($hidden, json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_the_lookup_sends_the_full_international_number(): void
    {
        $this->file();
        parse_str(parse_url($this->calls('GET', '/clients')[0]->url(), PHP_URL_QUERY), $query);
        $this->assertSame('+966500000001', $query['phone']);
    }

    public function test_the_second_opening_reads_the_cache_and_refresh_reads_lumora(): void
    {
        $this->file();
        $count = count($this->lumora);
        $this->file()->assertJsonPath('state', 'ok');
        $this->assertCount($count, $this->lumora);

        $this->clients[0]['name'] = 'سارة علي';
        $this->file(null, ['refresh' => 1])->assertJsonPath('customer.name', 'سارة علي');
    }

    /** ملف خزّنته النسخة السابقة (بلا أزرار التغيير) لا يُقرأ بعد التحديث. */
    public function test_a_file_cached_by_the_previous_release_is_not_read(): void
    {
        $connection = LumoraConnection::sole();
        $connection->update(['scopes' => [...$connection->scopes, 'bookings:update', 'bookings:cancel', 'cancellation_reasons:read']]);
        $phone = \App\Services\PhoneService::toE164($this->contact->getRawOriginal('phone'));
        $old = "lumora_file_{$connection->id}_{$connection->version}_" . self::BRANCH . '_' . sha1($phone);
        \Illuminate\Support\Facades\Cache::put($old, encrypt([
            'branch' => $connection->branches[0],
            'id' => self::CUSTOMER,
            'customer' => ['name' => 'سارة قديمة'],
            'bookings' => ['items' => [['id' => 'b-1', 'reference' => 'LUM-1', 'status' => 'pending', 'start_at' => '2026-12-20T05:00:00Z',
                'end_at' => '2026-12-20T06:00:00Z', 'is_stay' => false, 'services' => ['قص'], 'employees' => ['منى'], 'total' => 100]], 'next' => null],
        ]), 120);

        $this->file()->assertOk()->assertJsonPath('state', 'ok')->assertJsonPath('customer.name', 'سارة أحمد');
    }

    public function test_a_customer_who_is_not_in_lumora_is_not_remembered_as_missing(): void
    {
        $client = array_pop($this->clients);
        $this->file()->assertJsonPath('state', 'not_found')->assertJsonMissingPath('customer');
        $this->clients = [$client];
        $this->file()->assertJsonPath('state', 'ok');
    }

    /** @dataProvider storedPhones */
    public function test_the_returned_number_must_be_the_same_number(string $phone, ?string $code, string $state): void
    {
        $this->clients = [$this->lumoraClient(['phone' => $phone, 'phone_country_code' => $code])];
        $this->file()->assertJsonPath('state', $state);
    }

    public static function storedPhones(): array
    {
        return [
            'local with zero' => ['0500000001', '+966', 'ok'],
            'local without zero' => ['500000001', '+966', 'ok'],
            'international' => ['+966500000001', '+966', 'ok'],
            'international without plus' => ['966500000001', null, 'ok'],
            'another number' => ['0500000002', '+966', 'not_found'],
            'another country' => ['0500000001', '+971', 'not_found'],
            'local without a country' => ['0500000001', null, 'not_found'],
        ];
    }

    public function test_two_customers_with_the_number_show_neither(): void
    {
        $this->clients[] = $this->lumoraClient(['id' => 'other', 'name' => 'هدى']);
        $this->file()->assertJsonPath('state', 'ambiguous')->assertJsonMissingPath('customer');
    }

    public function test_the_file_opens_on_the_branch_that_has_the_customer(): void
    {
        $this->twoBranches();
        $this->clients[0]['_branches'] = [self::BRANCH_2];
        $this->file()->assertJsonPath('state', 'ok')->assertJsonPath('branch.id', self::BRANCH_2)->assertJsonCount(2, 'branches');
        $this->file(null, ['branch' => self::BRANCH])->assertJsonPath('state', 'not_found');
        $this->file(null, ['branch' => self::BRANCH_4])->assertUnprocessable();
    }

    public function test_a_branch_that_was_taken_away_does_not_hide_the_other(): void
    {
        $this->twoBranches();
        $this->clients[0]['_branches'] = [self::BRANCH_2];
        $this->override = fn ($r) => $this->path($r) === '/clients' && str_contains($r->url(), self::BRANCH) && !str_contains($r->url(), self::BRANCH_2)
            ? $this->error(404, 'branch_not_found') : null;
        $this->file()->assertJsonPath('state', 'ok')->assertJsonPath('branch.id', self::BRANCH_2);
        $this->assertSame('active', LumoraConnection::first()->status);
    }

    /** فرع لم يُجب لا يعني أن العميل غير موجود. */
    public function test_an_unanswered_branch_is_never_reported_as_not_found(): void
    {
        $this->clients = [];
        $this->when('GET', '/clients', fn () => $this->error(404, 'branch_not_found'));
        $this->file()->assertJsonPath('state', 'branch_unavailable');
    }

    public function test_more_bookings_follow_the_cursor(): void
    {
        $this->when('GET', '/bookings', fn ($r) => str_contains($r->url(), 'cursor=next')
            ? $this->page([$this->booking('b2')])
            : $this->page([$this->booking('b1')], 'next'));
        $this->file()->assertJsonPath('bookings.next_cursor', 'next');
        $this->as($this->owner)->getJson("/chats/{$this->contact->uuid}/lumora/bookings?branch=" . self::BRANCH . '&cursor=next')
            ->assertOk()->assertJsonPath('items.0.id', 'b2')->assertJsonPath('next_cursor', null);
    }

    // ------------------------------------------------- من يفتح

    public function test_agents_with_hidden_numbers_see_masked_numbers(): void
    {
        $this->settings(['tickets' => ['active' => false, 'encrypt_contacts_for_agents' => true]]);
        $response = $this->file($this->member('agent'))->assertJsonPath('state', 'ok');
        $content = json_encode($response->json());
        $this->assertStringNotContainsString('500000001', $content);
        $this->assertStringNotContainsString('1112222', $content);
        // والبحث في لامورا بالرقم الكامل لا بالمخفيّ.
        parse_str(parse_url($this->calls('GET', '/clients')[0]->url(), PHP_URL_QUERY), $query);
        $this->assertSame('+966500000001', $query['phone']);
    }

    public function test_masking_is_applied_after_the_cache(): void
    {
        $this->settings(['tickets' => ['active' => false, 'encrypt_contacts_for_agents' => true]]);
        $this->file()->assertJsonPath('customer.phone', '+966500000001');
        $this->assertStringNotContainsString('500000001', json_encode($this->file($this->member('agent'))->json()));
    }

    public function test_an_agent_who_cannot_open_the_conversation_cannot_open_the_file(): void
    {
        $this->settings(['tickets' => ['active' => true, 'allow_agents_to_view_all_chats' => false]]);
        $agent = $this->member('agent');
        ChatTicket::create(['contact_id' => $this->contact->id, 'assigned_to' => $this->owner->id, 'status' => 'open', 'is_latest' => true]);
        $this->file($agent)->assertForbidden();
        $this->assertSame([], $this->lumora);
    }

    public function test_another_organizations_contact_is_not_found(): void
    {
        $other = $this->makeOrganization(User::factory()->create(['role' => 'user']));
        $contact = Contact::create(['uuid' => (string) Str::uuid(), 'organization_id' => $other->id, 'first_name' => 'X', 'phone' => '+966500000009', 'created_by' => $this->owner->id]);
        $this->file(null, [], $contact)->assertNotFound();
        $this->assertSame([], $this->lumora);
    }

    /** رقمٌ كتبه موظف ولم يراسلنا صاحبه لا يفتح ملفاً. */
    public function test_a_number_that_never_wrote_to_us_opens_nothing(): void
    {
        Chat::query()->delete();
        $this->file()->assertJsonPath('state', 'no_message');
        Chat::create(['organization_id' => $this->organization->id, 'contact_id' => $this->contact->id, 'type' => 'outbound', 'metadata' => '{}', 'status' => 'sent']);
        $this->file()->assertJsonPath('state', 'no_message');
        $this->assertSame([], $this->lumora);
    }

    public function test_imported_messages_do_not_count(): void
    {
        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
        Chat::query()->update(['chat_import_id' => 1]);
        $this->file()->assertJsonPath('state', 'no_message');
    }

    /** @dataProvider otherChannels */
    public function test_other_channels_open_nothing(string $channel): void
    {
        $this->contact->forceFill(['channel' => $channel])->saveQuietly();
        $this->file()->assertJsonPath('state', 'unsupported_channel');
        $this->assertSame([], $this->lumora);
    }

    public static function otherChannels(): array
    {
        return [['telegram'], ['webchat'], ['tiktok']];
    }

    public function test_a_local_number_without_a_country_opens_nothing(): void
    {
        $this->contact->forceFill(['phone' => '0537675751'])->saveQuietly();
        $this->file()->assertJsonPath('state', 'unsupported_phone');
        $this->assertSame([], $this->lumora);
    }

    public function test_the_addon_switched_off_stops_everything(): void
    {
        $this->planAddons([]);
        $this->file()->assertNotFound();
        $this->assertSame([], $this->lumora);
    }

    public function test_without_a_connection_nothing_is_called(): void
    {
        LumoraConnection::query()->delete();
        $this->file()->assertJsonPath('state', 'not_connected');
        $this->assertSame([], $this->lumora);
    }

    public function test_an_ended_subscription_reaches_nothing(): void
    {
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => now()->subDay()]);
        \App\Support\RequestLookupCache::forget('subscription:');
        \Illuminate\Support\Facades\Cache::flush();
        $this->file()->assertRedirect();
        $this->assertSame([], $this->lumora);
    }

    public function test_opening_a_file_is_logged_without_its_content(): void
    {
        $this->planAddons(['Lumora' => true], ['activity_log' => true]);
        $this->contact->forceFill(['first_name' => null, 'last_name' => null])->saveQuietly();
        (new \ReflectionProperty(\App\Services\ActivityLogger::class, 'featureCache'))->setValue(null, []);
        $this->file();
        $log = ActivityLog::where('event', 'lumora_file_opened')->sole();
        $this->assertStringNotContainsString('500000001', json_encode($log->toArray()));
        $this->assertStringNotContainsString('سارة', json_encode($log->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertContains('lumora_file_opened', collect(\App\Services\ActivityLogger::groups())->flatten());
        $this->assertNotSame('lumora_file_opened', \App\Services\ActivityLogger::describe('lumora_file_opened'));
    }

    /** طلب بطيء لا يكتب الجلسة، فلا يعيد المنشأة القديمة بعد التبديل. */
    public function test_the_request_does_not_write_the_session(): void
    {
        $this->file();
        $this->assertInstanceOf(\Illuminate\Session\NullSessionHandler::class, app('session.store')->getHandler());
    }

    // ------------------------------------------------- أعطال لامورا

    public function test_lumora_down_is_not_shown_as_no_bookings_and_is_not_repeated_at_once(): void
    {
        $this->when('GET', '/clients', fn () => $this->timeout());
        $this->file()->assertJsonPath('state', 'down')->assertJsonMissingPath('bookings');
        $this->assertSame('active', LumoraConnection::first()->status);

        $count = count($this->lumora);
        $this->file(null, ['refresh' => 1])->assertJsonPath('state', 'down');
        $this->assertCount($count, $this->lumora);

        $this->override = null;
        $this->travel(31)->seconds();
        $this->file()->assertJsonPath('state', 'ok');
    }

    public function test_a_failed_bookings_call_is_not_cached_as_empty(): void
    {
        $this->when('GET', '/bookings', fn () => $this->error(502, 'bad_gateway'));
        $this->file()->assertJsonPath('state', 'down');
        $this->override = null;
        $this->bookings = [$this->booking('b1')];
        $this->travel(31)->seconds();
        $this->file()->assertJsonCount(1, 'bookings.items');
    }

    public function test_rate_limited_waits_for_the_time_lumora_asked(): void
    {
        $this->when('GET', '/clients', fn () => $this->error(429, 'rate_limited', [], ['Retry-After' => '45']));
        $this->file()->assertJsonPath('state', 'busy');
        $this->override = null;
        $this->travel(40)->seconds();
        $this->file()->assertJsonPath('state', 'busy');
        $this->travel(6)->seconds();
        $this->file()->assertJsonPath('state', 'ok');
    }

    public function test_a_tag_list_that_fails_does_not_hide_the_file(): void
    {
        $this->when('GET', '/client-tags', fn () => $this->error(403, 'insufficient_scope'));
        $this->file()->assertJsonPath('state', 'ok')->assertJsonPath('customer.tags', []);
    }

    /** اشتراك لامورا انتهى ثم تجدّد: يعود وحده بلا ربط جديد. */
    public function test_lumora_plan_ended_recovers_by_itself(): void
    {
        $this->when('GET', '/clients', fn () => $this->error(403, 'feature_unavailable'));
        $this->file()->assertJsonPath('state', 'lumora_plan');
        $this->assertSame('unavailable', LumoraConnection::first()->status);
        $this->override = null;
        $this->file()->assertJsonPath('state', 'ok');
        $this->assertSame('active', LumoraConnection::first()->status);
    }

    public function test_the_six_request_limit_answers_busy(): void
    {
        $id = LumoraConnection::first()->id;
        $locks = array_map(fn ($n) => \Illuminate\Support\Facades\Cache::lock("lumora_slot_{$id}_{$n}", 60), range(0, 5));
        array_walk($locks, fn ($lock) => $this->assertTrue($lock->get()));
        $this->file()->assertJsonPath('state', 'busy');
        $this->assertSame([], $this->calls('GET', '/clients'));
    }

    // ------------------------------------------------- صفحة المحادثات

    public function test_the_chat_page_knows_about_lumora_on_the_list_and_on_a_direct_link(): void
    {
        foreach (['/chats', '/chats/' . $this->contact->uuid] as $url) {
            $this->as($this->owner)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('lumora.connected', true));
        }
        LumoraConnection::query()->update(['status' => 'reconnect_required']);
        $this->as($this->owner)->get('/chats')->assertInertia(fn (Assert $page) => $page->where('lumora.connected', true));
        $this->planAddons([]);
        $this->as($this->owner)->get('/chats')->assertInertia(fn (Assert $page) => $page->where('lumora.connected', false));
    }

    private function twoBranches(): void
    {
        $branches = [['id' => self::BRANCH, 'name' => 'الأول', 'timezone' => 'Asia/Riyadh'], ['id' => self::BRANCH_2, 'name' => 'الثاني', 'timezone' => 'Asia/Riyadh']];
        LumoraConnection::first()->update(['branches' => $branches, 'available_branches' => $branches]);
    }
}

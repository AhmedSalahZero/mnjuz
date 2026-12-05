<?php

namespace Tests\Feature\Lumora;

use App\Jobs\ProcessLumoraEvent;
use App\Models\ChatLog;
use App\Models\ChatTicketLog;
use App\Models\Contact;
use App\Models\LumoraSyncedBooking;
use App\Models\LumoraSyncedClient;
use App\Models\LumoraConnection;
use App\Models\LumoraWebhookEvent;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/** أحداث لامورا: التوقيع، ومنع التكرار، والنسخة المحلية، وسطر الموظف. */
class LumoraWebhookTest extends LumoraTestCase
{
    private const HOOK_SECRET = 'whsec_test_secret';

    private LumoraConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->connect(['webhook_secret' => self::HOOK_SECRET]);
        $this->bookings = [$this->booking('b-1', ['status' => 'confirmed'])];
    }

    private function event(string $type, array $merge = []): array
    {
        return array_replace_recursive([
            'event_id' => (string) Str::uuid(),
            'event' => $type,
            'schema_version' => 1,
            'occurred_at' => '2026-12-01T08:59:00.000Z',
            'branch_id' => self::BRANCH,
            'resource' => ['type' => 'booking', 'id' => 'b-1', 'version' => 1796277600123],
            'origin' => ['channel' => 'panel', 'app_id' => null],
            'correlation_id' => 'req_1',
            'causation_id' => null,
            'data' => ['booking' => ['id' => 'b-1']],
        ], $merge);
    }

    private function deliver(array $event, array $options = [])
    {
        $raw = $options['raw'] ?? json_encode($event);
        $timestamp = $options['timestamp'] ?? now()->timestamp;
        $signature = $options['signature'] ?? 'v1=' . hash_hmac('sha256', "{$timestamp}.{$event['event_id']}.{$raw}", $options['secret'] ?? self::HOOK_SECRET);
        $uuid = $options['uuid'] ?? $this->connection->uuid;

        return $this->call('POST', "/webhook/lumora/{$uuid}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_LUMORA_EVENT_ID' => $event['event_id'],
            'HTTP_LUMORA_EVENT_TYPE' => $event['event'],
            'HTTP_LUMORA_TIMESTAMP' => (string) $timestamp,
            'HTTP_LUMORA_SIGNATURE' => $signature,
        ], $raw);
    }

    // ------------------------------------------------- الاستقبال

    public function test_a_signed_event_is_stored_and_queued(): void
    {
        Queue::fake();
        $event = $this->event('booking.created');

        $this->deliver($event)->assertOk();

        $row = LumoraWebhookEvent::sole();
        $this->assertSame($event['event_id'], $row->event_id);
        $this->assertSame('pending', $row->status);
        $this->assertSame(1796277600123, (int) $row->resource_version);
        Queue::assertPushed(ProcessLumoraEvent::class, fn ($job) => $job->eventId === $row->id && $job->queue === 'default');
        $this->assertNotNull($this->connection->fresh()->webhook_received_at);
    }

    public function test_a_wrong_signature_is_refused(): void
    {
        Queue::fake();
        $this->deliver($this->event('booking.created'), ['secret' => 'another'])->assertStatus(401);
        $this->deliver($this->event('booking.created'), ['signature' => 'v2=abc'])->assertStatus(401);
        $this->deliver($this->event('booking.created'), ['signature' => ''])->assertStatus(401);
        $this->assertSame(0, LumoraWebhookEvent::count());
        Queue::assertNothingPushed();
    }

    /** وقت تدوير السر: توقيعان، ويكفي أن يطابق أحدهما. */
    public function test_during_rotation_either_signature_passes(): void
    {
        Queue::fake();
        $event = $this->event('booking.created');
        $raw = json_encode($event);
        $ts = now()->timestamp;
        $old = hash_hmac('sha256', "{$ts}.{$event['event_id']}.{$raw}", 'old-secret');
        $new = hash_hmac('sha256', "{$ts}.{$event['event_id']}.{$raw}", self::HOOK_SECRET);

        $this->deliver($event, ['raw' => $raw, 'timestamp' => $ts, 'signature' => "v1={$old},v1={$new}"])->assertOk();

        // بعد أن حفظ التاجر الجديد: القديم وحده لا يكفي.
        $other = $this->event('booking.created');
        $raw = json_encode($other);
        $this->deliver($other, ['raw' => $raw, 'signature' => 'v1=' . hash_hmac('sha256', "{$ts}.{$other['event_id']}.{$raw}", 'old-secret')])->assertStatus(401);
    }

    public function test_an_old_timestamp_is_refused(): void
    {
        Queue::fake();
        $this->deliver($this->event('booking.created'), ['timestamp' => now()->subSeconds(301)->timestamp])->assertStatus(401);
        $this->deliver($this->event('booking.created'), ['timestamp' => now()->addSeconds(301)->timestamp])->assertStatus(401);
        $this->deliver($this->event('booking.created'), ['timestamp' => now()->subSeconds(299)->timestamp])->assertOk();
    }

    public function test_a_changed_body_breaks_the_signature(): void
    {
        Queue::fake();
        $event = $this->event('booking.created');
        $ts = now()->timestamp;
        $signature = 'v1=' . hash_hmac('sha256', "{$ts}.{$event['event_id']}." . json_encode($event), self::HOOK_SECRET);
        $event['branch_id'] = self::BRANCH_2;

        $this->deliver($event, ['timestamp' => $ts, 'signature' => $signature])->assertStatus(401);
    }

    public function test_the_same_event_twice_is_kept_once(): void
    {
        Queue::fake();
        $event = $this->event('booking.created');
        $this->deliver($event)->assertOk();
        $this->deliver($event)->assertOk();

        $this->assertSame(1, LumoraWebhookEvent::count());
        Queue::assertPushed(ProcessLumoraEvent::class, 1);
    }

    public function test_a_branch_the_merchant_did_not_choose_is_ignored(): void
    {
        Queue::fake();
        $this->deliver($this->event('booking.created', ['branch_id' => self::BRANCH_2]))->assertOk();
        $this->assertSame(0, LumoraWebhookEvent::count());
    }

    public function test_an_unknown_connection_or_a_closed_addon_answers_410(): void
    {
        $this->deliver($this->event('booking.created'), ['uuid' => (string) Str::uuid()])->assertStatus(410);
        $this->planAddons([]);
        $this->deliver($this->event('booking.created'))->assertStatus(410);
        $this->assertSame(0, LumoraWebhookEvent::count());
    }

    public function test_without_a_saved_secret_nothing_is_accepted(): void
    {
        $this->connection->update(['webhook_secret' => null]);
        $this->deliver($this->event('booking.created'))->assertStatus(401);
    }

    public function test_a_huge_body_is_refused(): void
    {
        $event = $this->event('booking.created', ['data' => ['note' => str_repeat('x', 300 * 1024)]]);
        $this->deliver($event)->assertStatus(413);
        $this->assertSame(0, LumoraWebhookEvent::count());
    }

    public function test_the_health_profile_is_never_stored(): void
    {
        Queue::fake();
        $event = $this->event('client.updated', [
            'resource' => ['type' => 'client', 'id' => self::CUSTOMER],
            'data' => ['id' => self::CUSTOMER, 'name' => 'سارة', 'phone' => '+966500000001', 'health_profile' => ['allergies' => ['Nuts']]],
        ]);
        $this->deliver($event)->assertOk();

        $this->assertStringNotContainsString('Nuts', json_encode(LumoraWebhookEvent::sole()->payload));
        $this->assertStringNotContainsString('health', json_encode(LumoraWebhookEvent::sole()->payload));
    }

    // ------------------------------------------------- المعالجة

    public function test_a_booking_event_reads_the_booking_from_lumora(): void
    {
        $this->deliver($this->event('booking.created'))->assertOk();

        $this->assertCount(1, $this->calls('GET', '/bookings/b-1'));
        $row = LumoraSyncedBooking::sole();
        $this->assertSame('confirmed', $row->status);
        $this->assertSame('LUM-b-1', $row->reference);
        $this->assertSame(self::CUSTOMER, $row->client_id);
        $this->assertSame('+966500000001', $row->phone_e164);
        $this->assertSame(['صبغة'], $row->service_names);
        $this->assertSame('done', LumoraWebhookEvent::sole()->status);
    }

    /** رقم الحجز محلي («0500000001»): كود الدولة من عميل لامورا، يُقرأ مرة واحدة. */
    public function test_the_local_booking_number_gets_its_country_code_from_the_client(): void
    {
        $this->deliver($this->event('booking.created'))->assertOk();
        $this->assertCount(1, $this->calls('GET', '/clients/' . self::CUSTOMER));
        $this->assertSame('+966500000001', LumoraSyncedClient::sole()->phone_e164);

        // العميل صار معروفاً: الحدث التالي لا يقرؤه ثانية.
        $this->deliver($this->event('booking.updated', ['resource' => ['version' => 1796277600999]]))->assertOk();
        $this->assertCount(1, $this->calls('GET', '/clients/' . self::CUSTOMER));
        $this->assertSame('+966500000001', LumoraSyncedBooking::sole()->phone_e164);
    }

    /** حدث أقدم يصل بعد أحدث: لا يغيّر ما عُرف. */
    public function test_an_older_event_after_a_newer_one_changes_nothing(): void
    {
        $this->deliver($this->event('booking.status_changed', ['resource' => ['version' => 200], 'data' => ['from' => 'pending', 'to' => 'cancelled']]))->assertOk();
        $this->bookings[0]['status'] = 'cancelled';
        $this->deliver($this->event('booking.status_changed', ['resource' => ['version' => 300], 'data' => ['from' => 'confirmed', 'to' => 'cancelled']]))->assertOk();
        $this->deliver($this->event('booking.status_changed', ['resource' => ['version' => 100], 'data' => ['from' => 'pending', 'to' => 'confirmed']]))->assertOk();

        $this->assertSame('cancelled', LumoraSyncedBooking::sole()->status);
        $this->assertSame(300, (int) LumoraSyncedBooking::sole()->version);
        $this->assertSame('stale', LumoraWebhookEvent::orderByDesc('id')->first()->status);
    }

    public function test_a_deleted_booking_is_marked_deleted(): void
    {
        $this->deliver($this->event('booking.created'))->assertOk();
        $this->bookings = [];
        $this->deliver($this->event('booking.deleted', ['resource' => ['version' => 1796277600999], 'data' => ['id' => 'b-1', 'reference' => 'LUM-b-1']]))->assertOk();

        $this->assertNotNull(LumoraSyncedBooking::sole()->deleted_at);
    }

    public function test_a_client_event_updates_the_copy(): void
    {
        $this->clients[0]['segment_ids'] = ['seg-1'];
        $this->deliver($this->event('client.updated', [
            'resource' => ['type' => 'client', 'id' => self::CUSTOMER, 'version' => 5],
            'data' => ['id' => self::CUSTOMER, 'name' => 'سارة أحمد', 'phone' => '0500000001', 'phone_country_code' => '+966', 'tag_ids' => ['tag-1'], 'group_ids' => [], 'segment_ids' => ['seg-1'], 'last_visit_at' => '2026-10-30T10:00:00Z'],
        ]))->assertOk();

        $client = LumoraSyncedClient::sole();
        $this->assertSame('+966500000001', $client->phone_e164);
        $this->assertSame(['tag-1'], $client->tag_ids);
        $this->assertSame(['seg-1'], $client->segment_ids);
        $this->assertSame('2026-10-30 10:00:00', $client->last_visit_at->utc()->toDateTimeString());
    }

    /** حدث فيه الاسم والرقم وحدهما: الوسوم وآخر زيارة تبقى كما في لامورا. */
    public function test_a_partial_client_event_keeps_the_tags_and_last_visit(): void
    {
        $this->deliver($this->event('client.updated', [
            'resource' => ['type' => 'client', 'id' => self::CUSTOMER, 'version' => 5],
            'data' => ['id' => self::CUSTOMER, 'name' => 'سارة محمد', 'phone' => '0500000001', 'phone_country_code' => '+966'],
        ]))->assertOk();

        $this->assertCount(1, $this->calls('GET', '/clients/' . self::CUSTOMER));
        $client = LumoraSyncedClient::sole();
        $this->assertSame(['tag-1'], $client->tag_ids);
        $this->assertSame(['group-1'], $client->group_ids);
        $this->assertSame('2026-10-30 10:00:00', $client->last_visit_at->utc()->toDateTimeString());
    }

    /** العميل لم يعد في الفرع (اتمسح أو اتشال): صفه يُحذف من النسخة. */
    public function test_a_client_lumora_no_longer_has_leaves_the_copy(): void
    {
        $this->deliver($this->event('client.updated', ['resource' => ['type' => 'client', 'id' => self::CUSTOMER, 'version' => 5]]))->assertOk();
        $this->assertSame(1, LumoraSyncedClient::count());

        $this->clients = [];
        $this->deliver($this->event('client.updated', ['resource' => ['type' => 'client', 'id' => self::CUSTOMER, 'version' => 6]]))->assertOk();

        $this->assertSame(0, LumoraSyncedClient::count());
        $this->assertSame('done', LumoraWebhookEvent::orderByDesc('id')->first()->status);
    }

    /** 404 في فرع لا يمسح نسخة العميل نفسه في فرع آخر. */
    public function test_a_client_gone_from_one_branch_stays_in_the_other(): void
    {
        $branches = [['id' => self::BRANCH, 'name' => 'الفرع الرئيسي', 'timezone' => 'Asia/Riyadh'], ['id' => self::BRANCH_2, 'name' => 'فرع الرياض', 'timezone' => 'Asia/Riyadh']];
        $this->connection->update(['branches' => $branches, 'available_branches' => $branches]);
        $this->clients[0]['_branches'] = [self::BRANCH, self::BRANCH_2];
        foreach ([self::BRANCH, self::BRANCH_2] as $branch) {
            $this->deliver($this->event('client.updated', ['branch_id' => $branch, 'resource' => ['type' => 'client', 'id' => self::CUSTOMER, 'version' => 5]]))->assertOk();
        }
        $this->assertSame(2, LumoraSyncedClient::count());

        $this->override = fn ($r) => $r->method() === 'GET' && $this->path($r) === '/clients/' . self::CUSTOMER
            && str_contains($r->url(), 'branch_id=' . self::BRANCH_2) ? $this->error(404, 'not_found') : null;
        $this->deliver($this->event('client.updated', ['branch_id' => self::BRANCH_2, 'resource' => ['type' => 'client', 'id' => self::CUSTOMER, 'version' => 6]]))->assertOk();

        $this->assertSame([self::BRANCH], LumoraSyncedClient::pluck('branch_id')->all());
    }

    /** لامورا متوقفة عند قراءة العميل: نسخته تبقى والحدث يعاد لاحقاً. */
    public function test_lumora_down_on_a_client_event_keeps_the_copy_and_the_event(): void
    {
        $this->deliver($this->event('client.updated', ['resource' => ['type' => 'client', 'id' => self::CUSTOMER, 'version' => 5]]))->assertOk();
        $this->assertSame(1, LumoraSyncedClient::count());

        $this->when('GET', '/clients/' . self::CUSTOMER, fn () => $this->error(503, 'unavailable'));
        $this->deliver($this->event('client.updated', ['resource' => ['type' => 'client', 'id' => self::CUSTOMER, 'version' => 6]]))->assertOk();

        $this->assertSame(1, LumoraSyncedClient::count());
        $this->assertSame('pending', LumoraWebhookEvent::orderByDesc('id')->first()->status);
    }

    /** لامورا متوقفة: الحدث لا يضيع، يعاد لاحقاً. */
    public function test_lumora_down_keeps_the_event_for_a_retry(): void
    {
        $this->when('GET', '/bookings/b-1', fn () => $this->error(503, 'unavailable'));
        $this->deliver($this->event('booking.created'))->assertOk();

        $row = LumoraWebhookEvent::sole();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertSame(0, LumoraSyncedBooking::count());

        $this->override = null;
        \Illuminate\Support\Facades\Cache::flush();
        (new ProcessLumoraEvent($row->id))->handle();
        $this->assertSame('done', $row->fresh()->status);
        $this->assertSame(1, LumoraSyncedBooking::count());
    }

    /** خطأ غير متوقع (قاعدة البيانات مثلاً): الحدث لا يبقى «قيد المعالجة» إلى الأبد. */
    public function test_an_unexpected_error_keeps_the_event_for_a_retry_then_fails_it(): void
    {
        $this->when('GET', '/bookings/b-1', fn () => throw new \RuntimeException('deadlock'));
        $this->deliver($this->event('booking.created'))->assertOk();

        $row = LumoraWebhookEvent::sole();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, (int) $row->attempts);

        for ($i = 0; $i < count(ProcessLumoraEvent::BACKOFF); $i++) {
            (new ProcessLumoraEvent($row->id))->handle();
        }
        $this->assertSame('failed', $row->fresh()->status);
    }

    /** عامل توقف وسط المعالجة: الإعادة تُحتسب، فلا يدور الحدث بلا نهاية. */
    public function test_a_stuck_event_counts_its_attempts(): void
    {
        $this->deliver($this->event('booking.created'));
        $row = LumoraWebhookEvent::sole();
        $row->update(['status' => 'processing', 'attempts' => count(ProcessLumoraEvent::BACKOFF), 'updated_at' => now()->subMinutes(11)]);

        \App\Services\Lumora\LumoraSync::resendStuckEvents();

        $this->assertSame('failed', $row->fresh()->status);
    }

    /** حدثان لحجز واحد في اللحظة نفسها: الثاني ينتظر الأول ولا يقرأ النسخة قبله. */
    public function test_events_of_one_connection_wait_for_each_other(): void
    {
        Queue::fake();
        $this->deliver($this->event('booking.created'));
        $row = LumoraWebhookEvent::sole();
        $lock = \Illuminate\Support\Facades\Cache::lock("lumora_events_{$this->connection->id}", 60);
        $this->assertTrue($lock->get());

        (new ProcessLumoraEvent($row->id))->handle();
        $this->assertSame('pending', $row->fresh()->status);
        $this->assertSame(0, LumoraSyncedBooking::count());
        // مهمة جديدة بتأخير ثابت، لا release تستهلك محاولات المهمة نفسها.
        Queue::assertPushed(ProcessLumoraEvent::class, fn ($job) => $job->eventId === $row->id && $job->delay?->equalTo(now()->addSeconds(15)));

        $lock->release();
        (new ProcessLumoraEvent($row->id))->handle();
        $this->assertSame('done', $row->fresh()->status);
    }

    /** طابور sync: الحدث المنتظر لا يعيد نفسه فوراً بلا نهاية، ويبقى لـ lumora:sync. */
    public function test_a_busy_connection_on_the_sync_queue_leaves_the_event_pending(): void
    {
        $lock = \Illuminate\Support\Facades\Cache::lock("lumora_events_{$this->connection->id}", 60);
        $this->assertTrue($lock->get());

        $this->deliver($this->event('booking.created'))->assertOk();

        $this->assertSame('pending', LumoraWebhookEvent::sole()->status);
        $this->assertSame(0, LumoraSyncedBooking::count());
        $lock->release();
    }

    // ------------------------------------------------- سطر الموظف

    public function test_a_cancellation_adds_a_line_to_the_customers_conversation(): void
    {
        $this->saraWrote();
        $this->bookings[0]['status'] = 'cancelled';
        $this->bookings[0]['start_at'] = '2026-12-05T07:00:00Z';

        $this->deliver($this->event('booking.status_changed', ['data' => ['from' => 'confirmed', 'to' => 'cancelled']]))->assertOk();

        $line = ChatTicketLog::where('contact_id', $this->contact->id)->latest('id')->first();
        $this->assertNotNull($line);
        $this->assertStringContainsString('LUM-b-1', $line->description);
        $this->assertStringContainsString('10:00', $line->description);
        $this->assertTrue(ChatLog::where('entity_type', 'ticket')->where('entity_id', $line->id)->exists());
    }

    public function test_the_line_is_in_the_owners_language(): void
    {
        $this->saraWrote();
        $this->owner->forceFill(['language' => 'ar'])->save();
        $this->bookings[0]['status'] = 'cancelled';

        $this->deliver($this->event('booking.status_changed', ['data' => ['from' => 'confirmed', 'to' => 'cancelled']]))->assertOk();
        $this->assertStringContainsString('أُلغي', ChatTicketLog::latest('id')->first()->description);

        $this->owner->forceFill(['language' => 'en'])->save();
        $this->deliver($this->event('booking.created', ['resource' => ['version' => 1796277600999]]))->assertOk();
        $this->assertStringContainsString('booked', ChatTicketLog::latest('id')->first()->description);
    }

    public function test_without_a_contact_no_line_and_no_new_contact(): void
    {
        // هدى حجزت من موقع لامورا ولم تراسل المنشأة.
        $this->bookings[0]['customer'] = ['id' => 'huda', 'name' => 'هدى', 'phone' => '+966511112222', 'email' => null];
        $contacts = Contact::count();
        $lines = ChatTicketLog::count();
        $this->deliver($this->event('booking.created'))->assertOk();

        $this->assertSame($contacts, Contact::count());
        $this->assertSame($lines, ChatTicketLog::count());
    }

    public function test_a_reschedule_is_told_apart_from_other_updates(): void
    {
        $this->saraWrote();
        $this->deliver($this->event('booking.created', ['resource' => ['version' => 1]]))->assertOk();
        $before = ChatTicketLog::count();

        // ملاحظات تغيّرت فقط: لا سطر.
        $this->deliver($this->event('booking.updated', ['resource' => ['version' => 2]]))->assertOk();
        $this->assertSame($before, ChatTicketLog::count());

        // الموعد تغيّر.
        $this->bookings[0]['start_at'] = '2026-12-21T17:30:00Z';
        $this->bookings[0]['end_at'] = '2026-12-21T18:00:00Z';
        $this->deliver($this->event('booking.updated', ['resource' => ['version' => 3]]))->assertOk();
        $this->assertSame($before + 1, ChatTicketLog::count());
        $this->assertSame('2026-12-21 17:30:00', LumoraSyncedBooking::sole()->notified_start_at->utc()->toDateTimeString());
    }
}

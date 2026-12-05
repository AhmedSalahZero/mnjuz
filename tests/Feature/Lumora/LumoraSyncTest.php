<?php

namespace Tests\Feature\Lumora;

use App\Jobs\ProcessLumoraEvent;
use App\Models\ChatTicketLog;
use App\Models\LumoraConnection;
use App\Models\LumoraSyncedBooking;
use App\Models\LumoraSyncedClient;
use App\Models\LumoraSyncState;
use App\Models\LumoraWebhookEvent;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Queue;

/** مزامنة updated_since: تعوّض ما فات الأحداث، ولا ترسل شيئاً. */
class LumoraSyncTest extends LumoraTestCase
{
    private LumoraConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->connect(['webhook_secret' => 'x']);
        $this->clients = [$this->lumoraClient()];
        $this->bookings = [$this->booking('b-1', ['status' => 'completed'])];
    }

    private function sync(): void
    {
        $this->artisan('lumora:sync')->assertSuccessful();
    }

    private function lists(string $path): array
    {
        return array_values(array_filter($this->lumora, fn (HttpRequest $r) => $r->method() === 'GET' && $this->path($r) === $path && !isset($r->data()['phone'])));
    }

    public function test_the_first_run_copies_all_clients_and_recent_bookings(): void
    {
        $this->sync();

        $client = LumoraSyncedClient::sole();
        $this->assertSame(self::CUSTOMER, $client->client_id);
        $this->assertSame('+966500000001', $client->phone_e164);
        $this->assertSame(['tag-1'], $client->tag_ids);
        $this->assertSame('completed', LumoraSyncedBooking::sole()->status);

        $bookingsQuery = $this->lists('/bookings')[0]->data();
        $this->assertSame('2026-06-04', $bookingsQuery['from']);
        $this->assertArrayNotHasKey('updated_since', $bookingsQuery);
        $this->assertArrayNotHasKey('updated_since', $this->lists('/clients')[0]->data());
        $this->assertNotNull(LumoraSyncState::where('kind', 'clients')->sole()->completed_at);
    }

    /**
     * الحجز نُسخ قبل عميله (العميل لم يظهر في قائمة الجولة)، ثم لم يتغيّر:
     * يأخذ رقم العميل حين يُنسخ العميل في جولة لاحقة.
     */
    public function test_bookings_copied_before_their_client_get_the_number_later(): void
    {
        $saved = $this->clients;
        $this->clients = [];
        $this->sync();
        $this->assertNull(LumoraSyncedBooking::sole()->phone_e164);

        $this->clients = $saved;
        $this->travel(30)->minutes();
        // الحجز لم يتغيّر: لا يعود في updated_since.
        $this->override = fn (HttpRequest $r) => $this->path($r) === '/bookings' && !isset($r->data()['phone']) ? $this->page([]) : null;
        $this->sync();

        $this->assertSame('+966500000001', LumoraSyncedClient::sole()->phone_e164);
        $this->assertSame('+966500000001', LumoraSyncedBooking::sole()->phone_e164);
    }

    public function test_the_next_run_asks_only_for_changes(): void
    {
        $this->sync();
        $this->travel(30)->minutes();
        $this->lumora = [];
        $this->sync();

        // من بداية الجولة السابقة، ناقص 5 دقائق احتياطاً.
        $this->assertSame('2026-12-01T08:55:00Z', $this->lists('/clients')[0]->data()['updated_since']);
        $this->assertSame('2026-12-01T08:55:00Z', $this->lists('/bookings')[0]->data()['updated_since']);
    }

    /** 2500 عميل: 25 صفحة. لامورا توقفت في الصفحة 12، والجولة التالية تكمل منها. */
    public function test_many_pages_and_a_failure_midway_continue_next_time(): void
    {
        $this->clients = array_map(fn ($i) => $this->lumoraClient(['id' => "c-{$i}", 'phone' => '05' . str_pad((string) $i, 8, '0', STR_PAD_LEFT)]), range(1, 2500));
        $pages = 0;
        $this->override = function (HttpRequest $r) use (&$pages) {
            if ($this->path($r) === '/clients' && !isset($r->data()['phone']) && ++$pages === 12) {
                return $this->error(503, 'unavailable');
            }

            return null;
        };

        $this->sync();
        $this->assertSame(1100, LumoraSyncedClient::count());
        $state = LumoraSyncState::where('kind', 'clients')->sole();
        $this->assertSame('1100', $state->cursor);
        $this->assertNull($state->completed_at);

        $this->override = null;
        \Illuminate\Support\Facades\Cache::flush();
        $this->sync();
        $this->assertSame(2500, LumoraSyncedClient::count());
        $this->assertNotNull($state->fresh()->completed_at);
        $this->assertNull($state->fresh()->cursor);
    }

    public function test_a_down_lumora_does_not_stop_other_organizations(): void
    {
        $this->when('GET', '/clients', fn () => $this->error(503, 'unavailable'));
        $this->sync();
        $this->assertSame('down', LumoraSyncState::where('kind', 'clients')->sole()->last_error);
    }

    public function test_the_sync_never_writes_lines_or_runs_rules(): void
    {
        $this->saraWrote();
        $lines = ChatTicketLog::count();
        $this->sync();
        $this->assertSame($lines, ChatTicketLog::count());
    }

    public function test_disconnecting_wipes_the_copy(): void
    {
        $this->sync();
        $this->as($this->owner)->delete('/settings/plugins/lumora')->assertRedirect();

        $this->assertSame(0, LumoraSyncedClient::count());
        $this->assertSame(0, LumoraSyncedBooking::count());
        $this->assertSame(0, LumoraSyncState::count());
    }

    public function test_another_lumora_app_wipes_the_old_copy_and_secret(): void
    {
        $this->sync();
        $this->connection->update(['app_id' => 'old-app']);
        Queue::fake();

        $this->as($this->owner)->post('/settings/plugins/lumora', ['client_id' => 'client-1', 'client_secret' => self::SECRET])->assertSessionHasNoErrors();

        $this->assertSame(0, LumoraSyncedClient::count());
        $this->assertSame(0, LumoraSyncState::count());
        $this->assertNull($this->connection->fresh()->webhook_secret);
        // نسخة جديدة من التطبيق الجديد تبدأ فوراً.
        Queue::assertPushed(\App\Jobs\SyncLumoraConnection::class);
    }

    public function test_reconnecting_the_same_app_keeps_the_copy_and_secret(): void
    {
        $this->sync();
        Queue::fake();

        $this->as($this->owner)->post('/settings/plugins/lumora', ['client_id' => 'client-1', 'client_secret' => self::SECRET])->assertSessionHasNoErrors();

        $this->assertSame(1, LumoraSyncedClient::count());
        $this->assertSame('x', $this->connection->fresh()->webhook_secret);
    }

    public function test_a_removed_branch_loses_its_copy(): void
    {
        $this->branchIds = [self::BRANCH, self::BRANCH_2];
        $this->connection->update([
            'available_branches' => [$this->branch(self::BRANCH), $this->branch(self::BRANCH_2)],
            'branches' => [$this->branch(self::BRANCH), $this->branch(self::BRANCH_2)],
        ]);
        $this->clients = [$this->lumoraClient(['_branches' => [self::BRANCH, self::BRANCH_2]])];
        $this->sync();
        $this->assertSame(2, LumoraSyncedClient::count());

        $this->as($this->owner)->put('/settings/plugins/lumora/branches', ['branches' => [self::BRANCH]])->assertSessionHasNoErrors();

        $this->assertSame([self::BRANCH], LumoraSyncedClient::pluck('branch_id')->all());
        $this->assertSame(0, LumoraSyncState::where('branch_id', self::BRANCH_2)->count());
    }

    /** التطبيق نفسه لم يعد يعطي فرع الملقا: نسخته تُمسح كما لو أزاله التاجر. */
    public function test_a_branch_the_same_app_no_longer_grants_loses_its_copy(): void
    {
        $this->branchIds = [self::BRANCH, self::BRANCH_2];
        $this->connection->update([
            'available_branches' => [$this->branch(self::BRANCH), $this->branch(self::BRANCH_2)],
            'branches' => [$this->branch(self::BRANCH), $this->branch(self::BRANCH_2)],
        ]);
        $this->clients = [$this->lumoraClient(['_branches' => [self::BRANCH, self::BRANCH_2]])];
        $this->sync();
        $this->assertSame(2, LumoraSyncedClient::count());
        Queue::fake();

        $this->branchIds = [self::BRANCH];
        $this->as($this->owner)->post('/settings/plugins/lumora', ['client_id' => 'client-1', 'client_secret' => self::SECRET])->assertSessionHasNoErrors();

        $this->assertSame([self::BRANCH], LumoraSyncedClient::pluck('branch_id')->all());
        $this->assertSame(0, LumoraSyncState::where('branch_id', self::BRANCH_2)->count());
    }

    /** حدث تعطلت معالجته (العامل توقف، أو تأخر عن موعد إعادته) يُرسل ثانية. */
    public function test_stuck_events_are_sent_again(): void
    {
        $this->sync();
        Queue::fake();
        $stuck = LumoraWebhookEvent::create(['connection_id' => $this->connection->id, 'organization_id' => $this->organization->id, 'event_id' => 'e-1', 'event' => 'booking.created', 'status' => 'processing']);
        $late = LumoraWebhookEvent::create(['connection_id' => $this->connection->id, 'organization_id' => $this->organization->id, 'event_id' => 'e-2', 'event' => 'booking.created', 'status' => 'pending', 'next_attempt_at' => now()->subMinutes(20)]);
        $waiting = LumoraWebhookEvent::create(['connection_id' => $this->connection->id, 'organization_id' => $this->organization->id, 'event_id' => 'e-3', 'event' => 'booking.created', 'status' => 'pending', 'next_attempt_at' => now()->addHour()]);
        $fresh = LumoraWebhookEvent::create(['connection_id' => $this->connection->id, 'organization_id' => $this->organization->id, 'event_id' => 'e-4', 'event' => 'booking.created', 'status' => 'pending']);
        LumoraWebhookEvent::whereIn('id', [$stuck->id, $late->id])->update(['updated_at' => now()->subMinutes(20), 'created_at' => now()->subMinutes(20)]);

        $this->sync();

        Queue::assertPushed(ProcessLumoraEvent::class, 2);
        Queue::assertPushed(ProcessLumoraEvent::class, fn ($job) => $job->eventId === $stuck->id);
        Queue::assertPushed(ProcessLumoraEvent::class, fn ($job) => $job->eventId === $late->id);
        $this->assertSame('pending', $stuck->fresh()->status);
    }

    public function test_old_event_contents_and_rows_are_cleaned(): void
    {
        $old = LumoraWebhookEvent::create(['connection_id' => $this->connection->id, 'organization_id' => $this->organization->id, 'event_id' => 'e-1', 'event' => 'booking.created', 'status' => 'done', 'payload' => ['a' => 1]]);
        $older = LumoraWebhookEvent::create(['connection_id' => $this->connection->id, 'organization_id' => $this->organization->id, 'event_id' => 'e-2', 'event' => 'booking.created', 'status' => 'done', 'payload' => ['a' => 1]]);
        LumoraWebhookEvent::whereKey($old->id)->update(['created_at' => now()->subDays(8)]);
        LumoraWebhookEvent::whereKey($older->id)->update(['created_at' => now()->subDays(31)]);

        $this->sync();

        $this->assertNull($old->fresh()->payload);
        $this->assertNull($older->fresh());
    }
}

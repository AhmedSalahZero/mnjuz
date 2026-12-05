<?php

namespace Tests\Feature\Lumora;

use App\Models\LumoraConnection;
use App\Models\LumoraSyncState;
use App\Models\LumoraWebhookEvent;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/** إعداد الأحداث من صفحة الربط: الرابط والسر وحال المزامنة. */
class LumoraWebhookSettingsTest extends LumoraTestCase
{
    private const HOOK = 'whsec_test_1234567890abcdef';

    private LumoraConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->connect();
    }

    public function test_the_page_shows_the_webhook_link_and_no_secret(): void
    {
        $this->as($this->owner)->get('/settings/plugins/lumora')->assertInertia(fn (Assert $page) => $page
            ->where('connection.webhook_url', url('/webhook/lumora/' . $this->connection->uuid))
            ->where('connection.has_webhook_secret', false)
            ->has('webhookEvents')
        );
    }

    public function test_the_secret_is_saved_encrypted_and_never_comes_back(): void
    {
        $this->as($this->owner)->put('/settings/plugins/lumora/webhook', ['webhook_secret' => self::HOOK])->assertSessionHasNoErrors();

        $this->assertSame(self::HOOK, $this->connection->fresh()->webhook_secret);
        $this->assertStringNotContainsString(self::HOOK, (string) DB::table('lumora_connections')->value('webhook_secret'));

        $page = $this->as($this->owner)->get('/settings/plugins/lumora')->assertOk();
        $this->assertStringNotContainsString(self::HOOK, $page->getContent());
        $page->assertInertia(fn (Assert $p) => $p->where('connection.has_webhook_secret', true));
    }

    public function test_a_refused_secret_is_not_kept_in_the_session(): void
    {
        $this->as($this->owner)->from('/settings/plugins/lumora')->put('/settings/plugins/lumora/webhook', ['webhook_secret' => str_repeat('a', 300)])
            ->assertSessionHasErrors('webhook_secret');

        $this->assertArrayNotHasKey('webhook_secret', (array) session()->getOldInput());
    }

    public function test_agents_cannot_set_the_secret(): void
    {
        $this->as($this->member('agent'))->put('/settings/plugins/lumora/webhook', ['webhook_secret' => self::HOOK])->assertForbidden();
        $this->assertNull($this->connection->fresh()->webhook_secret);
    }

    public function test_the_page_shows_the_last_event_the_sync_and_failed_events(): void
    {
        $this->connection->update(['webhook_received_at' => now()->subMinutes(3)]);
        LumoraSyncState::create(['connection_id' => $this->connection->id, 'branch_id' => self::BRANCH, 'kind' => 'clients', 'completed_at' => now()->subMinutes(10)]);
        LumoraSyncState::create(['connection_id' => $this->connection->id, 'branch_id' => self::BRANCH, 'kind' => 'bookings', 'completed_at' => now()->subMinutes(20), 'last_error' => 'down']);
        LumoraWebhookEvent::create(['connection_id' => $this->connection->id, 'organization_id' => $this->organization->id, 'event_id' => 'e-1', 'event' => 'booking.created', 'status' => 'failed']);

        $this->as($this->owner)->get('/settings/plugins/lumora')->assertInertia(fn (Assert $page) => $page
            ->where('connection.webhook_received_at', now()->subMinutes(3)->toIso8601String())
            ->where('connection.synced_at', now()->subMinutes(20)->toIso8601String())
            ->where('connection.sync_error', true)
            ->where('connection.sync_running', false)
            ->where('connection.failed_events', 1)
        );
    }

    public function test_the_first_sync_shows_as_running(): void
    {
        $this->as($this->owner)->get('/settings/plugins/lumora')->assertInertia(fn (Assert $page) => $page
            ->where('connection.synced_at', null)
            ->where('connection.sync_running', true)
        );
    }

    public function test_missing_write_permissions_are_listed(): void
    {
        $this->connection->update(['scopes' => [...$this->connection->scopes, 'bookings:cancel', 'cancellation_reasons:read']]);

        $this->as($this->owner)->get('/settings/plugins/lumora')->assertInertia(fn (Assert $page) => $page
            ->where('connection.missing_write_scopes', ['bookings:update', 'clients:create'])
        );
    }
}

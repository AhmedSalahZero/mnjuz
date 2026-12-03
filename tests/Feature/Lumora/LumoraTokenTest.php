<?php

namespace Tests\Feature\Lumora;

use App\Models\LumoraConnection;
use Illuminate\Support\Facades\Cache;

/** رمز الوصول: عمره 15 دقيقة، وحدّ لامورا 10 طلبات رمز في الدقيقة. */
class LumoraTokenTest extends LumoraTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->saraWrote();
        $this->connect();
    }

    private function scopesAsked(): array
    {
        return array_map(fn ($r) => $r->data()['scope'] ?? null, $this->calls('POST', '/oauth/token'));
    }

    public function test_one_token_serves_many_requests_until_it_ends(): void
    {
        $this->file(null, ['refresh' => 1]);
        $this->file(null, ['refresh' => 1]);
        $this->assertCount(1, $this->calls('POST', '/oauth/token'));

        $this->travel(15)->minutes();
        $this->file(null, ['refresh' => 1]);
        $this->assertCount(2, $this->calls('POST', '/oauth/token'));
    }

    public function test_the_token_is_not_stored_as_plain_text(): void
    {
        $this->file();
        $stored = Cache::get('lumora_token_' . LumoraConnection::first()->id . '_1_standard');
        $this->assertIsString($stored);
        $this->assertStringNotContainsString('token-1', $stored);
    }

    public function test_the_everyday_token_has_no_health_or_dangerous_permission(): void
    {
        $this->file();
        foreach (['client_health:read', 'payments:confirm', 'clients:delete'] as $scope) {
            $this->assertStringNotContainsString($scope, $this->scopesAsked()[0]);
        }
        $this->assertStringContainsString('clients:read', $this->scopesAsked()[0]);
    }

    public function test_an_expired_token_is_renewed_once(): void
    {
        $refused = false;
        $this->when('GET', '/clients', function () use (&$refused) {
            if (!$refused) {
                $refused = true;

                return $this->error(401, 'invalid_token');
            }

            return null;
        });
        $this->file()->assertJsonPath('state', 'ok');
        $this->assertCount(2, $this->calls('POST', '/oauth/token'));
    }

    public function test_a_token_refused_twice_asks_for_a_new_connection(): void
    {
        $this->when('GET', '/clients', fn () => $this->error(401, 'invalid_token'));
        $this->file()->assertJsonPath('state', 'reconnect');
        $this->assertSame('reconnect_required', LumoraConnection::first()->status);

        $count = count($this->lumora);
        $this->file()->assertJsonPath('state', 'reconnect');
        $this->assertCount($count, $this->lumora);
    }

    public function test_a_changed_secret_asks_for_a_new_connection_and_returns_after_it(): void
    {
        LumoraConnection::first()->update(['client_secret' => 'old-secret']);
        $this->file()->assertJsonPath('state', 'reconnect');

        $this->as($this->owner)->post('/settings/plugins/lumora', ['client_id' => 'client-1', 'client_secret' => self::SECRET])->assertSessionHasNoErrors();
        $this->file()->assertJsonPath('state', 'ok');
    }

    /** ردّ قديم بالسرّ القديم لا يكسر الربط الجديد. */
    public function test_a_late_refusal_of_the_old_secret_leaves_the_new_connection_alone(): void
    {
        $this->when('POST', '/oauth/token', function () {
            LumoraConnection::query()->update(['version' => 2]);

            return \Illuminate\Support\Facades\Http::response(['error' => 'invalid_client'], 401);
        });
        $this->file()->assertJsonPath('state', 'reconnect');
        $this->assertSame('active', LumoraConnection::first()->status);
    }

    public function test_a_removed_optional_permission_only_hides_its_part(): void
    {
        $this->grantedScopes = array_values(array_diff(self::ALL_SCOPES, ['client_tags:read', 'bookings:create']));
        $this->file()->assertJsonPath('state', 'ok')->assertJsonPath('customer.tags', [])->assertJsonPath('can_book', false);
        $this->assertNotContains('bookings:create', LumoraConnection::first()->scopes);
        $this->assertSame('active', LumoraConnection::first()->status);
    }

    public function test_a_removed_basic_permission_asks_for_a_new_connection(): void
    {
        $this->grantedScopes = ['branches:read', 'clients:read'];
        $this->file()->assertJsonPath('state', 'reconnect');
    }

    public function test_a_new_connection_does_not_use_the_old_token_or_the_old_file(): void
    {
        $this->file();
        $this->clients[0]['name'] = 'اسم جديد';
        $this->as($this->owner)->post('/settings/plugins/lumora', ['client_id' => 'client-1', 'client_secret' => '']);
        $this->file()->assertJsonPath('customer.name', 'اسم جديد');
    }
}

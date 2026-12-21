<?php

namespace Tests\Feature\Lumora;

use App\Models\Addon;
use App\Models\LumoraConnection;
use App\Models\Subscription;
use App\Services\Lumora\LumoraScopes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;

/** ربط حساب لامورا من إعدادات المنشأة. */
class LumoraConnectTest extends LumoraTestCase
{
    private function save(array $data = [])
    {
        return $this->as($this->owner)->post('/settings/plugins/lumora', $data + ['client_id' => 'client-1', 'client_secret' => self::SECRET]);
    }

    private function connection(): ?LumoraConnection
    {
        return LumoraConnection::where('organization_id', $this->organization->id)->first();
    }

    public function test_connecting_checks_lumora_first_and_stores_the_secret_encrypted(): void
    {
        $this->save()->assertSessionHasNoErrors();

        $connection = $this->connection();
        $this->assertSame('active', $connection->status);
        $this->assertSame('app-1', $connection->app_id);
        $this->assertSame([self::BRANCH], array_column($connection->branches, 'id'));
        $this->assertSame(self::SECRET, $connection->client_secret);
        $this->assertStringNotContainsString(self::SECRET, (string) DB::table('lumora_connections')->value('client_secret'));
    }

    /** الصلاحيات الواسعة لا تُحفظ ولا تُطلب بعد الربط. */
    public function test_only_the_needed_permissions_are_kept(): void
    {
        $this->save();

        $this->assertNotContains('payments:confirm', $this->connection()->scopes);
        $this->assertNotContains('clients:delete', $this->connection()->scopes);
        $this->assertContains('bookings:create', $this->connection()->scopes);
    }

    public function test_wrong_credentials_are_not_saved(): void
    {
        $this->save(['client_secret' => 'wrong'])->assertSessionHasErrors('client_secret');
        $this->assertNull($this->connection());
    }

    public function test_a_lumora_failure_is_not_saved_and_is_not_called_wrong_credentials(): void
    {
        $this->when('POST', '/oauth/token', fn () => $this->error(500, 'internal_error'));
        $this->save()->assertSessionHasErrors('client_id');
        $this->assertNull($this->connection());

        $this->when('POST', '/oauth/token', fn () => $this->timeout());
        $this->save()->assertSessionHasErrors('client_id');
        $this->assertNull($this->connection());
    }

    public function test_a_missing_basic_permission_is_refused_by_name(): void
    {
        $this->grantedScopes = ['branches:read', 'clients:read'];
        $response = $this->save();
        $response->assertSessionHasErrors('client_id');
        $this->assertStringContainsString('Bookings: View', session('errors')->first('client_id'));
        $this->assertNull($this->connection());
    }

    /** الرسالة بأسماء شاشة لامورا عند التاجر، وتقول له ماذا يفعل بعدها. */
    public function test_the_refusal_names_the_boxes_as_lumora_shows_them_in_arabic(): void
    {
        $this->owner->forceFill(['language' => 'ar'])->save();
        $this->grantedScopes = array_values(array_diff($this->grantedScopes, ['clients:create', 'bookings:update']));

        $this->save()->assertSessionHasErrors('client_id');

        $this->assertSame(
            'تطبيق لامورا تنقصه هذه الصلاحيات: الحجوزات: تعديل، العملاء: إنشاء. أضفها من لامورا ثم اضغط «ربط» مرة أخرى.',
            session('errors')->first('client_id')
        );
        $this->assertNull($this->connection());
    }

    /** كل صلاحية مطلوبة وحدها تمنع الربط، وتُذكر باسمها. */
    public function test_each_required_permission_alone_is_refused_by_name(): void
    {
        // 13 محاولة ربط متتالية تتخطى حد 10 في الدقيقة.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        foreach (LumoraScopes::REQUIRED as $scope) {
            $this->grantedScopes = array_values(array_diff(self::FULL_APP_SCOPES, [$scope]));

            $this->save()->assertSessionHasErrors('client_id');

            $this->assertStringContainsString(LumoraScopes::label($scope), session('errors')->first('client_id'), $scope);
            $this->assertNull($this->connection(), $scope);
        }
    }

    public function test_the_settings_page_lists_every_required_permission_as_required(): void
    {
        $this->as($this->owner)->get('/settings/plugins/lumora')->assertInertia(fn (Assert $page) => $page
            ->where('scopes.needed', LumoraScopes::REQUIRED)
            ->where('scopes.optional', [...LumoraScopes::OPTIONAL, LumoraScopes::HEALTH]));
    }

    public function test_missing_optional_permissions_still_connect(): void
    {
        $this->grantedScopes = array_values(array_diff($this->grantedScopes, ['client_tags:read', 'client_groups:read', 'client_segments:read', 'client_health:read']));
        $this->save()->assertSessionHasNoErrors();

        $this->as($this->owner)->get('/settings/plugins/lumora')->assertInertia(fn (Assert $page) => $page
            ->where('connection.can_book', true)
            ->where('connection.missing_write_scopes', [])
            ->where('connection.missing_optional_scopes', ['client_tags:read', 'client_groups:read', 'client_segments:read', 'client_health:read']));
    }

    /** صلاحية أُضيفت في لامورا بعد الربط: الحفظ بالمفاتيح نفسها يقرؤها. */
    public function test_saving_again_with_the_same_keys_reads_a_permission_added_in_lumora(): void
    {
        $this->save()->assertSessionHasNoErrors();
        $this->connection()->update(['scopes' => array_values(array_diff($this->connection()->scopes, ['clients:create']))]);

        $this->save(['client_secret' => ''])->assertSessionHasNoErrors();

        $this->assertContains('clients:create', $this->connection()->scopes);
    }

    public function test_the_secret_never_reaches_the_page_the_session_or_the_log(): void
    {
        $logged = '';
        Log::listen(function ($message) use (&$logged) {
            $logged .= json_encode([$message->message, $message->context]);
        });

        $this->save();
        $page = $this->as($this->owner)->get('/settings/plugins/lumora')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('User/Settings/Lumora')->where('connection.has_secret', true)->has('modules'));
        $this->assertStringNotContainsString(self::SECRET, $page->getContent());

        $this->save(['client_id' => '']);
        $this->assertStringNotContainsString(self::SECRET, json_encode(session()->all()));
        $this->assertStringNotContainsString(self::SECRET, json_encode(LumoraConnection::first()));
        $this->assertStringNotContainsString(self::SECRET, $logged);
        $this->assertStringNotContainsString('token-', $logged);
    }

    public function test_an_empty_secret_keeps_the_saved_one_for_the_same_client_only(): void
    {
        $this->save();
        $version = $this->connection()->version;

        $this->save(['client_secret' => ''])->assertSessionHasNoErrors();
        $this->assertSame(self::SECRET, $this->connection()->client_secret);
        $this->assertGreaterThan($version, $this->connection()->version);

        $this->save(['client_id' => 'client-2', 'client_secret' => ''])->assertSessionHasErrors('client_secret');
        $this->assertSame('client-1', $this->connection()->client_id);
    }

    public function test_at_most_three_branches_and_only_granted_ones(): void
    {
        $this->branchIds = [self::BRANCH, self::BRANCH_2, self::BRANCH_3, self::BRANCH_4];
        $this->save();
        $this->assertCount(3, $this->connection()->branches);

        $put = fn (array $ids) => $this->as($this->owner)->put('/settings/plugins/lumora/branches', ['branches' => $ids]);
        $put($this->branchIds)->assertSessionHasErrors('branches');
        $put(['018f3a10-0000-7000-8000-00000000ffff'])->assertSessionHasErrors('branches');
        $put([])->assertSessionHasErrors('branches');
        $put([self::BRANCH_4])->assertSessionHasNoErrors();
        $this->assertSame([self::BRANCH_4], array_column($this->connection()->branches, 'id'));

        // إعادة الربط تُبقي اختيار التاجر.
        $this->save();
        $this->assertSame([self::BRANCH_4], array_column($this->connection()->branches, 'id'));
    }

    public function test_the_branch_list_follows_the_cursor(): void
    {
        $this->branchIds = [self::BRANCH, self::BRANCH_2];
        $this->when('GET', '/branches', fn ($r) => str_contains($r->url(), 'cursor=next')
            ? $this->page([$this->branch(self::BRANCH_2)])
            : $this->page([$this->branch(self::BRANCH)], 'next'));
        $this->save();
        $this->assertCount(2, $this->connection()->available_branches);
    }

    public function test_disconnecting_removes_the_connection(): void
    {
        $this->connect();
        $this->as($this->owner)->delete('/settings/plugins/lumora')->assertRedirect();
        $this->assertNull($this->connection());
    }

    public function test_agents_cannot_reach_the_settings(): void
    {
        $agent = $this->member('agent');
        $this->connect();
        $this->as($agent)->get('/settings/plugins/lumora')->assertForbidden();
        $this->as($agent)->post('/settings/plugins/lumora', ['client_id' => 'x', 'client_secret' => 'y'])->assertForbidden();
        $this->as($agent)->delete('/settings/plugins/lumora')->assertForbidden();
        $this->assertNotNull($this->connection());
    }

    public function test_managers_can(): void
    {
        $this->as($this->member('manager'))->get('/settings/plugins/lumora')->assertOk();
    }

    public function test_the_plugin_needs_the_addon_and_the_plan(): void
    {
        $this->planAddons([]);
        $this->as($this->owner)->get('/settings/plugins/lumora')->assertNotFound();
        $this->save()->assertNotFound();

        $this->planAddons(['Lumora' => true]);
        Addon::where('name', 'Lumora')->first()->update(['is_active' => 0]);
        $this->as($this->owner)->get('/settings/plugins/lumora')->assertNotFound();
    }

    public function test_one_organization_never_changes_another(): void
    {
        $other = $this->makeOrganization($this->owner);
        $theirs = $this->connect(['organization_id' => $other->id, 'client_id' => 'theirs']);

        $this->save();
        $this->as($this->owner)->delete('/settings/plugins/lumora');

        $this->assertSame('theirs', $theirs->fresh()->client_id);
    }

    public function test_the_plugins_page_shows_lumora_only_when_the_plan_has_it(): void
    {
        $names = fn () => collect($this->as($this->owner)->get('/settings/plugins')->original->getData()['page']['props']['plugins'])->pluck('name')->all();
        $this->assertContains('Lumora', $names());
        $this->planAddons([]);
        $this->assertNotContains('Lumora', $names());
    }

    /** ينزل مقفولاً: لا تراه منشأة ولو كانت في فترة تجربة. */
    public function test_the_addon_lands_switched_off_and_the_admin_can_switch_it_on(): void
    {
        Addon::where('name', 'Lumora')->delete();
        (require database_path('migrations/2026_12_01_120300_add_lumora_addon.php'))->up();
        $addon = Addon::where('name', 'Lumora')->firstOrFail();
        $this->assertSame([0, 1, 1, 'plugins'], [(int) $addon->is_active, (int) $addon->status, (int) $addon->is_plan_restricted, $addon->category]);

        \App\Support\RequestLookupCache::forget('addon:');
        Subscription::where('organization_id', $this->organization->id)->update(['status' => 'trial', 'valid_until' => now()->addDays(5)]);
        \App\Support\RequestLookupCache::forget('subscription:');
        $this->as($this->owner)->get('/settings/plugins/lumora')->assertNotFound();

        $admin = \App\Models\User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'admin')->post('/admin/addons/setup/lumora', ['uuid' => $addon->uuid, 'is_active' => true, 'settings' => []]);
        $this->assertSame(1, (int) $addon->fresh()->is_active);
    }
}

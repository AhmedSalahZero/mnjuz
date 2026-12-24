<?php

namespace Tests\Feature\Salla;

use App\Models\SallaAutomationRun;
use App\Models\SallaConnection;
use App\Models\SallaLinkCode;
use App\Models\SallaWebhookEvent;
use App\Services\Salla\SallaConnector;
use Inertia\Testing\AssertableInertia as Assert;

/** نورة تربط متجرها: كود من منجز يُكتب في إعدادات التطبيق داخل سلة. */
class SallaConnectTest extends SallaTestCase
{
    private function code(): string
    {
        $this->as($this->owner)->post('/settings/plugins/salla/code')->assertRedirect();

        return $this->page()['link']['code'];
    }

    private function page($user = null, $organization = null): array
    {
        $props = [];
        $this->as($user ?? $this->owner, $organization)->get('/settings/plugins/salla')->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->component('User/Settings/Salla')->toArray()['props'];
            });

        return $props;
    }

    private function sendCode(string $code, array $merge = []): void
    {
        $this->deliver('app.settings.updated', ['id' => 1, 'settings' => ['link_code' => $code]], $merge)->assertOk();
    }

    public function test_the_store_is_linked_when_the_tokens_come_first(): void
    {
        $code = $this->code();
        $this->authorizeStore()->assertOk();
        $this->assertNull(SallaConnection::sole()->organization_id);
        $this->assertNull($this->page()['connection']);

        $this->travel(1)->minutes();
        // نسخ ولصق: مسافات وحروف صغيرة.
        $this->sendCode('  ' . strtolower($code) . ' ');

        $connection = SallaConnection::sole();
        $this->assertSame($this->organization->id, (int) $connection->organization_id);
        $this->assertSame('access-0', $connection->access_token);
        $page = $this->page();
        $this->assertSame(['active', 'متجر نورة'], [$page['connection']['status'], $page['connection']['store_name']]);
        $this->assertStringNotContainsString('access-0', json_encode($page));
        $this->assertStringNotContainsString('access-0', (string) \DB::table('salla_connections')->value('access_token'));
    }

    public function test_the_store_is_linked_when_the_code_comes_first(): void
    {
        $this->sendCode($this->code());
        $this->assertSame('waiting', $this->page()['connection']['status']);

        $this->authorizeStore()->assertOk();

        $this->assertSame(['active', 'متجر نورة'], [$this->page()['connection']['status'], SallaConnection::sole()->store_name]);
    }

    public function test_a_wrong_an_expired_and_a_used_code_link_nothing(): void
    {
        $code = $this->code();
        $this->authorizeStore();
        $this->sendCode('MNJZ-AAAA-BBBB-CCCC');
        $this->assertNull(SallaConnection::sole()->organization_id);
        $this->assertTrue($this->page()['link']['waiting']);

        $this->travel(61)->minutes();
        $this->sendCode($code);
        $this->assertNull(SallaConnection::sole()->organization_id);

        // كود صالح يربط، ثم متجر آخر يكتبه: مستخدم.
        $code = $this->code();
        $this->sendCode($code);
        $this->assertSame($this->organization->id, (int) SallaConnection::sole()->organization_id);
        $this->sendCode($code, ['merchant' => 555]);
        $this->assertNull(SallaConnection::where('merchant_id', 555)->value('organization_id'));

        // حفظ إعدادات سلة مرة أخرى بالكود نفسه: لا يتغير شيء.
        $this->travel(1)->minutes();
        $this->sendCode($code);
        $this->assertSame($this->organization->id, (int) SallaConnection::where('merchant_id', self::MERCHANT)->value('organization_id'));
    }

    public function test_a_store_of_another_organization_is_refused_until_it_is_disconnected(): void
    {
        $other = $this->otherOrganization();
        $this->connect(['organization_id' => $other->id]);

        $code = $this->code();
        $this->sendCode($code);
        $this->assertSame($other->id, (int) SallaConnection::sole()->organization_id);
        $this->assertSame('store_linked_elsewhere', $this->page()['link']['error']);

        SallaConnection::sole()->update(['organization_id' => null]);
        $this->assertNull($this->page()['link']['error']);
        $this->travel(1)->minutes();
        $this->sendCode($code);
        $this->assertSame($this->organization->id, (int) SallaConnection::sole()->organization_id);
    }

    public function test_a_second_store_does_not_replace_the_first(): void
    {
        $code = $this->code();
        $this->connect();
        $this->sendCode($code, ['merchant' => 555]);

        $this->assertNull(SallaConnection::where('merchant_id', 555)->value('organization_id'));
        $this->assertSame($this->organization->id, (int) SallaConnection::where('merchant_id', self::MERCHANT)->value('organization_id'));
    }

    public function test_uninstalling_clears_the_tokens_and_cancels_what_waits(): void
    {
        $this->connect();
        $this->rule('new_order', ['delay_minutes' => 60]);
        $this->deliverOrder('under_review');
        $this->assertSame('pending', SallaAutomationRun::sole()->status);

        $this->deliver('app.uninstalled', ['id' => 1])->assertOk();

        $connection = SallaConnection::sole();
        $this->assertSame([null, null, 'uninstalled'], [$connection->access_token, $connection->refresh_token, $connection->status]);
        $this->assertSame(['cancelled', 'not_connected'], [SallaAutomationRun::sole()->status, SallaAutomationRun::sole()->reason]);
    }

    /** إلغاء تثبيت وصل متأخراً بعد تثبيت جديد لا يمسح الربط الجديد. */
    public function test_a_late_uninstall_does_not_clear_a_newer_install(): void
    {
        $this->connect();
        $uninstalledAt = now()->setTimezone('Asia/Riyadh')->format('Y-m-d H:i:s');
        $this->travel(5)->minutes();
        $this->authorizeStore(['access_token' => 'access-new', 'refresh_token' => 'refresh-new']);
        $this->deliver('app.uninstalled', ['id' => 1], ['created_at' => $uninstalledAt]);

        $this->assertSame(['access-new', 'active'], [SallaConnection::sole()->access_token, SallaConnection::sole()->status]);
    }

    public function test_reinstalling_brings_the_same_link_back(): void
    {
        $this->connect();
        $this->deliver('app.uninstalled', ['id' => 1]);
        $this->travel(5)->minutes();
        $this->authorizeStore();

        $this->assertSame([$this->organization->id, 'active'], [(int) SallaConnection::sole()->organization_id, SallaConnection::sole()->status]);
    }

    public function test_disconnecting_keeps_the_tokens_and_stops_the_rules(): void
    {
        $this->connect();
        $rule = $this->rule('new_order', ['delay_minutes' => 60]);
        $this->deliverOrder('under_review');

        $this->as($this->owner)->delete('/settings/plugins/salla')->assertRedirect();

        $connection = SallaConnection::sole();
        $this->assertNull($connection->organization_id);
        $this->assertSame('access-0', $connection->access_token);
        $this->assertFalse($rule->fresh()->is_active);
        $this->assertSame('cancelled', SallaAutomationRun::sole()->status);
        $this->assertNull($this->page()['connection']);
    }

    /** بعد الفصل: كود الربط استُخدم، ولم «تنتهِ صلاحيته». */
    public function test_a_used_code_is_not_called_expired(): void
    {
        $this->authorizeStore();
        $code = $this->code();
        $this->sendCode($code);
        $this->as($this->owner)->delete('/settings/plugins/salla');
        $this->assertNull($this->page()['link']);

        $this->code();
        $this->travel(61)->minutes();
        $this->assertSame([false, null], [$this->page()['link']['waiting'], $this->page()['link']['code']]);
    }

    public function test_only_the_owner_and_the_manager_reach_the_page(): void
    {
        $this->connect();
        foreach (['agent'] as $role) {
            $agent = $this->member($role);
            $status = $this->as($agent)->get('/settings/plugins/salla')->getStatusCode();
            $this->assertContains($status, [302, 403, 404], $role);
            $this->assertContains($this->as($agent)->post('/settings/plugins/salla/code')->getStatusCode(), [302, 403, 404]);
            $this->as($agent)->delete('/settings/plugins/salla');
        }
        $this->assertNotNull(SallaConnection::sole()->organization_id);
        $this->assertSame(0, SallaLinkCode::count());

        $this->page($this->member('manager'));
        $this->planAddons([]);
        $this->as($this->owner)->get('/settings/plugins/salla')->assertNotFound();
    }

    public function test_app_events_count_even_when_the_addon_is_closed(): void
    {
        $this->connect();
        $this->planAddons([]);
        $this->deliver('app.uninstalled', ['id' => 1])->assertOk();

        $this->assertSame('uninstalled', SallaConnection::sole()->status);
    }

    /** الـ tokens لا تبقى في جدول الأحداث بعد حفظها. */
    public function test_the_authorize_event_is_not_kept_with_its_tokens(): void
    {
        $this->authorizeStore()->assertOk();

        $this->assertSame(['done', null], [SallaWebhookEvent::sole()->status, SallaWebhookEvent::sole()->payload]);
    }
}

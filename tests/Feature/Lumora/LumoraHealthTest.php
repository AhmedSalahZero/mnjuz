<?php

namespace Tests\Feature\Lumora;

use App\Models\LumoraConnection;
use App\Models\LumoraHealthView;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/** الملف الصحي: للمالك والمدير وحدهما، وكل فتح مسجَّل. */
class LumoraHealthTest extends LumoraTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->saraWrote();
        $this->connect();
    }

    private function health(User $user, array $session = [])
    {
        return $this->as($user)->withSession($session + ['current_organization' => $this->organization->id])
            ->getJson("/chats/{$this->contact->uuid}/lumora/health?branch=" . self::BRANCH);
    }

    /** @dataProvider privileged */
    public function test_the_owner_and_the_manager_see_it(string $role): void
    {
        $user = $role === 'owner' ? $this->owner : $this->member($role);
        $this->health($user)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('state', 'ok')
            ->assertJsonPath('health.allergies', ['Nuts'])
            ->assertJsonPath('health.pregnancy_month', 4);

        $view = LumoraHealthView::sole();
        $this->assertSame([$this->organization->id, $this->contact->id, $user->id], [(int) $view->organization_id, (int) $view->contact_id, (int) $view->user_id]);
        $this->assertStringNotContainsString('Nuts', json_encode($view->toArray()));
    }

    public static function privileged(): array
    {
        return [['owner'], ['manager']];
    }

    public function test_an_agent_is_refused_before_anything_reaches_lumora(): void
    {
        $this->health($this->member('agent'))->assertForbidden();
        $this->assertSame([], $this->lumora);
        $this->assertSame(0, LumoraHealthView::count());
    }

    /** مستخدم بلا دور في المنشأة يُعامَل في المحادثات مالكاً، وهنا لا. */
    public function test_a_user_without_a_role_is_refused(): void
    {
        $this->health(User::factory()->create(['role' => 'user']))->assertStatus(403);
        $this->assertSame([], $this->lumora);
    }

    public function test_our_admin_inside_the_merchant_account_is_refused(): void
    {
        $this->health($this->owner, ['admin_org_impersonation' => true])->assertForbidden();
        $this->assertSame([], $this->lumora);
    }

    public function test_no_record_no_health_file(): void
    {
        LumoraHealthView::creating(fn () => throw new \RuntimeException('disk full'));
        try {
            $this->health($this->owner)->assertStatus(500);
        } finally {
            LumoraHealthView::flushEventListeners();
            LumoraHealthView::clearBootedModels();
        }
        $this->assertSame([], $this->calls('GET', '/clients/' . self::CUSTOMER));
    }

    public function test_without_the_lumora_permission_it_says_so(): void
    {
        LumoraConnection::first()->update(['scopes' => ['branches:read', 'clients:read', 'bookings:read']]);
        $this->health($this->owner)->assertJsonPath('state', 'missing_scope');
        $this->file()->assertJsonPath('can_view_health', false);
        $this->assertSame(0, LumoraHealthView::count());
    }

    public function test_the_file_says_who_can_see_the_tab(): void
    {
        $this->file()->assertJsonPath('can_view_health', true);
        $this->file($this->member('agent'))->assertJsonPath('can_view_health', false);
        $this->as($this->owner)->withSession(['admin_org_impersonation' => true, 'current_organization' => $this->organization->id])
            ->getJson("/chats/{$this->contact->uuid}/lumora")->assertJsonPath('can_view_health', false);
    }

    public function test_it_is_never_cached(): void
    {
        $this->health($this->owner);
        $this->clients[0]['health_profile']['allergies'] = ['Milk'];
        $this->health($this->owner)->assertJsonPath('health.allergies', ['Milk']);
        $this->assertSame(2, LumoraHealthView::count());
    }

    public function test_it_uses_its_own_narrow_token(): void
    {
        $this->health($this->owner);
        $scopes = array_map(fn ($r) => $r->data()['scope'], $this->calls('POST', '/oauth/token'));
        $this->assertContains('clients:read client_health:read', $scopes);
    }

    public function test_the_page_list_and_the_api_have_no_health_columns(): void
    {
        $this->assertSame(['id', 'organization_id', 'contact_id', 'user_id', 'created_at'], Schema::getColumnListing('lumora_health_views'));
    }
}

<?php

namespace Tests\Feature\Subscription;

use App\Models\Addon;
use App\Models\Chat;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * صفحة الاستهلاك في إعدادات المنشأة، وتبويبها في لوحة الأدمن.
 */
class UsageViewsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        Addon::factory()->create(['name' => 'Google Authenticator']);
        // لوحة الأدمن تعرض التواريخ بإعدادات المنصّة (DateTimeHelper).
        Setting::create(['key' => 'date_format', 'value' => 'd-M-y']);
        Setting::create(['key' => 'time_format', 'value' => 'H:i']);

        $this->owner = User::factory()->create(['role' => 'user']);
        $this->organization = Organization::factory()->create([
            'created_by' => $this->owner->id,
            'metadata' => json_encode(['timezone' => 'Asia/Riyadh']),
        ]);
        Team::factory()->create(['user_id' => $this->owner->id, 'organization_id' => $this->organization->id, 'role' => 'owner', 'created_by' => $this->owner->id]);

        $plan = SubscriptionPlan::create([
            'name' => 'Start',
            'price' => 0,
            'period' => 'monthly',
            'metadata' => json_encode(['message_limit' => 60000, 'campaign_limit' => 1000, 'contacts_limit' => -1, 'team_limit' => 4, 'canned_replies_limit' => -1]),
        ]);
        Subscription::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => '2026-11-15 07:30:00',
            'valid_until' => '2027-11-15 07:30:00',
        ]);

        $this->travelTo('2026-11-24 09:00:00');
        Cache::flush();
    }

    private function asMember(User $user)
    {
        return $this->actingAs($user, 'user')->withSession(['current_organization' => $this->organization->id]);
    }

    public function test_the_owner_sees_this_months_usage(): void
    {
        Chat::create([
            'organization_id' => $this->organization->id, 'contact_id' => 0, 'wam_id' => 'wamid.u1',
            'type' => 'inbound', 'status' => 'delivered', 'metadata' => '{}', 'created_at' => now(),
        ]);

        $this->asMember($this->owner)->get('/settings/usage')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('User/Settings/Usage')
                ->where('usage.plan.name', 'Start')
                ->where('usage.cycle.end', '2026-12-15T10:30:00+03:00')
                ->where('usage.limits.0.key', 'messages')
                ->where('usage.limits.0.used', 1)
                ->where('usage.limits.0.limit', 60000)
                ->where('usage.limits.0.remaining', 59999)
                ->where('usage.limits.2.key', 'contacts')
                ->where('usage.limits.2.limit', null)
                ->has('modules'));
    }

    /** الموظّف لا يدخل إعدادات المنشأة (RestrictOrganizationAgent). */
    public function test_an_agent_cannot_open_the_usage_page(): void
    {
        $agent = User::factory()->create(['role' => 'user']);
        Team::factory()->create(['user_id' => $agent->id, 'organization_id' => $this->organization->id, 'role' => 'agent', 'created_by' => $this->owner->id]);

        $response = $this->asMember($agent)->get('/settings/usage');

        $this->assertTrue($response->isRedirect() || $response->status() === 403);
    }

    public function test_the_admin_sees_the_usage_of_a_company(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin, 'admin')
            // جلسة أدمن دخل منشأة أخرى: لا تغيّر توقيت هذه ولا أرقامها.
            ->withSession(['current_organization' => 999999])
            ->get('/admin/organizations/' . $this->organization->uuid)
            ->assertOk();

        preg_match('/data-page="([^"]+)"/', $response->getContent(), $matches);
        $usage = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true)['props']['usage'];

        $this->assertSame('Start', $usage['plan']['name']);
        $this->assertSame('2026-12-15T10:30:00+03:00', $usage['cycle']['end']);
        $this->assertSame('messages', $usage['limits'][0]['key']);
    }
}

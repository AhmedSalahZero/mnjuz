<?php

namespace Tests\Feature;

use App\Models\Addon;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Team;
use App\Models\User;
use App\Support\OrganizationRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * إلغاء الاشتراك في العروض وإعادته من صفحة جهة الاتصال.
 *
 * الانسحاب كان يُكتب من المسار وحده، ولا يراه التاجر إلا في نافذة أعضاء
 * المجموعة: لا يعرف لماذا لا تصل الحملة لعميل، ولا يستطيع أن يسجّل طلباً
 * وصله بالهاتف أو أن يُعيد من طلب العودة.
 *
 * اليدوي علامة وحدها: المجموعات تبقى كما هي، فالتراجع لا يخسر شيئاً.
 */
class ContactMarketingToggleTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['role' => 'user']);
        $this->organization = $this->organizationFor($this->owner);

        Addon::factory()->create(['name' => 'Google Authenticator']);
        Setting::updateOrCreate(['key' => 'storage_system'], ['value' => 'local']);

        $this->actAs($this->owner, $this->organization);
    }

    public function test_opting_out_from_the_contact_page_flags_twins_and_keeps_groups(): void
    {
        $sara = $this->contact('سارة', '+966500000021');
        $twin = Contact::withoutEvents(fn () => Contact::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id,
            'first_name' => 'سارة', 'phone' => '966500000021', 'created_by' => $this->owner->id,
        ]));
        $group = $this->group('VIP');
        $group->contacts()->attach($sara->id);

        $this->from("/contacts/{$sara->uuid}")
            ->put("/contacts/{$sara->uuid}/marketing", ['opted_out' => true])
            ->assertRedirect("/contacts/{$sara->uuid}")
            ->assertSessionHas('status');

        $this->assertNotNull($sara->fresh()->marketing_opted_out_at);
        $this->assertNotNull($twin->fresh()->marketing_opted_out_at);
        $this->assertTrue(DB::table('contact_contact_group')->where('contact_id', $sara->id)->where('contact_group_id', $group->id)->exists(), 'a manual opt-out must not remove groups');
    }

    public function test_resubscribing_clears_the_flag_and_twins(): void
    {
        $sara = $this->contact('سارة', '+966500000021', ['marketing_opted_out_at' => now()->subDay()]);
        $twin = Contact::withoutEvents(fn () => Contact::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'first_name' => 'سارة',
            'phone' => '966500000021', 'created_by' => $this->owner->id, 'marketing_opted_out_at' => now()->subDays(2),
        ]));

        $this->put("/contacts/{$sara->uuid}/marketing", ['opted_out' => false])->assertRedirect();

        $this->assertNull($sara->fresh()->marketing_opted_out_at);
        $this->assertNull($twin->fresh()->marketing_opted_out_at);
    }

    /** الضغط مرّتين لا يُغيّر تاريخ الانسحاب الأوّل. */
    public function test_the_first_date_is_kept(): void
    {
        $first = now()->subDays(5)->startOfSecond();
        $sara = $this->contact('سارة', '+966500000021', ['marketing_opted_out_at' => $first]);

        $this->put("/contacts/{$sara->uuid}/marketing", ['opted_out' => true])->assertRedirect();

        $this->assertEquals($first, $sara->fresh()->marketing_opted_out_at);
    }

    /** IDOR: معرّف جهة اتصال من منشأة أخرى لا يُمسّ. */
    public function test_another_organizations_contact_is_404(): void
    {
        $otherOwner = User::factory()->create(['role' => 'user']);
        $other = $this->organizationFor($otherOwner);
        $theirs = Contact::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $other->id,
            'first_name' => 'غريبة', 'phone' => '+966500000022', 'created_by' => $otherOwner->id,
        ]);

        $this->put("/contacts/{$theirs->uuid}/marketing", ['opted_out' => true])->assertNotFound();

        $this->assertNull($theirs->fresh()->marketing_opted_out_at);
    }

    public function test_a_deleted_contact_is_404(): void
    {
        $sara = $this->contact('سارة', '+966500000021');
        $sara->delete();

        $this->put("/contacts/{$sara->uuid}/marketing", ['opted_out' => true])->assertNotFound();
    }

    public function test_opted_out_must_be_boolean(): void
    {
        $sara = $this->contact('سارة', '+966500000021');

        $this->putJson("/contacts/{$sara->uuid}/marketing", ['opted_out' => 'maybe'])->assertStatus(422)->assertJsonValidationErrors('opted_out');
        $this->putJson("/contacts/{$sara->uuid}/marketing", [])->assertStatus(422);

        $this->assertNull($sara->fresh()->marketing_opted_out_at);
    }

    public function test_a_guest_is_redirected_to_login(): void
    {
        $sara = $this->contact('سارة', '+966500000021');
        auth()->logout();

        $this->put("/contacts/{$sara->uuid}/marketing", ['opted_out' => true])->assertRedirect();

        $this->assertNull($sara->fresh()->marketing_opted_out_at);
    }

    /** نفس صلاحية تعديل جهة الاتصال: الموظّف يسجّل طلب العميل كما يعدّل بياناته. */
    public function test_agents_can_toggle(): void
    {
        $sara = $this->contact('سارة', '+966500000021');
        $agent = User::factory()->create(['role' => 'user']);
        Team::create([
            'user_id' => $agent->id,
            'organization_id' => $this->organization->id,
            'role' => OrganizationRole::AGENT,
            'status' => 'active',
            'created_by' => $this->owner->id,
        ]);
        $this->actAs($agent, $this->organization);

        $this->put("/contacts/{$sara->uuid}/marketing", ['opted_out' => true])->assertRedirect();

        $this->assertNotNull($sara->fresh()->marketing_opted_out_at);
    }

    /** الصفحة تعرض الحالة وتاريخها: الحقل يصل في جهة الاتصال المعروضة. */
    public function test_the_contact_page_prop_carries_the_date(): void
    {
        $sara = $this->contact('سارة', '+966500000021', ['marketing_opted_out_at' => '2026-11-20 21:30:00']);

        $props = $this->inertiaProps("/contacts/{$sara->uuid}");

        $this->assertSame('2026-11-20 21:30:00', $props['contact']['marketing_opted_out_at']);
    }

    // ───────────────────── مساعدات ─────────────────────

    private function organizationFor(User $owner): Organization
    {
        $organization = Organization::factory()->create(['created_by' => $owner->id]);
        Team::factory()->create([
            'user_id' => $owner->id,
            'organization_id' => $organization->id,
            'role' => 'owner',
            'created_by' => $owner->id,
        ]);

        $plan = SubscriptionPlan::create([
            'name' => 'Test Plan',
            'price' => 0,
            'period' => 'monthly',
            'metadata' => json_encode(['contacts_limit' => -1]),
        ]);
        Subscription::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $organization->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'valid_until' => now()->addYear(),
        ]);

        return $organization;
    }

    private function actAs(User $user, Organization $organization): void
    {
        $this->actingAs($user);
        session(['current_organization' => $organization->id]);
    }

    private function group(string $name): ContactGroup
    {
        return ContactGroup::create([
            'organization_id' => $this->organization->id,
            'name' => $name,
            'created_by' => $this->owner->id,
        ]);
    }

    private function contact(string $firstName, string $phone, array $attributes = []): Contact
    {
        return Contact::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'first_name' => $firstName,
            'phone' => $phone,
            'created_by' => $this->owner->id,
        ], $attributes));
    }

    /** @return array<string, mixed> */
    private function inertiaProps(string $url): array
    {
        $response = $this->get($url);
        $response->assertOk();

        preg_match('/data-page="([^"]+)"/', $response->getContent(), $matches);
        $this->assertNotEmpty($matches, 'no Inertia payload on ' . $url);

        return json_decode(html_entity_decode($matches[1], ENT_QUOTES), true)['props'];
    }
}

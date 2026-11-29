<?php

namespace Tests\Feature\Chat;

use App\Models\ChatTicket;
use App\Models\Organization;
use App\Models\Team;
use App\Models\User;
use Tests\Feature\Cycle\CycleTestCase;

/**
 * أسماء الفريق في صفحة المحادثات: منها يُكتب اسم الموظف على كل صفّ وفي رأس
 * المحادثة، بلا استعلام لكل صفّ وبلا GET /team (الذي يُرجع users.* كاملة).
 *
 * المحذوف من الفريق يبقى باسمه (active=false): محادثات قديمة ما زالت مسندة
 * إليه، والصفّ بلا اسم لا يقول للمدير شيئاً. ولا يُعرض في قائمة الإسناد.
 */
class ChatTeamPropTest extends CycleTestCase
{
    private function member(string $first, string $last, string $role = 'agent', array $team = [], ?Organization $organization = null): User
    {
        $user = User::factory()->create(['role' => 'user', 'first_name' => $first, 'last_name' => $last]);
        Team::factory()->create(array_merge([
            'user_id' => $user->id,
            'organization_id' => ($organization ?? $this->organization)->id,
            'role' => $role,
            'created_by' => $this->owner->id,
        ], $team));

        return $user;
    }

    /** @return array<string, mixed> */
    private function chatTeam(User $viewer): array
    {
        $this->actingAs($viewer);
        session(['current_organization' => $this->organization->id]);

        $props = $this->get('/chats')->assertOk()->viewData('page')['props'];
        $this->assertArrayHasKey('chatTeam', $props);

        return json_decode(json_encode($props['chatTeam']), true);
    }

    /** @return array<int, array<string, mixed>> */
    private function byId(array $chatTeam): array
    {
        return collect($chatTeam['members'])->keyBy('id')->all();
    }

    public function test_every_member_comes_with_his_name_and_nothing_else(): void
    {
        $this->owner->forceFill(['first_name' => 'أحمد', 'last_name' => 'سالم', 'tfa_secret' => 'JBSWY3DPEHPK3PXP'])->save();
        $agent = $this->member('سارة', 'علي');

        $team = $this->chatTeam($this->owner);
        $members = $this->byId($team);

        $this->assertSame(['id' => $agent->id, 'first_name' => 'سارة', 'last_name' => 'علي', 'full_name' => 'سارة علي', 'active' => true], $members[$agent->id]);
        $this->assertSame('أحمد سالم', $members[$this->owner->id]['full_name']);

        $json = json_encode($team);
        foreach (['JBSWY3DPEHPK3PXP', $this->owner->email, $agent->email, 'password'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_a_removed_or_suspended_member_keeps_his_name_but_is_not_active(): void
    {
        $removed = $this->member('منى', 'كمال');
        Team::where('user_id', $removed->id)->delete();
        $suspended = $this->member('هاني', 'فؤاد', 'agent', ['status' => 'suspended']);

        $members = $this->byId($this->chatTeam($this->owner));

        $this->assertFalse($members[$removed->id]['active']);
        $this->assertSame('منى كمال', $members[$removed->id]['full_name']);
        $this->assertFalse($members[$suspended->id]['active']);
    }

    public function test_a_member_removed_and_added_again_appears_once_as_active(): void
    {
        $back = $this->member('رامي', 'نبيل');
        Team::where('user_id', $back->id)->delete();
        Team::factory()->create(['user_id' => $back->id, 'organization_id' => $this->organization->id, 'role' => 'agent', 'created_by' => $this->owner->id]);

        $team = $this->chatTeam($this->owner);

        $this->assertCount(1, array_filter($team['members'], fn ($m) => $m['id'] === $back->id));
        $this->assertTrue($this->byId($team)[$back->id]['active']);
    }

    public function test_members_of_another_organization_are_not_listed(): void
    {
        $elsewhere = Organization::factory()->create(['created_by' => $this->owner->id, 'metadata' => '{}']);
        $stranger = $this->member('غريب', 'تماماً', 'owner', [], $elsewhere);

        $this->assertArrayNotHasKey($stranger->id, $this->byId($this->chatTeam($this->owner)));
    }

    public function test_owners_and_managers_may_assign_and_agents_may_not(): void
    {
        $manager = $this->member('مدير', 'الفرع', 'manager');
        $agent = $this->member('موظف', 'الدعم');

        $this->assertTrue($this->chatTeam($this->owner)['can_assign']);
        $this->assertTrue($this->chatTeam($manager)['can_assign']);
        $this->assertFalse($this->chatTeam($agent)['can_assign']);
    }

    /** الموظف الذي لا يرى إلا ما أُسند إليه يُزال من قائمته ما يُسند لغيره. */
    public function test_the_page_knows_whether_the_viewer_sees_every_conversation(): void
    {
        $agent = $this->member('موظف', 'الدعم');
        $tickets = fn (array $t) => $this->organization->forceFill(['metadata' => json_encode(['tickets' => array_merge(['active' => true], $t)])])->save();

        $tickets(['assignment_mode' => 'manual', 'allow_agents_to_view_all_chats' => false]);
        $this->assertFalse($this->chatTeam($agent)['sees_all']);
        $this->assertTrue($this->chatTeam($this->owner)['sees_all']);

        $tickets(['assignment_mode' => 'manual', 'allow_agents_to_view_all_chats' => true]);
        $this->assertTrue($this->chatTeam($agent)['sees_all']);

        // «مشترك للجميع» يُظهر الكل مهما كان الخيار.
        $tickets(['assignment_mode' => 'shared', 'allow_agents_to_view_all_chats' => false]);
        $this->assertTrue($this->chatTeam($agent)['sees_all']);

        $this->organization->forceFill(['metadata' => json_encode(['tickets' => ['active' => false]])])->save();
        $this->assertTrue($this->chatTeam($agent)['sees_all']);
    }

    public function test_opening_a_conversation_does_not_recompute_the_team(): void
    {
        $contact = $this->contact(['latest_chat_created_at' => now()]);
        $this->chat($contact, ['type' => 'inbound', 'status' => 'delivered']);
        ChatTicket::create(['contact_id' => $contact->id, 'status' => 'open', 'is_latest' => true]);
        $this->actingAs($this->owner);
        session(['current_organization' => $this->organization->id]);

        $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request());
        $response = $this->get('/chats/' . $contact->uuid, [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => 'User/Chat/Index',
            'X-Inertia-Partial-Data' => 'contact,chatThread,ticket',
        ])->assertOk();

        $this->assertArrayNotHasKey('chatTeam', $response->json('props'));
    }
}

<?php

namespace Tests\Feature\ConversationCycle;

use App\Models\ChatTicket;
use App\Models\Contact;
use App\Models\Team;
use App\Models\User;
use App\Services\Chat\ChatChannelRecipients;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Feature\Cycle\CycleTestCase;

/**
 * ما يراه الموظف في وضع الإسناد «يدوي» اليوم — وعليه يُكتب شرح الوضع في
 * صفحة الإعدادات.
 *
 * في «يدوي» لا يُسند النظام أحداً. وحين يُطفئ التاجر «السماح للموظفين برؤية
 * كل المحادثات» لا يرى الموظف (agent) إلا ما أُسند إليه: «غير مسندة» تبقى
 * فارغة عنده، ولا يملك قائمة الفريق ليُسند منها. فالمالك أو المدير هو من يوزّع.
 * وإن فُعّل الخيار رأى الموظف كل شيء ويردّ عليه.
 */
class ManualModeVisibilityTest extends CycleTestCase
{
    private User $agent;
    private Contact $unassigned;
    private Contact $mine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = User::factory()->create(['role' => 'user']);
        Team::factory()->create([
            'user_id' => $this->agent->id,
            'organization_id' => $this->organization->id,
            'role' => 'agent',
            'created_by' => $this->owner->id,
        ]);

        $this->unassigned = $this->conversation('غير مسند', null);
        $this->mine = $this->conversation('مسند للموظف', $this->agent->id);
    }

    private function conversation(string $name, ?int $assignedTo): Contact
    {
        $contact = $this->contact([
            'first_name' => $name,
            'phone' => '+9665' . random_int(10000000, 99999999),
            'latest_chat_created_at' => now(),
        ]);
        $this->chat($contact, ['type' => 'inbound', 'status' => 'delivered']);
        ChatTicket::create([
            'contact_id' => $contact->id,
            'assigned_to' => $assignedTo,
            'status' => 'open',
            'is_latest' => true,
        ]);

        return $contact;
    }

    private function manualMode(bool $agentsSeeAll): void
    {
        $metadata = json_decode($this->organization->fresh()->metadata, true) ?: [];
        $metadata['tickets'] = [
            'active' => true,
            'assignment_mode' => 'manual',
            'auto_assignment' => false,
            'allow_agents_to_view_all_chats' => $agentsSeeAll,
        ];
        $this->organization->forceFill(['metadata' => json_encode($metadata)])->save();
        Cache::forget("org_settings_{$this->organization->id}");
    }

    private function actAs(User $user): void
    {
        $this->actingAs($user);
        session(['current_organization' => $this->organization->id]);
    }

    /** @return array<int, int> أرقام جهات الاتصال في القائمة كما تصل للصفحة. */
    private function listedIds(string $query = ''): array
    {
        $rows = $this->get('/chats' . $query)->assertOk()->viewData('page')['props']['rows'];
        $rows = json_decode(json_encode($rows), true);

        return array_map('intval', array_column($rows['data'] ?? $rows, 'id'));
    }

    /** @return array<int, int> */
    private function loadMoreIds(string $query): array
    {
        return array_map('intval', array_column($this->getJson('/chats/load-more' . $query)->assertOk()->json('data'), 'id'));
    }

    public function test_with_view_all_off_an_agent_cannot_see_the_unassigned_folder(): void
    {
        $this->manualMode(agentsSeeAll: false);
        $this->actAs($this->agent);

        $this->assertSame([], $this->listedIds('?status=unassigned'));
        $this->assertSame([], $this->loadMoreIds('?status=unassigned&contact_page=1'));
        $this->assertSame([$this->mine->id], $this->listedIds());
    }

    public function test_with_view_all_off_the_owner_sees_the_unassigned_conversation(): void
    {
        $this->manualMode(agentsSeeAll: false);
        $this->actAs($this->owner);

        $this->assertSame([$this->unassigned->id], $this->listedIds('?status=unassigned'));
    }

    public function test_with_view_all_off_an_agent_cannot_open_reply_to_or_take_an_unassigned_conversation(): void
    {
        $this->manualMode(agentsSeeAll: false);
        $this->actAs($this->agent);

        $this->get('/chats/' . $this->unassigned->uuid)->assertRedirect('/chats');
        $this->post('/chats', [
            'uuid' => $this->unassigned->uuid,
            'message' => 'أهلاً',
            'type' => 'text',
            'tempMessageId' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->put('/tickets/' . $this->unassigned->uuid . '/assign', ['id' => $this->agent->id])->assertForbidden();

        $this->assertNull(ChatTicket::where('contact_id', $this->unassigned->id)->value('assigned_to'));
        $this->assertNotContains(
            $this->agent->id,
            app(ChatChannelRecipients::class)->resolveUserIds($this->organization->id, $this->unassigned->id)
        );
    }

    /** قائمة الفريق التي يُسند منها رأس المحادثة محجوبة عن الموظف في كل الأحوال. */
    public function test_an_agent_cannot_load_the_team_list_used_by_the_assign_dropdown(): void
    {
        $this->manualMode(agentsSeeAll: true);
        $this->actAs($this->agent);

        $this->getJson('/team')->assertForbidden();
    }

    public function test_with_view_all_on_an_agent_sees_the_unassigned_conversation(): void
    {
        $this->manualMode(agentsSeeAll: true);
        $this->actAs($this->agent);

        $this->assertSame([$this->unassigned->id], $this->listedIds('?status=unassigned'));
        $this->get('/chats/' . $this->unassigned->uuid)->assertOk();
    }
}

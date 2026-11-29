<?php

namespace Tests\Feature\Chat;

use App\Events\ConversationAssigneeChanged;
use App\Jobs\ProcessTicketAssignmentJob;
use App\Models\Chat;
use App\Models\ChatTicket;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Team;
use App\Models\User;
use App\Services\Chat\ChatBroadcastPayloadBuilder;
use App\Services\Chat\ChatChannelRecipients;
use App\Services\Chat\ConversationHandoff;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Cycle\CycleTestCase;

/**
 * من يحمل المحادثة يصل لكل شاشة تعرضها لحظة يتغيّر.
 *
 * كان الإسناد (يدوياً، أو تلقائياً، أو من الأتمتة، أو بإغلاق المحادثة) يُكتب
 * في chat_tickets ولا يُبثّ شيء: المدير يرى الصفّ بلا اسم الموظف أو باسمٍ قديم
 * حتى يُعيد تحميل الصفحة. الحدث يحمل المسند إليه واسمه ومن كان قبله.
 */
class ConversationAssigneeChangedTest extends CycleTestCase
{
    private User $agent;
    private User $other;
    private Contact $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([ConversationAssigneeChanged::class]);

        $this->agent = $this->member('سارة', 'أحمد', 'agent');
        $this->other = $this->member('خليل', 'منصور', 'agent');
        $this->customer = $this->contact(['latest_chat_created_at' => now()]);
        $this->chat($this->customer, ['type' => 'inbound', 'status' => 'delivered']);
        $this->tickets(['assignment_mode' => 'manual', 'allow_agents_to_view_all_chats' => true]);
    }

    private function member(string $first, string $last, string $role, ?Organization $organization = null): User
    {
        $user = User::factory()->create(['role' => 'user', 'first_name' => $first, 'last_name' => $last]);
        Team::factory()->create([
            'user_id' => $user->id,
            'organization_id' => ($organization ?? $this->organization)->id,
            'role' => $role,
            'created_by' => $this->owner->id,
        ]);

        return $user;
    }

    private function tickets(array $settings): void
    {
        $metadata = json_decode($this->organization->fresh()->metadata, true) ?: [];
        $metadata['tickets'] = array_merge(['active' => true, 'auto_assignment' => false], $settings);
        $this->organization->forceFill(['metadata' => json_encode($metadata)])->save();
        Cache::forget("org_settings_{$this->organization->id}");
    }

    private function openTicket(?int $assignedTo, string $status = 'open'): ChatTicket
    {
        return ChatTicket::create([
            'contact_id' => $this->customer->id,
            'assigned_to' => $assignedTo,
            'status' => $status,
            'is_latest' => true,
        ]);
    }

    private function asOwner(): void
    {
        $this->actingAs($this->owner);
        session(['current_organization' => $this->organization->id]);
    }

    /** @return array<int, ConversationAssigneeChanged> */
    private function announced(): array
    {
        return collect(Event::dispatched(ConversationAssigneeChanged::class))->map(fn ($call) => $call[0])->values()->all();
    }

    private function assertOneChange(?int $from, ?int $to, string $via): ConversationAssigneeChanged
    {
        $events = $this->announced();
        $this->assertCount(1, $events, 'expected exactly one assignee broadcast, got ' . count($events));
        $payload = $events[0]->broadcastWith();
        $this->assertSame($this->customer->id, $payload['contact_id']);
        $this->assertSame((string) $this->customer->uuid, $payload['contact_uuid']);
        $this->assertSame($to, $payload['assigned_to']);
        $this->assertSame($from, $payload['previous_assigned_to']);
        $this->assertSame($via, $payload['via']);

        return $events[0];
    }

    // ───────────────────── كل من يكتب المسند إليه ─────────────────────

    public function test_assigning_from_the_conversation_header_announces_the_new_assignee_with_his_name(): void
    {
        $this->openTicket(null);
        $this->asOwner();

        $this->put('/tickets/' . $this->customer->uuid . '/assign', ['id' => $this->agent->id])->assertRedirect();

        $event = $this->assertOneChange(null, $this->agent->id, 'manual');
        $payload = $event->broadcastWith();
        $this->assertSame('سارة أحمد', $payload['assigned_to_name']);
        $this->assertSame('سارة', $payload['assigned_to_first_name']);
        $this->assertIsInt($payload['at']);
        $this->assertGreaterThan(1_700_000_000_000, $payload['at'], 'at is a millisecond timestamp');
    }

    public function test_reassigning_carries_who_had_it_before(): void
    {
        $this->openTicket($this->agent->id);
        $this->asOwner();

        $this->put('/tickets/' . $this->customer->uuid . '/assign', ['id' => $this->other->id])->assertRedirect();

        $this->assertOneChange($this->agent->id, $this->other->id, 'manual');
    }

    public function test_assigning_to_the_same_employee_again_announces_nothing(): void
    {
        $this->openTicket($this->agent->id);
        $this->asOwner();

        $this->put('/tickets/' . $this->customer->uuid . '/assign', ['id' => $this->agent->id])->assertRedirect();

        $this->assertSame([], $this->announced());
    }

    public function test_closing_someone_elses_conversation_announces_that_it_moved_to_the_closer(): void
    {
        $this->openTicket($this->agent->id);
        $this->asOwner();

        $this->put('/tickets/' . $this->customer->uuid . '/update', ['status' => 'closed'])->assertRedirect();

        $this->assertOneChange($this->agent->id, $this->owner->id, 'status');
    }

    public function test_closing_your_own_conversation_announces_nothing(): void
    {
        $this->openTicket($this->owner->id);
        $this->asOwner();

        $this->put('/tickets/' . $this->customer->uuid . '/update', ['status' => 'closed'])->assertRedirect();

        $this->assertSame([], $this->announced());
    }

    public function test_automatic_assignment_of_a_new_conversation_is_announced(): void
    {
        $this->tickets(['assignment_mode' => 'auto', 'auto_assignment' => true]);

        ProcessTicketAssignmentJob::dispatchSync($this->customer->id, $this->organization->id, true);

        $assigned = ChatTicket::where('contact_id', $this->customer->id)->where('is_latest', true)->value('assigned_to');
        $this->assertNotNull($assigned);
        $this->assertOneChange(null, (int) $assigned, 'auto');
    }

    public function test_a_new_conversation_left_unassigned_announces_nothing(): void
    {
        ProcessTicketAssignmentJob::dispatchSync($this->customer->id, $this->organization->id, true);

        $this->assertNotNull(ChatTicket::where('contact_id', $this->customer->id)->first());
        $this->assertSame([], $this->announced());
    }

    public function test_reopening_with_reassignment_announces_the_change(): void
    {
        $this->tickets(['assignment_mode' => 'auto', 'auto_assignment' => true, 'reassign_reopened_chats' => true]);
        $this->openTicket($this->other->id, 'closed');
        // خليل مشغول بمحادثتين، فالأقلّ انشغالاً غيره.
        foreach (['+966500000201', '+966500000202'] as $phone) {
            $busy = $this->contact(['phone' => $phone]);
            ChatTicket::create(['contact_id' => $busy->id, 'assigned_to' => $this->other->id, 'status' => 'open', 'is_latest' => true]);
        }

        ProcessTicketAssignmentJob::dispatchSync($this->customer->id, $this->organization->id, false);

        $assigned = ChatTicket::where('contact_id', $this->customer->id)->where('is_latest', true)->value('assigned_to');
        $this->assertNotNull($assigned);
        $this->assertNotSame($this->other->id, (int) $assigned);
        $this->assertOneChange($this->other->id, (int) $assigned, 'reopen');
    }

    public function test_reopening_that_keeps_the_assignee_announces_nothing(): void
    {
        $this->openTicket($this->agent->id, 'closed');

        ProcessTicketAssignmentJob::dispatchSync($this->customer->id, $this->organization->id, false);

        $this->assertSame('open', ChatTicket::where('contact_id', $this->customer->id)->value('status'));
        $this->assertSame([], $this->announced());
    }

    public function test_the_automation_transfer_step_is_announced(): void
    {
        $this->openTicket(null);

        $result = app(ConversationHandoff::class)->transfer($this->customer, [$this->agent->id]);

        $this->assertTrue($result['changed']);
        $this->assertOneChange(null, $this->agent->id, 'handoff');
    }

    public function test_nothing_is_announced_when_the_assignment_is_rolled_back(): void
    {
        $this->openTicket(null);

        try {
            DB::transaction(function () {
                $this->customer->assignToUserThroughTicket($this->agent);
                throw new \RuntimeException('later step failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertNull(ChatTicket::where('contact_id', $this->customer->id)->value('assigned_to'));
        $this->assertSame([], $this->announced());
    }

    // ───────────────────── من يستلم الحدث ─────────────────────

    /** @return array<int, int> */
    private function recipients(ConversationAssigneeChanged $event): array
    {
        $ids = array_map(function (PresenceChannel $channel) {
            $this->assertMatchesRegularExpression('/^presence-chats\.ch' . $this->organization->id . '\.\d+$/', $channel->name);

            return (int) substr(strrchr($channel->name, '.'), 1);
        }, $event->broadcastOn());
        sort($ids);

        return $ids;
    }

    public function test_when_agents_see_everything_every_member_receives_it(): void
    {
        $this->openTicket(null);
        $this->asOwner();
        $this->put('/tickets/' . $this->customer->uuid . '/assign', ['id' => $this->agent->id]);

        $expected = [$this->owner->id, $this->agent->id, $this->other->id];
        sort($expected);
        $this->assertSame($expected, $this->recipients($this->announced()[0]));
    }

    public function test_when_agents_see_only_their_own_the_old_and_new_assignee_both_receive_it(): void
    {
        $this->tickets(['assignment_mode' => 'manual', 'allow_agents_to_view_all_chats' => false]);
        $bystander = $this->member('منى', 'سالم', 'agent');
        $stranger = $this->member('غريب', 'آخر', 'owner', Organization::factory()->create(['created_by' => $this->owner->id, 'metadata' => '{}']));
        $this->openTicket($this->agent->id);
        $this->asOwner();

        $this->put('/tickets/' . $this->customer->uuid . '/assign', ['id' => $this->other->id]);

        $recipients = $this->recipients($this->announced()[0]);
        $this->assertContains($this->owner->id, $recipients);
        $this->assertContains($this->agent->id, $recipients, 'the agent who lost it must hear so his row goes away');
        $this->assertContains($this->other->id, $recipients, 'the new assignee must hear');
        $this->assertNotContains($bystander->id, $recipients);
        $this->assertNotContains($stranger->id, $recipients);
    }

    public function test_a_removed_former_assignee_does_not_receive_it(): void
    {
        $this->tickets(['assignment_mode' => 'manual', 'allow_agents_to_view_all_chats' => false]);
        $this->openTicket($this->agent->id);
        Team::where('user_id', $this->agent->id)->where('organization_id', $this->organization->id)->delete();
        $this->asOwner();

        $this->put('/tickets/' . $this->customer->uuid . '/assign', ['id' => $this->other->id]);

        $this->assertNotContains($this->agent->id, $this->recipients($this->announced()[0]));
    }

    public function test_a_recipients_failure_never_breaks_the_assignment(): void
    {
        Event::fake([]);
        $this->mock(ChatChannelRecipients::class)->shouldReceive('resolveUserIds')->andThrow(new \RuntimeException('db down'));
        $this->openTicket(null);
        $this->asOwner();

        $this->put('/tickets/' . $this->customer->uuid . '/assign', ['id' => $this->agent->id])->assertRedirect();

        $this->assertSame($this->agent->id, (int) ChatTicket::where('contact_id', $this->customer->id)->value('assigned_to'));
    }

    // ───────────────────── الصفّ الجديد في القائمة ─────────────────────

    /** @return array<string, mixed> قيمة الرسالة كما يبثّها NewChatEvent. */
    private function broadcastValue(Chat $chat): array
    {
        $wrapped = app(ChatBroadcastPayloadBuilder::class)->buildWrappedChat([['type' => 'chat', 'value' => $chat->toArray()]], $this->organization->id, false);

        return $wrapped[0]['value'];
    }

    public function test_an_inbound_message_broadcast_carries_the_current_assignee(): void
    {
        $this->openTicket($this->agent->id);
        $inbound = Chat::where('contact_id', $this->customer->id)->firstOrFail();

        $value = $this->broadcastValue($inbound);

        $this->assertArrayHasKey('ticket_assigned_to', $value);
        $this->assertSame($this->agent->id, $value['ticket_assigned_to']);
    }

    public function test_an_inbound_message_of_an_unassigned_conversation_carries_null(): void
    {
        $this->openTicket(null);
        $inbound = Chat::where('contact_id', $this->customer->id)->firstOrFail();

        $value = $this->broadcastValue($inbound);

        $this->assertArrayHasKey('ticket_assigned_to', $value);
        $this->assertNull($value['ticket_assigned_to']);
    }

    /** الصادرة لا تبني صفّاً جديداً، وردود الـAPI تبني الرسائل واحدة واحدة: لا استعلام إضافي لهما. */
    public function test_outbound_broadcasts_and_per_message_api_values_do_not_look_the_ticket_up(): void
    {
        $this->openTicket($this->agent->id);
        $outbound = $this->chat($this->customer, ['type' => 'outbound']);
        $inbound = Chat::where('contact_id', $this->customer->id)->where('type', 'inbound')->firstOrFail();

        $this->assertArrayNotHasKey('ticket_assigned_to', $this->broadcastValue($outbound));
        $this->assertArrayNotHasKey('ticket_assigned_to', minimalChatValue($inbound->toArray()));
    }
}

<?php

namespace Tests\Feature\MobileApi;

use App\Events\ConversationAssigneeChanged;
use App\Models\ChatTicket;
use App\Models\Contact;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * الإسناد والإغلاق من التطبيق يُبثّان كما من الويب: شاشة المدير على الويب
 * تعرض من يحمل المحادثة ولو أسندها موظف من جواله.
 */
class MobileAssigneeChangedTest extends MobileApiTestCase
{
    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([ConversationAssigneeChanged::class]);
        $this->organization->forceFill(['metadata' => json_encode(['tickets' => ['active' => true, 'allow_agents_to_view_all_chats' => true]])])->save();

        $this->contact = Contact::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'first_name' => 'عميل',
            'phone' => '+966500000001',
            'created_by' => $this->owner->id,
        ]);
    }

    private function ticket(?int $assignedTo): void
    {
        ChatTicket::create(['contact_id' => $this->contact->id, 'assigned_to' => $assignedTo, 'status' => 'open', 'is_latest' => true]);
    }

    /** @return array<int, array<string, mixed>> */
    private function payloads(): array
    {
        return collect(Event::dispatched(ConversationAssigneeChanged::class))->map(fn ($call) => $call[0]->broadcastWith())->values()->all();
    }

    public function test_assigning_from_the_app_is_announced(): void
    {
        $this->ticket(null);
        $agent = $this->member('agent');

        $this->postJson('/api/v1/assign-ticket', ['contact_id' => $this->contact->id, 'user_id' => $agent->id])->assertOk();

        $payloads = $this->payloads();
        $this->assertCount(1, $payloads);
        $this->assertSame($agent->id, $payloads[0]['assigned_to']);
        $this->assertNull($payloads[0]['previous_assigned_to']);
        $this->assertSame('manual', $payloads[0]['via']);
        $this->assertSame((string) $this->contact->uuid, $payloads[0]['contact_uuid']);
    }

    public function test_closing_from_the_app_announces_that_it_moved_to_the_closer(): void
    {
        $agent = $this->member('agent');
        $this->ticket($agent->id);

        $this->postJson("/api/v1/toggle-ticket-status/{$this->contact->id}", ['status' => 'closed'])->assertOk();

        $payloads = $this->payloads();
        $this->assertCount(1, $payloads);
        $this->assertSame($this->owner->id, $payloads[0]['assigned_to']);
        $this->assertSame($agent->id, $payloads[0]['previous_assigned_to']);
        $this->assertSame('status', $payloads[0]['via']);
    }
}

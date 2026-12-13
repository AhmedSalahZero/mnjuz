<?php

namespace Tests\Feature\MobileApi;

use App\Events\ContactUpdated;
use App\Models\Contact;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * تعديل العميل من التطبيق يُبثّ كما من الويب: موظف آخر فاتح المحادثة على
 * جواله يرى الاسم الجديد والحظر دون أن يُحدّث.
 */
class MobileContactUpdatedTest extends MobileApiTestCase
{
    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([ContactUpdated::class]);
        $this->organization->forceFill(['metadata' => json_encode(['tickets' => ['active' => true, 'allow_agents_to_view_all_chats' => true]])])->save();

        $this->contact = Contact::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'first_name' => 'عميل',
            'phone' => '+966500000001',
            'created_by' => $this->owner->id,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function payloads(): array
    {
        return collect(Event::dispatched(ContactUpdated::class))->map(fn ($call) => $call[0]->broadcastWith())->values()->all();
    }

    public function test_renaming_from_the_app_is_announced(): void
    {
        $this->putJson('/api/v1/contacts/' . $this->contact->uuid, ['first_name' => 'خالد'])->assertOk();

        $payloads = $this->payloads();
        $this->assertCount(1, $payloads);
        $this->assertSame(['first_name'], $payloads[0]['changed']);
        $this->assertSame('edit', $payloads[0]['via']);
        $this->assertSame('خالد', $payloads[0]['contact']['full_name']);
    }

    public function test_blocking_from_the_app_is_announced(): void
    {
        $this->putJson('/api/v1/contacts/' . $this->contact->uuid, ['is_blocked' => true])->assertOk();

        $payloads = $this->payloads();
        $this->assertCount(1, $payloads);
        $this->assertSame(['is_blocked'], $payloads[0]['changed']);
        $this->assertTrue($payloads[0]['contact']['is_blocked']);
    }

    public function test_opting_out_from_the_app_is_announced(): void
    {
        $this->putJson('/api/v1/contacts/' . $this->contact->id . '/marketing', ['opted_out' => true])->assertOk();

        $payloads = $this->payloads();
        $this->assertCount(1, $payloads);
        $this->assertSame(['marketing_opted_out'], $payloads[0]['changed']);
        $this->assertSame('marketing', $payloads[0]['via']);
    }
}

<?php

namespace Tests\Feature\Chat;

use App\Events\ContactUpdated;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Organization;
use App\Models\Team;
use App\Models\User;
use App\Services\Broadcasting\BroadcastProvider;
use App\Services\Chat\ChatChannelRecipients;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Cycle\CycleTestCase;

/**
 * تعديل بيانات العميل يصل للشاشات المفتوحة على التطبيق.
 *
 * كان التعديل (الاسم، الرقم، المفضّلة، الحظر، العروض) يُحفظ ولا يُبثّ شيء:
 * الموظف الآخر يبقى يرى الاسم القديم في القائمة ورأس المحادثة حتى يُحدّث.
 */
class ContactUpdatedEventTest extends CycleTestCase
{
    private Contact $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([ContactUpdated::class]);
        $this->customer = $this->contact(['first_name' => 'أحمد', 'last_name' => null, 'email' => 'ahmed@example.com', 'latest_chat_created_at' => now()]);
        $this->chat($this->customer, ['type' => 'inbound', 'status' => 'delivered']);
        $this->tickets(['allow_agents_to_view_all_chats' => true]);
        $this->actingAs($this->owner);
        session(['current_organization' => $this->organization->id]);
    }

    private function tickets(array $settings): void
    {
        $metadata = json_decode($this->organization->fresh()->metadata, true) ?: [];
        $metadata['tickets'] = array_merge(['active' => true, 'auto_assignment' => false], $settings);
        $this->organization->forceFill(['metadata' => json_encode($metadata)])->save();
        Cache::forget("org_settings_{$this->organization->id}");
    }

    private function member(string $role, ?Organization $organization = null): User
    {
        $user = User::factory()->create(['role' => 'user']);
        Team::factory()->create([
            'user_id' => $user->id,
            'organization_id' => ($organization ?? $this->organization)->id,
            'role' => $role,
            'created_by' => $this->owner->id,
        ]);

        return $user;
    }

    /** @return array<int, ContactUpdated> */
    private function announced(): array
    {
        return collect(Event::dispatched(ContactUpdated::class))->map(fn ($call) => $call[0])->values()->all();
    }

    /** @return array<string, mixed> */
    private function onlyPayload(): array
    {
        $events = $this->announced();
        $this->assertCount(1, $events);

        return $events[0]->broadcastWith();
    }

    private function edit(array $overrides = []): void
    {
        $this->post('/contacts/' . $this->customer->uuid, array_merge([
            'first_name' => 'أحمد',
            'last_name' => '',
            'phone' => '+966502486051',
            'email' => 'ahmed@example.com',
        ], $overrides))->assertSessionHasNoErrors();
    }

    // ───────────────────── التعديل من صفحة العميل ─────────────────────

    public function test_renaming_from_the_contact_page_is_announced_with_the_new_name(): void
    {
        $this->edit(['first_name' => 'أحمد', 'last_name' => 'علي']);

        $payload = $this->onlyPayload();
        $this->assertSame(['last_name'], $payload['changed']);
        $this->assertSame('edit', $payload['via']);
        $this->assertSame($this->customer->id, $payload['contact_id']);
        $this->assertSame((string) $this->customer->uuid, $payload['contact_uuid']);
        $this->assertSame('أحمد علي', $payload['contact']['full_name']);
        $this->assertSame('علي', $payload['contact']['last_name']);
        $this->assertSame('+966502486051', $payload['contact']['phone']);
        $this->assertSame('ahmed@example.com', $payload['contact']['email']);
        $this->assertFalse($payload['contact_info_hidden']);
        $this->assertIsInt($payload['at']);
    }

    public function test_saving_without_any_change_announces_nothing(): void
    {
        $this->edit();

        $this->assertSame([], $this->announced());
    }

    public function test_creating_a_contact_announces_nothing(): void
    {
        $this->post('/contacts', ['first_name' => 'جديد', 'phone' => '+966500000077'])->assertSessionHasNoErrors();

        $this->assertTrue(Contact::where('first_name', 'جديد')->exists());
        $this->assertSame([], $this->announced());
    }

    public function test_changing_the_groups_is_announced(): void
    {
        $group = ContactGroup::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'name' => 'VIP',
            'created_by' => $this->owner->id,
        ]);

        $this->edit(['group' => [$group->uuid]]);

        $this->assertSame(['groups'], $this->onlyPayload()['changed']);
    }

    public function test_custom_fields_are_announced_as_fields_without_their_values(): void
    {
        $this->edit(['metadata' => ['City' => 'Riyadh']]);

        $payload = $this->onlyPayload();
        $this->assertSame(['fields'], $payload['changed']);
        $this->assertStringNotContainsString('Riyadh', json_encode($payload));
    }

    public function test_the_same_custom_fields_sent_again_announce_nothing(): void
    {
        $this->customer->forceFill(['metadata' => json_encode(['City' => 'Riyadh'])])->save();

        $this->edit(['metadata' => ['City' => 'Riyadh']]);

        $this->assertSame([], $this->announced());
    }

    public function test_numbers_and_email_are_left_out_when_the_organization_hides_them_from_agents(): void
    {
        $this->tickets(['allow_agents_to_view_all_chats' => true, 'encrypt_contacts_for_agents' => true]);

        $this->edit(['first_name' => 'محمد']);

        $payload = $this->onlyPayload();
        $this->assertTrue($payload['contact_info_hidden']);
        $this->assertNull($payload['contact']['phone']);
        $this->assertNull($payload['contact']['formatted_phone_number']);
        $this->assertNull($payload['contact']['email']);
        $this->assertStringNotContainsString('502486051', json_encode($payload));
        $this->assertSame('محمد', $payload['contact']['first_name']);
    }

    public function test_nothing_is_announced_when_the_save_is_rolled_back(): void
    {
        try {
            DB::transaction(function () {
                $this->customer->markAsBlocked();
                throw new \RuntimeException('later step failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $this->announced());
    }

    // ───────────────────── المفضّلة والحظر والعروض ─────────────────────

    public function test_marking_as_favorite_is_announced(): void
    {
        $this->put('/contacts/favorite/' . $this->customer->uuid, ['favorite' => 1]);

        $payload = $this->onlyPayload();
        $this->assertSame(['is_favorite'], $payload['changed']);
        $this->assertSame('favorite', $payload['via']);
        $this->assertTrue($payload['contact']['is_favorite']);
    }

    public function test_favorite_sent_again_announces_nothing(): void
    {
        $this->customer->forceFill(['is_favorite' => 1])->save();

        $this->put('/contacts/favorite/' . $this->customer->uuid, ['favorite' => 1]);

        $this->assertSame([], $this->announced());
    }

    /**
     * الحظر من الويب يمرّ بطلب Guzzle مباشر لـ Graph لا يُزيَّف هنا، فالاختبار
     * على النقطة التي يناديها بعد نجاح الطلب.
     */
    public function test_blocking_and_unblocking_are_announced(): void
    {
        $this->customer->markAsBlocked();
        $this->customer->markAsUnBlocked();

        $payloads = array_map(fn (ContactUpdated $e) => $e->broadcastWith(), $this->announced());
        $this->assertCount(2, $payloads);
        $this->assertSame(['is_blocked'], $payloads[0]['changed']);
        $this->assertSame('block', $payloads[0]['via']);
        $this->assertTrue($payloads[0]['contact']['is_blocked']);
        $this->assertFalse($payloads[1]['contact']['is_blocked']);
    }

    public function test_opting_out_of_campaigns_is_announced_and_again_does_nothing(): void
    {
        $this->put('/contacts/' . $this->customer->uuid . '/marketing', ['opted_out' => true]);

        $payload = $this->onlyPayload();
        $this->assertSame(['marketing_opted_out'], $payload['changed']);
        $this->assertSame('marketing', $payload['via']);
        $this->assertTrue($payload['contact']['marketing_opted_out']);
        $this->assertNotNull($payload['contact']['marketing_opted_out_at_iso']);

        Event::fake([ContactUpdated::class]);
        $this->put('/contacts/' . $this->customer->uuid . '/marketing', ['opted_out' => true]);
        $this->assertSame([], $this->announced());

        $this->put('/contacts/' . $this->customer->uuid . '/marketing', ['opted_out' => false]);
        $payload = $this->onlyPayload();
        $this->assertFalse($payload['contact']['marketing_opted_out']);
        $this->assertNull($payload['contact']['marketing_opted_out_at_iso']);
    }

    // ───────────────────── من يستلم الحدث ─────────────────────

    /** @return array<int, int> */
    private function recipients(ContactUpdated $event): array
    {
        $ids = array_map(function (PresenceChannel $channel) {
            $this->assertMatchesRegularExpression('/^presence-chats\.ch' . $this->organization->id . '\.\d+$/', $channel->name);

            return (int) substr(strrchr($channel->name, '.'), 1);
        }, $event->broadcastOn());
        sort($ids);

        return $ids;
    }

    public function test_only_people_who_see_the_chat_receive_it(): void
    {
        $this->tickets(['allow_agents_to_view_all_chats' => false]);
        $bystander = $this->member('agent');
        $stranger = $this->member('owner', Organization::factory()->create(['created_by' => $this->owner->id, 'metadata' => '{}']));

        $this->edit(['first_name' => 'محمد']);

        $recipients = $this->recipients($this->announced()[0]);
        $this->assertContains($this->owner->id, $recipients);
        $this->assertNotContains($bystander->id, $recipients);
        $this->assertNotContains($stranger->id, $recipients);
    }

    public function test_it_goes_out_on_the_organization_broadcast_connection(): void
    {
        $this->edit(['first_name' => 'محمد']);

        $this->assertSame(
            [BroadcastProvider::connectionNameForOrganization((int) $this->organization->id)],
            $this->announced()[0]->broadcastConnections()
        );
    }

    public function test_a_recipients_failure_never_breaks_the_save(): void
    {
        Event::fake([]);
        $this->mock(ChatChannelRecipients::class)->shouldReceive('resolveUserIds')->andThrow(new \RuntimeException('db down'));

        $this->edit(['first_name' => 'محمد']);

        $this->assertSame('محمد', $this->customer->fresh()->first_name);
    }
}

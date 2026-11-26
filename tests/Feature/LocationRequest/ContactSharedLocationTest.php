<?php

namespace Tests\Feature\LocationRequest;

use App\Models\Contact;
use App\Services\ChatService;
use Illuminate\Support\Str;
use Tests\Feature\Cycle\CycleTestCase;

/**
 * الموقع الذي يشاركه العميل على واتساب يُحفظ على جهة الاتصال.
 *
 * عمود location مستقلّ عن address (عنوان النموذج): آخر موقع، والأحدث يغلب
 * حتى لو وصلت الرسائل بغير ترتيبها.
 */
class ContactSharedLocationTest extends CycleTestCase
{
    private function shareLocation(array $location, ?int $timestamp = null, array $extra = []): void
    {
        $this->postJson($this->webhookUrl(), $this->payload('messages', [
            'contacts' => [['profile' => ['name' => 'أحمد'], 'wa_id' => '966502486051']],
            'messages' => [$this->textMessage(array_merge([
                'type' => 'location',
                'timestamp' => (string) ($timestamp ?? now()->timestamp),
                'location' => $location,
            ], $extra))],
        ]))->assertOk();
    }

    private function storedLocation(): ?array
    {
        // النصّ الخام كما في العمود، لا ما يُرجعه cast الموديل.
        $raw = Contact::where('organization_id', $this->organization->id)->where('phone', '+966502486051')->toBase()->value('location');

        return $raw === null ? null : json_decode($raw, true);
    }

    public function test_a_shared_location_is_saved_on_the_contact(): void
    {
        $this->shareLocation(['latitude' => 24.7136, 'longitude' => 46.6753, 'name' => 'المكتب', 'address' => 'الرياض'], 1795000000, [
            'context' => ['id' => 'wamid.REQUEST'],
        ]);

        $stored = $this->storedLocation();
        $this->assertSame(24.7136, $stored['latitude']);
        $this->assertSame(46.6753, $stored['longitude']);
        $this->assertSame('المكتب', $stored['name']);
        $this->assertSame('الرياض', $stored['address']);
        $this->assertSame('2026-11-18T11:06:40Z', $stored['shared_at']);
        $this->assertNotNull($stored['chat_id']);

        $contact = Contact::where('phone', '+966502486051')->firstOrFail();
        $this->assertSame(24.7136, $contact->location['latitude'], 'الموديل يقرؤه مصفوفة');
    }

    public function test_a_newer_location_replaces_an_older_one_but_not_the_reverse(): void
    {
        $this->shareLocation(['latitude' => 24.1, 'longitude' => 46.1], 1795000100);
        $this->shareLocation(['latitude' => 21.5, 'longitude' => 39.2], 1795000000);

        $this->assertSame(24.1, $this->storedLocation()['latitude'], 'الأقدم وصل متأخّراً فلا يكتب فوق الأحدث');

        $this->shareLocation(['latitude' => 26.4, 'longitude' => 50.1], 1795000200);

        $this->assertSame(26.4, $this->storedLocation()['latitude']);
    }

    public function test_other_messages_leave_the_location_alone(): void
    {
        $this->shareLocation(['latitude' => 24.1, 'longitude' => 46.1]);

        $this->postJson($this->webhookUrl(), $this->payload('messages', [
            'contacts' => [['profile' => ['name' => 'أحمد'], 'wa_id' => '966502486051']],
            'messages' => [$this->textMessage(['text' => ['body' => 'شكراً']])],
        ]))->assertOk();

        $this->assertSame(24.1, $this->storedLocation()['latitude']);
    }

    public function test_an_unusable_point_is_not_saved_and_the_chat_still_lands(): void
    {
        $this->shareLocation(['latitude' => 0, 'longitude' => 0]);

        $this->assertNull($this->storedLocation());
        $this->assertSame(1, \App\Models\Chat::where('type', 'inbound')->count());
    }

    public function test_editing_the_contact_keeps_the_location(): void
    {
        $this->shareLocation(['latitude' => 24.1, 'longitude' => 46.1]);
        $contact = Contact::where('phone', '+966502486051')->firstOrFail();

        $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->post('/contacts/' . $contact->uuid, [
                'first_name' => 'أحمد',
                'last_name' => 'علي',
                'phone' => '+966502486051',
                'email' => null,
                'street' => 'شارع الملك فهد',
            ])->assertSessionHasNoErrors();

        $this->assertSame('علي', $contact->fresh()->last_name, 'التعديل حُفظ');
        $this->assertSame(24.1, $this->storedLocation()['latitude']);
    }

    public function test_the_chat_page_carries_the_location(): void
    {
        $this->shareLocation(['latitude' => 24.1, 'longitude' => 46.1, 'name' => 'المكتب']);
        $contact = Contact::where('phone', '+966502486051')->firstOrFail();

        $this->actingAs($this->owner);
        session(['current_organization' => $this->organization->id]);
        $payload = $this->get('/chats/' . $contact->uuid)->assertOk()->viewData('page')['props']['contact'];

        $this->assertSame('المكتب', $payload['location']['name']);
        $this->assertSame(24.1, ChatService::contactPayloadForChatView($contact->fresh())['location']['latitude']);
    }

    public function test_a_contact_who_never_shared_has_no_location(): void
    {
        $contact = $this->contact();

        $this->assertNull($contact->fresh()->location);
        $this->assertNull(ChatService::contactPayloadForChatView($contact->fresh())['location']);
    }

    /** مسارٌ واقف على «طلب الموقع» يمضي بالموقع القادم عبر الـ webhook نفسه. */
    public function test_a_waiting_flow_moves_on_when_the_location_arrives_through_the_webhook(): void
    {
        \App\Models\Addon::factory()->create(['name' => 'Flow builder', 'status' => 1, 'is_active' => 1]);
        $plan = \App\Models\SubscriptionPlan::create([
            'name' => 'Flows', 'price' => 0, 'period' => 'monthly',
            'metadata' => json_encode(['message_limit' => -1, 'addons' => ['Flow builder' => true]]),
        ]);
        \App\Models\Subscription::where('organization_id', $this->organization->id)->update(['plan_id' => $plan->id]);

        $requests = new \ArrayObject();
        $stack = \GuzzleHttp\HandlerStack::create(function ($request) use ($requests) {
            $requests[] = json_decode((string) $request->getBody(), true);

            return \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(200, [], json_encode(['messages' => [['id' => 'wamid.OUT' . count($requests)]]])));
        });
        $this->app->bind(\GuzzleHttp\Client::class, fn () => new \GuzzleHttp\Client(['handler' => $stack]));

        $node = fn (string $id, string $type, array $fields) => ['id' => $id, 'type' => $type, 'label' => $type, 'position' => ['x' => 0, 'y' => 0], 'data' => ['title' => $type, 'metadata' => ['fields' => $fields]]];
        $nodes = [
            $node('1', 'start', ['type' => 'keywords', 'keywords' => 'توصيل']),
            $node('2', 'location_request', ['type' => 'location request', 'body' => 'شاركنا موقعك']),
            $node('3', 'text', ['type' => 'text', 'body' => 'وصلنا موقعك']),
        ];
        \Modules\FlowBuilder\Models\Flow::create([
            'organization_id' => $this->organization->id,
            'name' => 'delivery',
            'status' => 'active',
            'trigger' => 'keywords',
            'keywords' => 'توصيل',
            'metadata' => json_encode(['nodes' => $nodes, 'edges' => [
                ['id' => 'e1', 'source' => '1', 'target' => '2', 'sourceHandle' => null, 'sourceNode' => $nodes[0], 'targetNode' => $nodes[1]],
                ['id' => 'e2', 'source' => '2', 'target' => '3', 'sourceHandle' => null, 'sourceNode' => $nodes[1], 'targetNode' => $nodes[2]],
            ]], JSON_UNESCAPED_UNICODE),
        ]);

        $this->postJson($this->webhookUrl(), $this->payload('messages', [
            'contacts' => [['profile' => ['name' => 'أحمد'], 'wa_id' => '966502486051']],
            'messages' => [$this->textMessage(['text' => ['body' => 'توصيل']])],
        ]))->assertOk();
        $this->shareLocation(['latitude' => 24.1, 'longitude' => 46.1], null, ['context' => ['id' => 'wamid.OUT1']]);

        $bodies = array_map(fn ($r) => $r['interactive']['body']['text'] ?? $r['text']['body'] ?? null, $requests->getArrayCopy());
        $this->assertSame(['شاركنا موقعك', 'وصلنا موقعك'], $bodies);
        $this->assertSame(24.1, $this->storedLocation()['latitude']);
    }
}

<?php

namespace Tests\Feature\Salla;

use App\Models\Chat;
use App\Models\Contact;
use App\Models\SallaAutomationRun;
use App\Models\SallaConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** الموظف يفتح طلبات سارة من محادثتها. */
class SallaOrdersTest extends SallaTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->connect();
        $this->wrote($this->contact);
    }

    private function wrote(Contact $contact): void
    {
        Chat::create(['uuid' => (string) Str::uuid(), 'organization_id' => $contact->organization_id, 'contact_id' => $contact->id, 'type' => 'inbound', 'wam_id' => 'wamid.' . Str::random(8),
            'metadata' => json_encode(['type' => 'text', 'text' => ['body' => 'طلبي فين؟']]), 'status' => 'delivered', 'created_at' => now()]);
    }

    private function orders(?Contact $contact = null, $user = null)
    {
        return $this->as($user ?? $this->owner)->getJson('/chats/' . ($contact ?? $this->contact)->uuid . '/salla/orders');
    }

    private function details(int $order)
    {
        return $this->as($this->owner)->getJson("/chats/{$this->contact->uuid}/salla/orders/{$order}");
    }

    public function test_the_customer_orders_are_listed(): void
    {
        $this->orders()->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['state' => 'ok', 'orders' => [[
            'id' => self::ORDER,
            'reference' => '308126728',
            'status' => 'بإنتظار المراجعة',
            'slug' => 'under_review',
            'date' => '2026-12-24T08:59:00+00:00',
            'total' => ['amount' => 350, 'currency' => 'SAR'],
            'items' => [['name' => 'عباية سوداء', 'quantity' => 1], ['name' => 'طرحة', 'quantity' => 2]],
            'url' => 'https://s.salla.sa/orders/order/kDXv9',
        ]]]);
        parse_str(parse_url($this->sallaCalls('GET', '/orders?')[0]->url(), PHP_URL_QUERY), $query);
        $this->assertSame(['10', 'created_at-desc'], [$query['per_page'], $query['sort_by']]);
    }

    /** البحث في سلة بجزء من الرقم: صاحب الرقم نفسه فقط. */
    public function test_only_the_exact_phone_matches(): void
    {
        $this->customers = [$this->customer(['id' => 1, 'mobile' => 500000011]), $this->customer(['id' => 2, 'mobile' => 500000001, 'mobile_code' => '+20'])];
        $this->orders()->assertExactJson(['state' => 'not_found']);
        $this->assertSame([], $this->sallaCalls('GET', '/orders?'));

        $this->customers[] = $this->customer();
        $this->orders()->assertJsonCount(1, 'orders');

        // حسابان بالرقم نفسه: طلباتهما معاً، الأحدث أولاً.
        $this->customers[] = $this->customer(['id' => 7]);
        $this->orders[55] = $this->order('delivered', ['id' => 55, 'reference_id' => 55, 'customer' => $this->customer(['id' => 7]), 'date' => ['date' => '2026-12-24 11:59:30', 'timezone' => 'Asia/Riyadh']]);
        $this->assertSame(['55', '308126728'], array_column($this->orders()->json('orders'), 'reference'));
    }

    public function test_a_customer_with_no_orders(): void
    {
        $this->orders = [];
        $this->orders()->assertExactJson(['state' => 'ok', 'orders' => []]);
    }

    public function test_the_tracking_link_is_read_when_the_order_is_opened(): void
    {
        $this->shipments = [
            ['id' => 1, 'order_id' => self::ORDER, 'courier_name' => 'سمسا', 'tracking_link' => 'https://track.example/1', 'tracking_number' => 'T1'],
            ['id' => 2, 'order_id' => self::ORDER, 'courier_name' => 'أرامكس', 'tracking_link' => '0', 'tracking_number' => null],
        ];
        $this->details(self::ORDER)->assertExactJson(['state' => 'ok', 'shipments' => [
            ['id' => 1, 'courier' => 'سمسا', 'number' => 'T1', 'url' => 'https://track.example/1'],
            ['id' => 2, 'courier' => 'أرامكس', 'number' => null, 'url' => null],
        ]]);
    }

    public function test_an_order_of_another_customer_is_not_shown(): void
    {
        $this->orders[9] = $this->order('shipped', ['id' => 9, 'customer' => $this->customer(['id' => 3, 'mobile' => 511111111])]);
        $this->shipments = [['id' => 1, 'order_id' => 9, 'tracking_link' => 'https://track.example/1']];

        $this->details(9)->assertExactJson(['state' => 'not_found']);
        $this->details(12345)->assertExactJson(['state' => 'not_found']);
        $this->assertSame([], $this->sallaCalls('GET', '/shipments'));
    }

    public function test_salla_failures_have_their_state(): void
    {
        foreach ([[fn () => Http::response('', 503), 'down'], [fn () => throw new ConnectionException('x'), 'down'], [fn () => Http::response([], 429), 'busy'], [fn () => Http::response([], 403), 'missing_scope']] as [$answer, $state]) {
            $this->override = $answer;
            $this->orders()->assertOk()->assertExactJson(['state' => $state]);
        }
        $this->override = null;
        SallaConnection::query()->update(['status' => 'uninstalled']);
        $this->orders()->assertExactJson(['state' => 'reconnect']);
    }

    public function test_who_may_open_the_orders(): void
    {
        // جهة اتصال لم تكتب لنا: أي موظف يستطيع إضافة أي رقم.
        $silent = Contact::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'first_name' => 'هدى', 'phone' => '+966511112222', 'created_by' => $this->owner->id]);
        $this->orders($silent)->assertExactJson(['state' => 'no_message']);

        // وصلتها رسالة من قواعد سلة ولم ترد بعد: الرقم من سلة نفسها.
        $run = SallaAutomationRun::create(['organization_id' => $this->organization->id, 'connection_id' => 1, 'kind' => 'shipped', 'object_id' => 1, 'phone_e164' => '+966511112222', 'status' => 'sent', 'sent_at' => now()]);
        $this->orders($silent)->assertExactJson(['state' => 'not_found']);

        // الموظف غيّر الرقم بعدها: الإذن للرقم لا لجهة الاتصال.
        $silent->update(['phone' => '+966533334444']);
        $this->orders($silent)->assertExactJson(['state' => 'no_message']);

        // «طلب جديد» ذهبت لصاحب المتجر لا لعميل.
        $run->update(['phone_e164' => '+966533334444', 'kind' => 'new_order']);
        $this->orders($silent)->assertExactJson(['state' => 'no_message']);

        $this->contact->update(['channel' => 'webchat']);
        $this->orders()->assertExactJson(['state' => 'unsupported_channel']);
    }

    public function test_other_organizations_and_closed_addons_get_nothing(): void
    {
        $other = $this->otherOrganization();
        $foreign = Contact::create(['uuid' => (string) Str::uuid(), 'organization_id' => $other->id, 'first_name' => 'x', 'phone' => '+966500000001', 'created_by' => $this->owner->id]);
        $this->orders($foreign)->assertNotFound();
        $this->assertSame([], $this->salla);

        $this->planAddons([]);
        $this->orders()->assertNotFound();
    }

    /** موظف يرى المحادثات المسندة له وحدها. */
    public function test_an_agent_without_the_conversation_is_refused(): void
    {
        $agent = $this->member('agent');
        $this->setMetadata(['tickets' => ['active' => true, 'allow_agents_to_view_all_chats' => false]]);
        \App\Models\ChatTicket::create(['contact_id' => $this->contact->id, 'assigned_to' => $this->owner->id, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

        $this->orders(null, $agent)->assertForbidden();
        $this->assertSame([], $this->salla);
    }

    public function test_the_chat_page_knows_whether_a_store_is_linked(): void
    {
        $linked = fn () => $this->as($this->owner)->get('/chats/' . $this->contact->uuid);
        $linked()->assertInertia(fn (Assert $page) => $page->where('salla.connected', true));
        SallaConnection::query()->update(['organization_id' => null]);
        $linked()->assertInertia(fn (Assert $page) => $page->where('salla.connected', false));
    }
}

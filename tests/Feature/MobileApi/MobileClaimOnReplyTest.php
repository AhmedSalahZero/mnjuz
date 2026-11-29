<?php

namespace Tests\Feature\MobileApi;

use App\Events\ConversationAssigneeChanged;
use App\Events\NewChatEvent;
use App\Jobs\SendMediaJob;
use App\Jobs\SendTextMessageJob;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use App\Models\ChatTicket;
use App\Models\Contact;
use App\Models\Template;
use App\Models\User;
use App\Services\Chat\ReplyGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * «أول من يرد يستلم المحادثة» من تطبيق الجوال.
 *
 * التطبيق يرسل من أبواب غير صندوق الويب — بالرقم مباشرة إلى واتساب، وبمعرّف
 * جهة الاتصال، والقطع، والقوالب، والموقع — وكلها تستلم المحادثة أو تُرفض كما
 * في الويب. والنسخ القديمة من التطبيق لا تعرف القفل: يرفضها الخادم برسالة
 * تعرضها كما تعرض أي خطأ (statusCode + message)، ومعها code لمن يعرفه.
 */
class MobileClaimOnReplyTest extends MobileChannelsTestCase
{
    private const PHONE = '+966500000123';

    private Contact $contact;
    private User $sara;
    private User $khalil;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $graphRequests = [];

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        // ما يذهب إلى واتساب مباشرة (القالب والموقع): Graph بديل يردّ بنجاح ويحفظ الطلب.
        $stack = HandlerStack::create(fn () => \GuzzleHttp\Promise\Create::promiseFor(
            new Response(200, [], json_encode(['messages' => [['id' => 'wamid.' . Str::random(12)]]]))
        ));
        $stack->push(Middleware::history($this->graphRequests));
        $this->app->bind(Client::class, fn () => new Client(['handler' => $stack]));
        Event::fake([NewChatEvent::class, ConversationAssigneeChanged::class]);
        Storage::fake('local');

        $this->connectWhatsapp();
        $this->contact = $this->whatsappContact(['phone' => self::PHONE]);
        $this->message($this->contact, ['created_at' => now()->subMinutes(5)]);
        Contact::where('id', $this->contact->id)->update(['last_inbound_chat_created_at' => now()->subMinutes(5)]);
        $this->ticket($this->contact);

        $this->ticketSettings(['assignment_mode' => 'shared', 'claim_on_reply' => true]);

        $this->sara = $this->named($this->agent(), 'سارة', 'أحمد');
        $this->khalil = $this->named($this->agent(), 'خليل', 'منصور');
    }

    private function named(User $user, string $first, string $last): User
    {
        $user->forceFill(['first_name' => $first, 'last_name' => $last])->save();

        return $user;
    }

    private function assignee(): ?int
    {
        $id = ChatTicket::where('contact_id', $this->contact->id)->where('is_latest', true)->value('assigned_to');

        return $id !== null ? (int) $id : null;
    }

    private function template(): Template
    {
        return Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '9001',
            'name' => 'welcome',
            'category' => 'MARKETING',
            'language' => 'ar',
            'status' => 'APPROVED',
            'metadata' => json_encode(['components' => [['type' => 'BODY', 'text' => 'أهلاً']]]),
            'created_by' => $this->owner->id,
        ]);
    }

    /** @return array<string, array{0: string}> */
    public static function mobileSends(): array
    {
        return [
            'text by phone' => ['text-phone'],
            'text by contact uuid' => ['text-uuid'],
            'file' => ['file'],
            'chunk' => ['chunk'],
            'template' => ['template'],
            'location request' => ['request-location'],
            'location' => ['send-location'],
        ];
    }

    private function send(string $kind, User $user): TestResponse
    {
        $this->actAs($user);
        $json = ['Accept' => 'application/json'];

        return match ($kind) {
            'text-phone' => $this->postJson('/api/v1/send-msg', ['phone' => self::PHONE, 'type' => 'text', 'message' => 'مرحباً']),
            'text-uuid' => $this->postJson('/api/v1/send-msg', ['contact_uuid' => (string) $this->contact->uuid, 'type' => 'text', 'message' => 'مرحباً']),
            'file' => $this->post('/api/v1/send-msg', ['phone' => self::PHONE, 'file' => UploadedFile::fake()->create('invoice.pdf', 20, 'application/pdf')], $json),
            'chunk' => $this->post('/api/v1/chats/upload/chunk', [
                'phone' => self::PHONE, 'upload_id' => Str::random(12), 'index' => 0, 'total' => 1,
                'chunk' => UploadedFile::fake()->create('part0', 20), 'file_name' => 'invoice.pdf',
            ], $json),
            'template' => $this->postJson('/api/v1/send-template', ['phone' => self::PHONE, 'template_uuid' => (string) $this->template()->uuid]),
            'request-location' => $this->postJson('/api/v1/request-location', ['uuid' => (string) $this->contact->uuid, 'body' => 'شاركنا موقعك']),
            'send-location' => $this->postJson('/api/v1/send-location', ['uuid' => (string) $this->contact->uuid, 'latitude' => 24.7, 'longitude' => 46.6]),
        };
    }

    private function nothingQueued(): void
    {
        Bus::assertNotDispatched(SendTextMessageJob::class);
        Bus::assertNotDispatched(SendMediaJob::class);
        $this->assertSame([], $this->graphRequests, 'something reached WhatsApp');
    }

    /** @dataProvider mobileSends */
    public function test_every_way_of_replying_from_the_app_takes_the_conversation(string $kind): void
    {
        $response = $this->send($kind, $this->sara);

        $this->assertLessThan(400, $response->status(), $kind . ': ' . $response->getContent());
        $this->assertSame($this->sara->id, $this->assignee(), "{$kind} did not take the conversation");
    }

    /** @dataProvider mobileSends */
    public function test_every_way_of_replying_from_the_app_is_refused_when_someone_else_has_it(string $kind): void
    {
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->khalil->id]);
        $this->graphRequests = [];

        $response = $this->send($kind, $this->sara);

        $response->assertStatus(409)
            ->assertJsonPath('statusCode', 409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', ReplyGuard::ASSIGNED_TO_OTHER)
            ->assertJsonPath('assignee.id', $this->khalil->id);
        $this->assertStringContainsString('خليل', (string) $response->json('message'));
        $this->nothingQueued();
        $this->assertSame($this->khalil->id, $this->assignee());
    }

    public function test_the_api_key_endpoint_has_no_employee_behind_it_and_is_never_refused(): void
    {
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->khalil->id]);

        // /api/send بمفتاح المنشأة: نظامٌ لا موظّف — يمرّ كما كان ولا يستلم.
        $this->assertNull(app(ReplyGuard::class)->check($this->contact, null));
        $this->assertSame($this->khalil->id, $this->assignee());
    }

    // ───────────────────── الإسناد من التطبيق ─────────────────────

    public function test_an_agent_cannot_take_a_colleagues_conversation_from_the_app(): void
    {
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->khalil->id]);
        $this->actAs($this->sara);

        $this->postJson('/api/v1/assign-ticket', ['contact_id' => $this->contact->id, 'user_id' => $this->sara->id])
            ->assertStatus(409)
            ->assertJsonPath('statusCode', 409)
            ->assertJsonPath('code', ReplyGuard::ASSIGNED_TO_OTHER);

        $this->assertSame($this->khalil->id, $this->assignee());
    }

    public function test_an_agent_hands_his_own_conversation_to_a_colleague_from_the_app(): void
    {
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->sara->id]);
        $this->actAs($this->sara);

        $this->postJson('/api/v1/assign-ticket', ['contact_id' => $this->contact->id, 'user_id' => $this->khalil->id])->assertOk();

        $this->assertSame($this->khalil->id, $this->assignee());
    }

    public function test_the_owner_reassigns_from_the_app(): void
    {
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->khalil->id]);

        $this->postJson('/api/v1/assign-ticket', ['contact_id' => $this->contact->id, 'user_id' => $this->sara->id])->assertOk();

        $this->assertSame($this->sara->id, $this->assignee());
    }

    // ───────────────────── ما يعرفه التطبيق ─────────────────────

    public function test_the_contact_detail_tells_the_app_whether_this_employee_may_reply(): void
    {
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->khalil->id]);

        $this->actAs($this->sara);
        $state = $this->getJson('/api/v1/contacts/' . $this->contact->id)->assertOk()->json('data.reply_state');
        $this->assertTrue($state['claim_on_reply']);
        $this->assertSame($this->khalil->id, $state['assigned_to']);
        $this->assertSame('خليل منصور', $state['assigned_to_name']);
        $this->assertFalse($state['can_send']);
        $this->assertSame(ReplyGuard::ASSIGNED_TO_OTHER, $state['blocked_code']);

        $this->actAs($this->khalil);
        $mine = $this->getJson('/api/v1/contacts/' . $this->contact->id)->assertOk()->json('data.reply_state');
        $this->assertTrue($mine['can_send']);
        $this->assertNull($mine['blocked_code']);
    }

    public function test_with_the_option_off_the_app_sends_as_before(): void
    {
        $this->ticketSettings(['assignment_mode' => 'shared']);
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->khalil->id]);

        $this->send('text-phone', $this->sara)->assertOk();

        $this->assertSame($this->khalil->id, $this->assignee());
        $state = $this->getJson('/api/v1/contacts/' . $this->contact->id)->assertOk()->json('data.reply_state');
        $this->assertFalse($state['claim_on_reply']);
        $this->assertTrue($state['can_send']);
    }
}

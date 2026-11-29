<?php

namespace Tests\Feature\MobileApi;

use App\Events\ConversationAssigneeChanged;
use App\Events\ConversationReplyLockChanged;
use App\Events\NewChatEvent;
use App\Jobs\SendMediaJob;
use App\Jobs\SendTextMessageJob;
use App\Models\ChatTicket;
use App\Models\Contact;
use App\Models\Template;
use App\Models\User;
use App\Services\Chat\ReplyGuard;
use App\Services\Chat\ReplyLock;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * «منع ردّين في الوقت نفسه» من تطبيق الجوال: الحجز وفكّه، والرفض بشكل
 * التطبيق (statusCode + code)، وحالة الحجز في تفاصيل جهة الاتصال.
 *
 * النسخ القديمة من التطبيق لا تحجز: لا تعرف النقطة. لكن إرسالها يُرفض ما دام
 * زميل يكتب على الويب — برسالة تعرضها كما تعرض أي خطأ.
 */
class MobileReplyLockTest extends MobileChannelsTestCase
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
        Event::fake([NewChatEvent::class, ConversationAssigneeChanged::class, ConversationReplyLockChanged::class]);
        Storage::fake('local');
        Cache::flush();

        $this->connectWhatsapp();
        $this->contact = $this->whatsappContact(['phone' => self::PHONE]);
        $this->message($this->contact, ['created_at' => now()->subMinutes(5)]);
        Contact::where('id', $this->contact->id)->update(['last_inbound_chat_created_at' => now()->subMinutes(5)]);
        $this->ticket($this->contact);

        $this->ticketSettings(['assignment_mode' => 'shared']);
        $this->replyLock(true);

        $this->sara = $this->named($this->agent(), 'سارة', 'أحمد');
        $this->khalil = $this->named($this->agent(), 'خليل', 'منصور');
    }

    private function replyLock(bool $on): void
    {
        $metadata = json_decode((string) $this->organization->fresh()->metadata, true) ?: [];
        $metadata['chat']['reply_lock'] = $on;
        $this->organization->update(['metadata' => json_encode($metadata)]);
    }

    private function named(User $user, string $first, string $last): User
    {
        $user->forceFill(['first_name' => $first, 'last_name' => $last])->save();

        return $user;
    }

    private function holderId(): ?int
    {
        return app(ReplyLock::class)->holder($this->organization->id, $this->contact->id)['user_id'] ?? null;
    }

    private function typing(User $user, string|int|null $contact = null): TestResponse
    {
        $this->actAs($user);

        return $this->postJson('/api/v1/chats/' . ($contact ?? $this->contact->id) . '/reply-lock');
    }

    /** تجديد الحجز من التطبيق له عدّاده: لا يأكل من حدّ «تجربة إرسال الإيميل» (5 في الدقيقة). */
    public function test_typing_pings_do_not_use_up_other_routes_limits(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->typing($this->owner)->assertOk();
        }

        $this->actAs($this->owner);
        $response = $this->postJson('/api/v1/settings/channels/email/test', []);

        $this->assertNotSame(429, $response->status(), 'the email test was throttled by typing pings');

        // وحدّ الحجز نفسه باقٍ.
        foreach (['POST', 'DELETE'] as $method) {
            $route = \Illuminate\Support\Facades\Route::getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/chats/' . $this->contact->id . '/reply-lock', $method));
            $this->assertContains('throttle:120,1,reply-lock', $route->gatherMiddleware(), $method);
        }
    }

    public function test_the_app_holds_and_releases_by_id_or_uuid(): void
    {
        $this->typing($this->sara)->assertOk()
            ->assertJsonPath('statusCode', 200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.acquired', true)
            ->assertJsonPath('data.lock.user_id', $this->sara->id)
            ->assertJsonPath('data.lock.name', 'سارة أحمد')
            ->assertJsonPath('data.ttl_seconds', ReplyLock::TTL_SECONDS)
            ->assertJsonPath('data.ping_seconds', ReplyLock::PING_SECONDS);

        $this->typing($this->khalil, (string) $this->contact->uuid)->assertStatus(409)
            ->assertJsonPath('statusCode', 409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', ReplyGuard::REPLY_LOCKED)
            ->assertJsonPath('replying.id', $this->sara->id);

        $this->actAs($this->sara);
        $this->deleteJson('/api/v1/chats/' . $this->contact->uuid . '/reply-lock')->assertOk()->assertJsonPath('statusCode', 200);
        $this->assertNull($this->holderId());
    }

    public function test_only_the_holder_releases_from_the_app(): void
    {
        $this->typing($this->sara)->assertOk();

        $this->actAs($this->khalil);
        $this->deleteJson('/api/v1/chats/' . $this->contact->id . '/reply-lock')->assertOk();

        $this->assertSame($this->sara->id, $this->holderId());
    }

    // ───────────────────── كل أبواب الإرسال من التطبيق ─────────────────────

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
            'text-phone' => $this->postJson('/api/v1/send-msg', ['phone' => self::PHONE, 'type' => 'text', 'message' => 'رد مكرر']),
            'text-uuid' => $this->postJson('/api/v1/send-msg', ['contact_uuid' => (string) $this->contact->uuid, 'type' => 'text', 'message' => 'رد مكرر']),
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

    /** @dataProvider mobileSends */
    public function test_every_way_of_replying_from_the_app_is_refused_while_a_colleague_types(string $kind): void
    {
        $this->typing($this->sara)->assertOk();
        $this->graphRequests = [];

        $response = $this->send($kind, $this->khalil);

        $response->assertStatus(409)
            ->assertJsonPath('statusCode', 409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', ReplyGuard::REPLY_LOCKED)
            ->assertJsonPath('replying.id', $this->sara->id);
        $this->assertStringContainsString('سارة', (string) $response->json('message'));
        Bus::assertNotDispatched(SendTextMessageJob::class);
        Bus::assertNotDispatched(SendMediaJob::class);
        $this->assertSame([], $this->graphRequests, 'something reached WhatsApp');
    }

    /** @dataProvider mobileSends */
    public function test_every_way_of_replying_from_the_app_goes_out_when_nobody_types(string $kind): void
    {
        $response = $this->send($kind, $this->khalil);

        $this->assertLessThan(400, $response->status(), $kind . ': ' . $response->getContent());
    }

    public function test_the_holder_sends_from_the_app_and_the_lock_is_released(): void
    {
        $this->typing($this->sara)->assertOk();

        $this->postJson('/api/v1/send-msg', ['phone' => self::PHONE, 'type' => 'text', 'message' => 'أهلاً'])->assertOk();

        $this->assertNull($this->holderId());
    }

    public function test_the_api_key_endpoint_has_no_employee_behind_it_and_is_never_refused(): void
    {
        $this->typing($this->sara)->assertOk();

        $this->assertNull(app(ReplyGuard::class)->check($this->contact, null));
    }

    // ───────────────────── الحدود ─────────────────────

    public function test_a_contact_of_another_organization_is_not_found(): void
    {
        $this->typing($this->sara, 999999)->assertNotFound()->assertJsonPath('statusCode', 404);

        $this->actAs($this->sara);
        $this->deleteJson('/api/v1/chats/999999/reply-lock')->assertNotFound()->assertJsonPath('statusCode', 404);
    }

    /** قيود الموظّف على الخادم (MOBILE_AGENT_RESTRICTIONS): ما لا يراه لا يحجزه. */
    public function test_with_agent_restrictions_an_agent_cannot_lock_what_he_cannot_see(): void
    {
        config(['chat.mobile_agent_restrictions' => true]);
        $this->ticketSettings(['assignment_mode' => 'manual', 'allow_agents_to_view_all_chats' => false]);
        $this->replyLock(true);
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->sara->id]);

        $this->typing($this->khalil)->assertForbidden()->assertJsonPath('statusCode', 403);
        $this->assertNull($this->holderId());

        $this->typing($this->sara)->assertOk()->assertJsonPath('data.acquired', true);
    }

    public function test_with_claim_on_reply_a_colleagues_conversation_cannot_be_locked_from_the_app(): void
    {
        $this->ticketSettings(['assignment_mode' => 'shared', 'claim_on_reply' => true]);
        $this->replyLock(true);
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->sara->id]);

        $this->typing($this->khalil)->assertStatus(409)
            ->assertJsonPath('statusCode', 409)
            ->assertJsonPath('code', ReplyGuard::ASSIGNED_TO_OTHER);
        $this->assertNull($this->holderId());
    }

    // ───────────────────── ما يعرفه التطبيق ─────────────────────

    public function test_the_contact_detail_tells_the_app_who_is_replying(): void
    {
        $this->typing($this->sara)->assertOk();

        $this->actAs($this->khalil);
        $state = $this->getJson('/api/v1/contacts/' . $this->contact->id)->assertOk()->json('data.reply_state');

        $this->assertTrue($state['reply_lock_enabled']);
        $this->assertSame($this->sara->id, $state['reply_lock']['user_id']);
        $this->assertSame('سارة أحمد', $state['reply_lock']['name']);
        $this->assertIsInt($state['reply_lock']['expires_at']);
        $this->assertIsInt($state['server_time']);
        $this->assertSame(ReplyLock::PING_SECONDS, $state['reply_lock_ping_seconds']);
    }

    public function test_with_the_option_off_the_app_is_told_so(): void
    {
        $this->replyLock(false);

        $this->typing($this->sara)->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.acquired', false);
        $this->assertNull($this->holderId());

        $this->actAs($this->khalil);
        $state = $this->getJson('/api/v1/contacts/' . $this->contact->id)->assertOk()->json('data.reply_state');
        $this->assertFalse($state['reply_lock_enabled']);
        $this->assertNull($state['reply_lock']);
    }
}

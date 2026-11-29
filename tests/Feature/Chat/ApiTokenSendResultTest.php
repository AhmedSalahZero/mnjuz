<?php

namespace Tests\Feature\Chat;

use App\Jobs\SendTextMessageJob;
use App\Models\Chat;
use App\Models\OrganizationApiKey;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;

/**
 * رد /api/send (نص) و /api/send/media (ملف) بالـ token.
 *
 * - success و message يقولان هل قبلت Meta الرسالة. كان success=true دائماً.
 * - الـ HTTP 200 و statusCode و data كما كانت، فمن يقرأ data.success اليوم لا يتغير عليه شيء.
 * - النص الذي يُرسل في الخلفية (tempMessageId في الطلب) يبقى success=true كما كان.
 */
class ApiTokenSendResultTest extends FlowBuilderTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = 'tok-' . Str::random(24);
        OrganizationApiKey::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'token' => $this->token]);

        // العميل كتب الآن، فنافذة الـ 24 ساعة مفتوحة.
        $this->contact->forceFill(['last_inbound_chat_created_at' => now()])->save();
    }

    private function sendText(array $extra = []): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
            ->postJson('/api/send', ['phone' => $this->contact->phone, 'message' => 'طلبك في الطريق'] + $extra);
    }

    private function sendMedia(string $url = 'https://files.example.test/invoice.pdf'): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
            ->postJson('/api/send/media', [
                'phone' => $this->contact->phone,
                'media_type' => 'document',
                'media_url' => $url,
                'caption' => 'فاتورتك',
                'file_name' => 'invoice.pdf',
            ]);
    }

    /** Meta ترفض وترسل نصاً موجهاً للمستخدم (error_user_msg). */
    private function fakeMetaRefusalWithUserMessage(): void
    {
        $this->graphRequests = [];
        $stack = HandlerStack::create(fn () => Create::promiseFor(new Response(400, [], json_encode(['error' => [
            'message' => '(#131026) Message undeliverable',
            'error_user_msg' => 'This number is not on WhatsApp.',
            'code' => 131026,
        ]]))));
        $stack->push(Middleware::history($this->graphRequests));
        $this->app->bind(Client::class, fn () => new Client(['handler' => $stack]));
    }

    /**
     * ما يجعل Meta لا تقبل الرسالة، وسببه كما يصل في الرد.
     *
     * @return array<string, array{0: string|int, 1: string}>
     */
    public static function failures(): array
    {
        return [
            'Meta rejects the message' => [131026, '(#131026) Something went wrong'],
            'network failure' => ['connect', 'cURL error 28: timed out'],
        ];
    }

    // ------------------------------------------------- /api/send

    public function test_a_text_whatsapp_accepts_is_reported_as_sent(): void
    {
        $this->sendText()
            ->assertOk()
            ->assertJsonPath('statusCode', 200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', null)
            ->assertJsonPath('data.success', true);

        $this->assertSame(['طلبك في الطريق'], $this->sentBodies());
        $this->assertTrue(Chat::where('contact_id', $this->contact->id)->where('type', 'outbound')->exists());
    }

    /** @dataProvider failures */
    public function test_a_text_whatsapp_did_not_accept_is_reported_as_not_sent(string|int $failure, string $reason): void
    {
        $this->fakeGraphSequence([$failure]);

        $this->sendText()
            ->assertOk()
            ->assertJsonPath('statusCode', 200)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', $reason)
            ->assertJsonPath('data.success', false);

        $this->assertCount(1, $this->sentMessages(), 'the send was attempted');
    }

    public function test_the_text_response_uses_metas_message_for_the_user(): void
    {
        $this->fakeMetaRefusalWithUserMessage();

        $this->sendText()
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'This number is not on WhatsApp.');
    }

    /** يُرسل في الخلفية لاحقاً، فلا رد من Meta بعد: الرد كما كان. */
    public function test_a_queued_text_is_still_reported_as_queued(): void
    {
        Queue::fake();

        $this->sendText(['tempMessageId' => 'tmp-1'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', __('Message queued for sending.'))
            ->assertJsonPath('data.queued', true)
            ->assertJsonPath('data.contact_uuid', (string) $this->contact->uuid);

        Queue::assertPushed(SendTextMessageJob::class);
        $this->assertSame([], $this->sentMessages());
    }

    // ------------------------------------------------- /api/send/media

    public function test_a_file_whatsapp_accepts_is_reported_as_sent_with_the_same_body_as_before(): void
    {
        // بعد النجاح يقرأ الكود نوع الملف وحجمه من الرابط: ملف محلي بلا شبكة.
        Http::fake(['*' => Http::response('', 200, ['Content-Type' => 'application/pdf'])]);
        $file = tempnam(sys_get_temp_dir(), 'inv');
        file_put_contents($file, '%PDF-1.4 test');

        try {
            $this->sendMedia($file)
                ->assertOk()
                ->assertJsonPath('statusCode', 200)
                ->assertJsonPath('success', true)
                ->assertJsonMissingPath('message')
                ->assertJsonPath('data.success', true);
        } finally {
            @unlink($file);
        }

        $this->assertSame('document', $this->sentMessages()[0]['type']);
        $this->assertTrue(Chat::where('contact_id', $this->contact->id)->where('type', 'outbound')->exists());
    }

    /** @dataProvider failures */
    public function test_a_file_whatsapp_did_not_accept_is_reported_as_not_sent(string|int $failure, string $reason): void
    {
        $this->fakeGraphSequence([$failure]);

        $this->sendMedia()
            ->assertOk()
            ->assertJsonPath('statusCode', 200)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', $reason)
            ->assertJsonPath('data.success', false);

        $this->assertCount(1, $this->sentMessages(), 'the send was attempted');
    }

    public function test_the_file_response_uses_metas_message_for_the_user(): void
    {
        $this->fakeMetaRefusalWithUserMessage();

        $this->sendMedia()
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'This number is not on WhatsApp.');
    }
}

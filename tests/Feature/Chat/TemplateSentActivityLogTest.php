<?php

namespace Tests\Feature\Chat;

use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\OrganizationApiKey;
use App\Models\Subscription;
use App\Models\Template;
use App\Services\ActivityLogger;
use App\Support\RequestLookupCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;

/**
 * «أرسل قالباً إلى …» في سجل النشاط يُكتب للقالب الذي خرج فعلاً فقط.
 *
 * كان يُكتب بعد كل محاولة، فيرى المالك في السجل قالباً «أُرسل» رفضته Meta
 * أو لم يصل إليها أصلاً. المساران المتزامنان: المحادثة في الويب، و
 * /api/send/template بالـ token. ومعه ما يراه الموظف حين لا يخرج القالب.
 */
class TemplateSentActivityLogTest extends FlowBuilderTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // سجل النشاط ميزة في الباقة: بدونها لا يُكتب شيء فلا يثبت الاختبار شيئاً.
        $plan = Subscription::where('organization_id', $this->organization->id)->first()->plan;
        $plan->update(['metadata' => json_encode(json_decode($plan->metadata, true) + ['activity_log' => true])]);
        Cache::flush();
        RequestLookupCache::forget('subscription:');
    }

    private function template(): Template
    {
        return Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '123',
            'name' => 'order_update',
            'category' => 'UTILITY',
            'language' => 'ar',
            'metadata' => json_encode(['components' => [['type' => 'BODY', 'text' => 'تم شحن طلبك']]]),
            'status' => 'APPROVED',
            'created_by' => $this->owner->id,
        ]);
    }

    private function sendFromChat(?string $contactUuid = null): TestResponse
    {
        $uuid = $contactUuid ?? (string) $this->contact->uuid;

        return $this->actingAs($this->owner, 'user')
            ->withSession(['current_organization' => $this->organization->id])
            ->from('/chats/' . $uuid)
            ->post('/chat/' . $uuid . '/send/template', [
                'template' => (string) $this->template()->uuid,
                'header' => ['format' => null, 'parameters' => []],
                'body' => ['text' => 'تم شحن طلبك', 'parameters' => []],
                'footer' => ['text' => null],
                'buttons' => [],
            ]);
    }

    private function sendWithToken(): TestResponse
    {
        $token = 'tok-' . Str::random(24);
        OrganizationApiKey::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'token' => $token]);

        return $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/send/template', [
                'phone' => $this->contact->phone,
                'template' => ['name' => 'order_update', 'language' => ['code' => 'ar']],
            ]);
    }

    /** @return \Illuminate\Support\Collection<int, ActivityLog> */
    private function templateSentLogs()
    {
        return ActivityLog::where('organization_id', $this->organization->id)
            ->where('event', ActivityLogger::TEMPLATE_SENT)
            ->get();
    }

    /**
     * ما يجعل الإرسال يفشل قبل أن يخرج القالب أو عنده.
     *
     * @return array<string, array{0: string|int}>
     */
    public static function failures(): array
    {
        return [
            'Meta rejects the template' => [132001],
            'network failure' => ['connect'],
        ];
    }

    public function test_a_template_sent_from_the_chat_is_logged(): void
    {
        $this->sendFromChat()->assertSessionHas('status.type', 'success');

        $logs = $this->templateSentLogs();
        $this->assertCount(1, $logs);
        $this->assertSame($this->contact->id, (int) $logs->first()->subject_id);
        $this->assertSame('order_update', $logs->first()->properties['template'] ?? null);
    }

    /** @dataProvider failures */
    public function test_a_template_that_did_not_go_out_from_the_chat_is_not_logged(string|int $failure): void
    {
        $this->fakeGraphSequence([$failure]);

        $this->sendFromChat();

        $this->assertCount(1, $this->graphRequests, 'the send was attempted');
        $this->assertCount(0, $this->templateSentLogs());
    }

    /** ما يراه الموظف حين ترفض Meta القالب: كما كان. */
    public function test_the_chat_still_shows_metas_refusal(): void
    {
        $this->fakeGraphSequence([132001]);

        $this->sendFromChat()
            ->assertSessionHas('status.type', 'error')
            ->assertSessionHas('status.message', '(#132001) Something went wrong');
    }

    /** الجهة من منشأة أخرى: لا إرسال ولا سطر في السجل. */
    public function test_a_template_to_a_contact_outside_the_organization_is_not_logged(): void
    {
        // صاحب منشأتين اختار «أ» من /select-organization؛ تبويب قديم لمحادثة في «ب».
        $other = $this->makeOrganization($this->owner);
        $this->owner->forceFill(['current_web_organization_id' => $this->organization->id])->save();
        $foreign = Contact::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $other->id,
            'first_name' => 'Noura',
            'phone' => '+966511112222',
            'created_by' => $this->owner->id,
        ]);

        $this->sendFromChat((string) $foreign->uuid)->assertSessionHas('status.type', 'error');

        $this->assertSame([], $this->sentMessages());
        $this->assertCount(0, $this->templateSentLogs());
    }

    /**
     * انقطاع الشبكة: ردّ واتساب بلا message (السبب في data.error.message)،
     * وكانت الصفحة تقرأ message فتسقط بـ500 بدل أن تقول للموظف ما حدث.
     */
    public function test_a_network_failure_from_the_chat_shows_the_reason_instead_of_an_error_page(): void
    {
        $this->fakeGraphSequence(['connect']);

        $this->sendFromChat()
            ->assertRedirect('/chats/' . $this->contact->uuid)
            ->assertSessionHas('status.type', 'error')
            ->assertSessionHas('status.message', 'cURL error 28: timed out');
    }

    /** نصّ Meta الموجّه للمستخدم (error_user_msg) يبقى المعروض حين يصل. */
    public function test_metas_message_for_the_user_is_shown_when_it_sends_one(): void
    {
        $this->graphRequests = [];
        $stack = \GuzzleHttp\HandlerStack::create(fn () => \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(400, [], json_encode(['error' => [
            'message' => '(#132001) Template name does not exist in the translation',
            'error_user_msg' => 'القالب غير موجود بهذه اللغة.',
            'code' => 132001,
        ]]))));
        $stack->push(\GuzzleHttp\Middleware::history($this->graphRequests));
        $this->app->bind(\GuzzleHttp\Client::class, fn () => new \GuzzleHttp\Client(['handler' => $stack]));

        $this->sendFromChat()
            ->assertSessionHas('status.type', 'error')
            ->assertSessionHas('status.message', 'القالب غير موجود بهذه اللغة.');
        $this->assertCount(0, $this->templateSentLogs());
    }

    public function test_a_template_sent_with_the_api_token_is_logged(): void
    {
        $this->sendWithToken()
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', __('Template sent successfully'))
            ->assertJsonPath('data.success', true);

        $this->assertCount(1, $this->templateSentLogs());
    }

    /** @dataProvider failures */
    public function test_a_template_that_did_not_go_out_with_the_api_token_is_not_logged(string|int $failure): void
    {
        $this->fakeGraphSequence([$failure]);

        $this->sendWithToken();

        $this->assertCount(1, $this->graphRequests, 'the send was attempted');
        $this->assertCount(0, $this->templateSentLogs());
    }

    /**
     * ما يجعل Meta لا تقبل القالب، وسببه كما يصل في الرد.
     *
     * @return array<string, array{0: string|int, 1: string}>
     */
    public static function apiFailures(): array
    {
        return [
            'Meta rejects the template' => [132001, '(#132001) Something went wrong'],
            'network failure' => ['connect', 'cURL error 28: timed out'],
        ];
    }

    /**
     * الرد كان يقول «أُرسل القالب بنجاح» و success=true وإن رفضته Meta.
     * الآن يقول ما حدث. الـ HTTP 200 و data كما هما: من يقرأ data.success
     * اليوم لا يتغير عليه شيء.
     *
     * @dataProvider apiFailures
     */
    public function test_the_api_token_response_says_when_the_template_did_not_go_out(string|int $failure, string $reason): void
    {
        $this->fakeGraphSequence([$failure]);

        $this->sendWithToken()
            ->assertOk()
            ->assertJsonPath('statusCode', 200)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', $reason)
            ->assertJsonPath('data.success', false);
    }

    /** نصّ Meta الموجّه للمستخدم (error_user_msg) هو الذي يصل حين ترسله. */
    public function test_the_api_token_response_uses_metas_message_for_the_user(): void
    {
        $this->graphRequests = [];
        $stack = \GuzzleHttp\HandlerStack::create(fn () => \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(400, [], json_encode(['error' => [
            'message' => '(#132001) Template name does not exist in the translation',
            'error_user_msg' => 'Template order_update does not exist in ar.',
            'code' => 132001,
        ]]))));
        $stack->push(\GuzzleHttp\Middleware::history($this->graphRequests));
        $this->app->bind(\GuzzleHttp\Client::class, fn () => new \GuzzleHttp\Client(['handler' => $stack]));

        $this->sendWithToken()
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Template order_update does not exist in ar.');
    }
}

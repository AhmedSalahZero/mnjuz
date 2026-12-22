<?php

namespace Tests\Feature\Subscription;

use App\Jobs\SendMediaJob;
use App\Jobs\SendTextMessageJob;
use App\Models\Addon;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\ConversationRating;
use App\Models\OrganizationApiKey;
use App\Models\Subscription;
use App\Models\Template;
use App\Models\User;
use App\Services\ChatService;
use App\Services\Messaging\Channel;
use App\Services\Subscription\PlanChannels;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\IntelliReply\Services\AIResponseService;
use Tests\Feature\ConversationCycle\ConversationCycleTestCase;
use Tests\Support\ClosesPlanChannels;

/**
 * قناة مربوطة أقفلتها الباقة: رسائل العملاء تصل وتُحفظ، ولا يخرج منها شيء —
 * لا رد موظف ولا رد آلي ولا API. وباقي القنوات تعمل كما هي.
 */
class ChannelPlanEnforcementTest extends ConversationCycleTestCase
{
    use ClosesPlanChannels;

    /** ما خرج إلى كل القنوات. */
    private function sentCounts(): array
    {
        return [count($this->sentMessages()), count($this->deliveredTo(Channel::TELEGRAM)), count($this->deliveredTo(Channel::WEBCHAT))];
    }

    private function other(string $channel): string
    {
        return $channel === Channel::WHATSAPP ? Channel::TELEGRAM : Channel::WHATSAPP;
    }

    private function template(): Template
    {
        return Template::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'meta_id' => '91',
            'name' => 'welcome', 'category' => 'MARKETING', 'language' => 'ar', 'status' => 'APPROVED',
            'metadata' => json_encode(['name' => 'welcome', 'components' => [['type' => 'BODY', 'text' => 'مرحباً']]]),
            'created_by' => $this->owner->id,
        ])->fresh();
    }

    // ───────────────────── رد الموظف ─────────────────────

    /** @dataProvider channels */
    public function test_the_inbox_refuses_the_closed_channel_only(string $channel): void
    {
        $other = $this->other($channel);
        $this->customerWrites($channel, 'مرحبا');
        $this->customerWrites($other, 'مرحبا');
        $this->closeChannels($channel);

        $this->asOwner()->postJson('/chats', ['uuid' => $this->customer($channel)->uuid, 'message' => 'أهلاً', 'type' => 'text', 'tempMessageId' => (string) Str::uuid()])
            ->assertForbidden()
            ->assertExactJson(['success' => false, 'message' => PlanChannels::message($channel), 'code' => 'channel_not_in_plan']);
        $this->assertSame([], $this->deliveredTexts($channel));
        $this->assertSame([], $this->outbound($this->customer($channel)));

        $this->agentReplies($this->customer($other), 'تفضل');
        $this->assertSame(['تفضل'], $this->deliveredTexts($other));

        // فتحها السوبر أدمن: يعود الرد بلا إعادة ربط.
        $this->openChannels($channel);
        $this->agentReplies($this->customer($channel), 'أهلاً');
        $this->assertSame(['أهلاً'], $this->deliveredTexts($channel));
    }

    /** @dataProvider channels */
    public function test_customer_messages_keep_arriving_and_counting(string $channel): void
    {
        $this->closeChannels($channel);
        $this->customerWrites($channel, 'أول رسالة');
        $this->customerWrites($channel, 'ثاني رسالة');

        $this->assertSame(2, Chat::where('contact_id', $this->customer($channel)->id)->where('type', 'inbound')->count());
    }

    /** كل مسار يرسل رسالة يمر على فحص القناة بعد حد الرسائل. */
    public function test_every_sending_route_checks_the_channel(): void
    {
        $limited = 0;
        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'message.limit:')) {
                    $limited++;
                    $this->assertContains(str_replace('message.limit:', 'channel.plan:', $middleware), $route->gatherMiddleware(), $route->uri());
                }
            }
        }

        $this->assertSame(15, $limited);
    }

    public function test_the_web_routes_refuse_whatsapp(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $uuid = $this->customer(Channel::WHATSAPP)->uuid;
        $template = $this->template();
        $this->closeChannels(Channel::WHATSAPP);
        $before = $this->sentCounts();

        foreach ([
            "/chat/{$uuid}/request-location" => ['body' => 'شاركنا موقعك'],
            "/chat/{$uuid}/send-location" => ['latitude' => 24.7, 'longitude' => 46.6],
            "/chat/{$uuid}/send/template" => ['template' => (string) $template->uuid],
            "/chat/{$uuid}/send/auth-template" => ['template' => (string) $template->uuid],
        ] as $url => $body) {
            $this->asOwner()->postJson($url, $body)->assertForbidden()->assertJsonPath('code', 'channel_not_in_plan');
        }

        $this->asOwner()->post('/chats/upload/chunk', [
            'contact_uuid' => $uuid, 'upload_id' => 'up-1', 'index' => 0, 'total' => 1, 'file_type' => 'document',
            'chunk' => UploadedFile::fake()->create('part0', 10), 'file_name' => 'catalog.pdf',
        ], ['Accept' => 'application/json'])->assertForbidden()->assertJsonPath('code', 'channel_not_in_plan');

        $this->assertSame($before, $this->sentCounts());
    }

    /** إرسال القالب صفحة Inertia: رسالة flash والعودة للمحادثة. */
    public function test_a_template_from_the_inbox_is_refused_with_a_flash_message(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $uuid = $this->customer(Channel::WHATSAPP)->uuid;
        $this->closeChannels(Channel::WHATSAPP);

        $this->asOwner()->from('/chats/' . $uuid)
            ->post('/chat/' . $uuid . '/send/template', ['template' => (string) $this->template()->uuid], ['X-Inertia' => 'true'])
            ->assertRedirect('/chats/' . $uuid)
            ->assertSessionHas('status.message', PlanChannels::message(Channel::WHATSAPP));
    }

    public function test_the_public_api_refuses_whatsapp(): void
    {
        OrganizationApiKey::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'token' => 'plan-token']);
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $api = fn (string $url, array $body = []) => $this->withHeader('Authorization', 'Bearer plan-token')
            ->postJson($url, ['phone' => '+' . self::WHATSAPP_FROM, 'message' => 'أهلاً'] + $body);

        // تيليجرام مقفولة: الـ API واتساب، فلا يتأثر.
        $this->closeChannels(Channel::TELEGRAM);
        $api('/api/send')->assertOk();
        $before = $this->sentCounts();

        $this->closeChannels(Channel::WHATSAPP);
        foreach (['/api/send', '/api/send/template', '/api/send/media'] as $url) {
            $api($url)->assertForbidden()->assertJson(['statusCode' => 403, 'success' => false, 'code' => 'channel_not_in_plan']);
        }
        // منشأة أخرى في الطلب لا تتخطى الفحص.
        $api('/api/send', ['organization' => 999999])->assertForbidden();
        $this->assertSame($before, $this->sentCounts());
    }

    // ───────────────────── التطبيق ─────────────────────

    private function asMobile(): void
    {
        Addon::firstOrCreate(['name' => 'Mobile App'], Addon::factory()->raw(['name' => 'Mobile App', 'status' => 1, 'is_active' => 1]));
        $plan = Subscription::where('organization_id', $this->organization->id)->first()->plan;
        $metadata = json_decode($plan->metadata, true);
        $metadata['addons']['Mobile App'] = true;
        $plan->update(['metadata' => json_encode($metadata)]);
        $this->owner->forceFill(['current_mobile_organization_id' => $this->organization->id])->save();
        $this->actingAs($this->owner, 'sanctum');
    }

    public function test_the_app_refuses_each_closed_channel(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->customerWrites(Channel::TELEGRAM, 'مرحبا');
        $telegram = $this->customer(Channel::TELEGRAM)->uuid;
        $whatsapp = $this->customer(Channel::WHATSAPP)->uuid;
        $phone = '+' . self::WHATSAPP_FROM;
        $this->asMobile();
        $refused = fn (string $url, array $body) => $this->postJson('/api/v1' . $url, $body)
            ->assertForbidden()->assertJson(['statusCode' => 403, 'success' => false, 'code' => 'channel_not_in_plan']);

        $this->closeChannels(Channel::TELEGRAM);
        $refused('/send-msg', ['contact_uuid' => $telegram, 'message' => 'أهلاً', 'type' => 'text']);
        $refused('/send-location', ['uuid' => $telegram, 'latitude' => 24.7, 'longitude' => 46.6]);
        $refused('/chats/upload/chunk', ['contact_uuid' => $telegram]);
        // الرقم يسبق contact_uuid في الـ controller: الرسالة ستذهب على واتساب المفتوحة.
        $this->postJson('/api/v1/send-msg', ['phone' => $phone, 'contact_uuid' => $telegram, 'message' => 'أهلاً', 'type' => 'text'])->assertOk();
        $this->assertSame([], $this->deliveredTexts(Channel::TELEGRAM));

        $this->openChannels(Channel::TELEGRAM);
        $this->closeChannels(Channel::WHATSAPP);
        $before = count($this->sentMessages());
        $refused('/send-msg', ['phone' => $phone, 'message' => 'أهلاً', 'type' => 'text']);
        $refused('/send-msg', ['phone' => $phone, 'contact_uuid' => $telegram, 'message' => 'أهلاً', 'type' => 'text']);
        $refused('/send-msg', ['phone' => '+966511111111', 'message' => 'عميل جديد', 'type' => 'text']);
        $refused('/send-template', ['contact_uuid' => $whatsapp]);
        $refused('/send-auth-template', ['phone' => $phone]);
        $refused('/request-location', ['uuid' => $whatsapp, 'body' => 'شاركنا موقعك']);
        $refused('/chats/upload/chunk', ['phone' => $phone]);
        $this->postJson('/api/v1/send-msg', ['contact_uuid' => $telegram, 'message' => 'أهلاً', 'type' => 'text'])->assertOk();

        $this->assertCount($before, $this->sentMessages());
        $this->assertSame(['أهلاً'], $this->deliveredTexts(Channel::TELEGRAM));
    }

    /** اشتراك منتهٍ يبقى برسالة التجديد. */
    public function test_an_ended_subscription_keeps_its_own_refusal(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->closeChannels(Channel::WHATSAPP);
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => now()->subDay()]);
        OrganizationApiKey::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'token' => 'ended']);

        $response = $this->withHeader('Authorization', 'Bearer ended')->postJson('/api/send', ['phone' => '+' . self::WHATSAPP_FROM, 'message' => 'أهلاً'])->assertForbidden();

        $this->assertNotSame('channel_not_in_plan', $response->json('code'));
    }

    /** جهة منشأة أخرى لا يكشف الرد قناتها. */
    public function test_a_contact_of_another_organization_is_not_looked_up(): void
    {
        $stranger = $this->makeOrganization(User::factory()->create(['role' => 'user']));
        $contact = Contact::create(['uuid' => (string) Str::uuid(), 'organization_id' => $stranger->id, 'first_name' => 'x', 'channel' => Channel::TELEGRAM, 'channel_identifier' => '1', 'created_by' => 0]);
        $this->closeChannels(Channel::TELEGRAM);

        $response = $this->asOwner()->postJson('/chats', ['uuid' => $contact->uuid, 'message' => 'أهلاً', 'type' => 'text']);

        $this->assertNotSame('channel_not_in_plan', $response->json('code'));
        $this->assertSame([], $this->deliveredTexts(Channel::TELEGRAM));
    }

    // ───────────────────── الأتمتة ─────────────────────

    /** @dataProvider channels */
    public function test_automatic_replies_stop_on_the_closed_channel_only(string $channel): void
    {
        $other = $this->other($channel);
        $this->autoReply('السعر', 'الأسعار في الموقع');
        $this->makeFlow([$this->startNode('keywords', 'start'), $this->textNode('2', 'أهلاً من المسار')], [['1', '2']], ['channels' => self::CHANNELS]);
        $this->closeChannels($channel);

        foreach (['كم السعر؟', 'start'] as $text) {
            $this->customerWrites($channel, $text);
            $this->customerWrites($other, $text);
        }

        $this->assertSame([], $this->deliveredTexts($channel));
        $this->assertSame([], $this->outbound($this->customer($channel)));
        $this->assertSame(['الأسعار في الموقع', 'أهلاً من المسار'], $this->deliveredTexts($other));
    }

    /** رسالة وصلت والباقة مفتوحة، ثم أُقفلت القناة والرد في الطابور. */
    public function test_a_queued_auto_reply_stops_when_the_channel_closes(): void
    {
        $this->autoReply('السعر', 'الأسعار في الموقع');
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\ProcessAutoReplyJob::class]);
        foreach (self::CHANNELS as $channel) {
            $this->customerWrites($channel, 'كم السعر؟');
        }
        $jobs = \Illuminate\Support\Facades\Bus::dispatched(\App\Jobs\ProcessAutoReplyJob::class);
        $this->assertCount(3, $jobs);
        $this->closeChannels(...self::CHANNELS);

        $jobs->each(fn ($job) => $job->handle());

        foreach (self::CHANNELS as $channel) {
            $this->assertSame([], $this->deliveredTexts($channel), $channel);
        }
    }

    public function test_the_assistant_is_not_asked_for_a_closed_channel(): void
    {
        $seen = new \ArrayObject();
        $this->app->bind(AIResponseService::class, fn () => new class($seen) extends AIResponseService {
            public function __construct(private \ArrayObject $seen)
            {
            }

            public function processResponse(bool $autoResponseCheck, int $organizationId, int $contactId): ?array
            {
                $this->seen[] = Contact::find($contactId)->channel;

                return null;
            }
        });
        $this->closeChannels(Channel::WHATSAPP);

        $this->customerWrites(Channel::WHATSAPP, 'عندي سؤال');
        $this->customerWrites(Channel::WEBCHAT, 'عندي سؤال');
        $this->assertSame([Channel::WEBCHAT], $seen->getArrayCopy());

        // والمهمة نفسها لو بلغت المساعد مباشرة لا تدفع لـ OpenAI.
        $chat = Chat::where('contact_id', $this->customer(Channel::WHATSAPP)->id)->first();
        $this->assertFalse(app(AIResponseService::class)->handleAIResponse($chat, 'عندي سؤال'));
        $this->assertSame([Channel::WEBCHAT], $seen->getArrayCopy());
    }

    /** @dataProvider channels */
    public function test_the_rating_survey_stops(string $channel): void
    {
        $this->customerWrites($channel, 'مرحبا');
        $contact = $this->customer($channel);
        $this->agentReplies($contact, 'تفضل');
        $this->closeChannels($channel);
        $before = $this->sentCounts();

        $this->agentCloses($contact);

        $this->assertSame($before, $this->sentCounts());
        $this->assertSame(0, ConversationRating::where('contact_id', $contact->id)->count());
    }

    /** @dataProvider channels */
    public function test_the_busy_and_away_notices_stop(string $channel): void
    {
        $this->settings(['tickets' => ['busy_notice' => ['active' => true, 'message' => 'كل موظفينا مشغولون', 'max_open' => 1]]]);
        $this->closeChannels($channel);
        $this->customerWrites($channel, 'مرحبا');
        $this->customerWrites($this->other($channel), 'مرحبا');
        $this->assertSame([], $this->deliveredTexts($channel));
        $this->assertSame(['كل موظفينا مشغولون'], $this->deliveredTexts($this->other($channel)));
    }

    /** خارج أوقات العمل: واتساب والمحادثة المباشرة وحدهما يرسلان رسالة الدوام. */
    public function test_the_away_notice_stops(): void
    {
        Addon::factory()->create(['name' => 'Working Hours', 'status' => 1, 'is_active' => 1]);
        $plan = Subscription::where('organization_id', $this->organization->id)->first()->plan;
        $metadata = json_decode($plan->metadata, true);
        $metadata['addons']['Working Hours'] = true;
        $plan->update(['metadata' => json_encode($metadata)]);
        $this->settings([
            'working_hours' => [['day' => (int) now()->addDays(2)->dayOfWeek, 'open' => '09:00', 'close' => '09:01']],
            'working_hours_outside_message' => 'خارج أوقات العمل',
        ]);

        $this->closeChannels(Channel::WHATSAPP);
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->customerWrites(Channel::WEBCHAT, 'مرحبا');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
        $this->assertSame(['خارج أوقات العمل'], $this->deliveredTexts(Channel::WEBCHAT));
    }

    // ───────────────────── شبكة الأمان عند الإرسال ─────────────────────

    /** رسائل نصية كانت في الطابور حين أُقفلت القناة. */
    public function test_a_queued_text_is_not_sent(): void
    {
        foreach (self::CHANNELS as $channel) {
            $this->customerWrites($channel, 'مرحبا');
        }
        $this->closeChannels(...self::CHANNELS);
        $before = $this->sentCounts();

        foreach (self::CHANNELS as $channel) {
            (new SendTextMessageJob($this->organization->id, $this->customer($channel)->uuid, 'أهلاً'))->handle();
            $this->assertSame([], $this->outbound($this->customer($channel)), $channel);
        }

        $this->assertSame($before, $this->sentCounts());
    }

    /** ملف كان في الطابور: تخرج المهمة بهدوء بلا إعادة، ويُمسح الملف المؤقت. */
    public function test_a_queued_file_ends_quietly(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->closeChannels(Channel::WHATSAPP);
        Storage::fake('local');
        Storage::disk('local')->put('temp/file.pdf', 'x');
        $before = $this->sentCounts();

        (new SendMediaJob($this->organization->id, $this->customer(Channel::WHATSAPP)->uuid, 'document', 'file.pdf', 'temp/file.pdf', $this->owner->id, null, null))->handle();

        $this->assertSame($before, $this->sentCounts());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /** ملف كبير رُفع على قطع واكتمل بعد القفل: رفض صريح لا نجاح. */
    public function test_a_stored_file_on_another_channel_is_refused(): void
    {
        $this->customerWrites(Channel::TELEGRAM, 'مرحبا');
        $this->closeChannels(Channel::TELEGRAM);
        $this->asOwner();
        $path = tempnam(sys_get_temp_dir(), 'plan');
        file_put_contents($path, 'x');

        $response = (new ChatService($this->organization->id))->sendStoredFileOnChannel($this->customer(Channel::TELEGRAM), $path, 'a.pdf', 'document', null, []);
        @unlink($path);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('channel_not_in_plan', $response->getData(true)['code']);
        $this->assertSame([], $this->deliveredTo(Channel::TELEGRAM));
    }

    /** النص والموقع لو بلغا الخدمة بلا المسار (نداء داخلي). */
    public function test_the_chat_service_refuses_text_and_location(): void
    {
        $this->customerWrites(Channel::TELEGRAM, 'مرحبا');
        $this->closeChannels(Channel::TELEGRAM);
        $this->asOwner();
        $contact = $this->customer(Channel::TELEGRAM);
        $service = new ChatService($this->organization->id);

        $text = $service->sendMessage(\Illuminate\Http\Request::create('/chats', 'POST', ['uuid' => $contact->uuid, 'message' => 'أهلاً', 'type' => 'text']));
        $location = $service->sendLocation($contact->uuid, ['latitude' => 24.7, 'longitude' => 46.6], $this->owner->id);

        foreach ([$text, $location] as $response) {
            $this->assertSame(403, $response->getStatusCode());
            $this->assertSame('channel_not_in_plan', $response->getData(true)['code']);
        }
        $this->assertSame([], $this->deliveredTo(Channel::TELEGRAM));
    }

    // ───────────────────── الشاشة ─────────────────────

    public function test_the_inbox_page_tells_the_composer_which_channels_are_closed(): void
    {
        $this->customerWrites(Channel::TELEGRAM, 'مرحبا');
        $this->closeChannels(Channel::TELEGRAM);

        foreach (['/chats', '/chats/' . $this->customer(Channel::TELEGRAM)->uuid] as $url) {
            $this->asOwner()->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('closedChannels', [Channel::TELEGRAM]));
        }
    }

    /** تجربة انتهت والمنشأة اشتركت في باقة تقفل قناة مربوطة: يقف الإرسال ويكمل الوارد. */
    public function test_after_the_trial_the_new_plan_applies_at_once(): void
    {
        $this->closeChannels(Channel::TELEGRAM);
        Subscription::where('organization_id', $this->organization->id)->update(['status' => 'trial']);
        Cache::flush();
        $this->customerWrites(Channel::TELEGRAM, 'مرحبا');
        $contact = $this->customer(Channel::TELEGRAM);
        $this->agentReplies($contact, 'أهلاً');

        Subscription::where('organization_id', $this->organization->id)->update(['status' => 'active']);
        $this->asOwner()->postJson('/chats', ['uuid' => $contact->uuid, 'message' => 'ثاني', 'type' => 'text'])->assertForbidden();
        $this->customerWrites(Channel::TELEGRAM, 'ما زلت هنا');

        $this->assertSame(['أهلاً'], $this->deliveredTexts(Channel::TELEGRAM));
        $this->assertSame(2, Chat::where('contact_id', $contact->id)->where('type', 'inbound')->count());
    }
}

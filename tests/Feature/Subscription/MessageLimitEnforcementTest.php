<?php

namespace Tests\Feature\Subscription;

use App\Http\Middleware\EnsureMonthlyMessageLimit;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\OrganizationApiKey;
use App\Models\Subscription;
use App\Models\Template;
use App\Services\Messaging\Channel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Feature\ConversationCycle\ConversationCycleTestCase;

/**
 * حين تبلغ المنشأة حدّ رسائل شهرها: لا إرسال من صندوق الوارد ولا من الـ API،
 * ولا استبيان تقييم — والوارد يبقى يصل ويُسجَّل.
 */
class MessageLimitEnforcementTest extends ConversationCycleTestCase
{
    private const LIMIT = 3;

    protected function setUp(): void
    {
        parent::setUp();

        $plan = Subscription::where('organization_id', $this->organization->id)->first()->plan;
        $plan->update(['metadata' => json_encode(array_merge(json_decode($plan->metadata, true), ['message_limit' => self::LIMIT]))]);
    }

    /** رسائل هذا الشهر حتى تبلغ الحدّ (وارد من العميل كما يصل فعلاً). */
    private function reachTheLimit(Contact $contact): void
    {
        $missing = self::LIMIT - Chat::where('organization_id', $this->organization->id)->count();

        for ($i = 0; $i < $missing; $i++) {
            Chat::create([
                'organization_id' => $this->organization->id,
                'contact_id' => $contact->id,
                'wam_id' => 'wamid.' . Str::random(12),
                'type' => 'inbound',
                'status' => 'delivered',
                'channel' => $contact->channel,
                'metadata' => json_encode(['type' => 'text', 'text' => ['body' => 'مرحبا']]),
                'created_at' => now(),
            ]);
        }

        Cache::flush();
    }

    private function outboundCount(): int
    {
        return Chat::where('organization_id', $this->organization->id)->where('type', 'outbound')->count();
    }

    public function test_the_inbox_sends_below_the_limit(): void
    {
        $this->customerWrites(Channel::TELEGRAM, 'مرحبا');
        $contact = $this->customer(Channel::TELEGRAM);

        $this->asOwner()->postJson('/chats', ['uuid' => $contact->uuid, 'message' => 'أهلاً', 'type' => 'text'])->assertOk();

        $this->assertSame(['أهلاً'], $this->deliveredTexts(Channel::TELEGRAM));
    }

    /** @dataProvider channels */
    public function test_the_inbox_refuses_to_send_at_the_limit(string $channel): void
    {
        $this->customerWrites($channel, 'مرحبا');
        $contact = $this->customer($channel);
        $this->reachTheLimit($contact);
        $before = $this->outboundCount();

        $this->asOwner()->postJson('/chats', ['uuid' => $contact->uuid, 'message' => 'أهلاً', 'type' => 'text', 'tempMessageId' => (string) Str::uuid()])
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', EnsureMonthlyMessageLimit::message($this->organization->id));

        // والرسالة تقول متى يعود الإرسال: نهاية الشهر من تاريخ الاشتراك بحساب
        // valid_until نفسه (يفيض: 31 يناير + شهر = 3 مارس)، بتاريخ المنشأة.
        $resumes = now()->addMonthWithOverflow()->setTimezone(\App\Support\OrganizationTimezone::for($this->organization->id));
        $this->assertStringContainsString($resumes->format('Y-m-d'), EnsureMonthlyMessageLimit::message($this->organization->id));

        $this->assertSame($before, $this->outboundCount());
        $this->assertSame([], $this->deliveredTexts($channel));
    }

    public function test_location_actions_are_refused_at_the_limit(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $contact = $this->customer(Channel::WHATSAPP);
        $this->reachTheLimit($contact);
        $sent = count($this->sentMessages());

        $this->asOwner()->postJson('/chat/' . $contact->uuid . '/request-location', ['body' => 'شاركنا موقعك'])->assertForbidden();
        $this->asOwner()->postJson('/chat/' . $contact->uuid . '/send-location', ['latitude' => 24.7, 'longitude' => 46.6])->assertForbidden();

        $this->assertCount($sent, $this->sentMessages());
    }

    /** صفحة Inertia تنتظر رسالة flash لا JSON. */
    public function test_a_template_from_the_inbox_is_refused_with_a_flash_message(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $contact = $this->customer(Channel::WHATSAPP);
        $template = Template::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'meta_id' => '91',
            'name' => 'welcome', 'category' => 'MARKETING', 'language' => 'ar', 'status' => 'APPROVED',
            'metadata' => json_encode(['name' => 'welcome', 'components' => [['type' => 'BODY', 'text' => 'مرحباً']]]),
            'created_by' => $this->owner->id,
        ]);
        $this->reachTheLimit($contact);
        $sent = count($this->sentMessages());

        $this->asOwner()
            ->from('/chats/' . $contact->uuid)
            ->post('/chat/' . $contact->uuid . '/send/template', ['template' => (string) $template->uuid], ['X-Inertia' => 'true'])
            ->assertRedirect('/chats/' . $contact->uuid)
            ->assertSessionHas('status.type', 'error');

        $this->assertCount($sent, $this->sentMessages());
    }

    /** أوّل قطعة تُرفض قبل أن يُخزَّن منها شيء. */
    public function test_a_chunked_upload_is_refused_before_storing(): void
    {
        $this->customerWrites(Channel::TELEGRAM, 'مرحبا');
        $contact = $this->customer(Channel::TELEGRAM);
        $this->reachTheLimit($contact);

        $this->asOwner()->post('/chats/upload/chunk', [
            'uuid' => $contact->uuid,
            'upload_id' => 'up-limit-1',
            'index' => 0,
            'total' => 2,
            'chunk' => UploadedFile::fake()->create('part0', 10),
            'file_name' => 'catalog.pdf',
        ], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_the_public_api_refuses_at_the_limit(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->reachTheLimit($this->customer(Channel::WHATSAPP));
        OrganizationApiKey::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'token' => 'test-token-limit',
        ]);
        $sent = count($this->sentMessages());

        $this->withHeader('Authorization', 'Bearer test-token-limit')
            ->postJson('/api/send', ['phone' => '+' . self::WHATSAPP_FROM, 'message' => 'أهلاً'])
            ->assertForbidden()
            ->assertJsonPath('statusCode', 403)
            ->assertJsonPath('success', false);

        // منشأة أخرى في الطلب لا تتخطّى الحدّ: المفتاح يحدّد المنشأة.
        $this->withHeader('Authorization', 'Bearer test-token-limit')
            ->postJson('/api/send', ['phone' => '+' . self::WHATSAPP_FROM, 'message' => 'أهلاً', 'organization' => 999999])
            ->assertForbidden();

        $this->assertCount($sent, $this->sentMessages());
    }

    /** اشتراكٌ منتهٍ يبقى برسالة الاشتراك كما كانت، لا برسالة الحدّ. */
    public function test_an_expired_subscription_keeps_its_own_refusal(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->reachTheLimit($this->customer(Channel::WHATSAPP));
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => now()->subDay()]);
        OrganizationApiKey::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'token' => 'expired-token']);

        $response = $this->withHeader('Authorization', 'Bearer expired-token')
            ->postJson('/api/send', ['phone' => '+' . self::WHATSAPP_FROM, 'message' => 'أهلاً'])
            ->assertForbidden();

        $this->assertNotSame(EnsureMonthlyMessageLimit::message($this->organization->id), $response->json('message'));
    }

    /** @dataProvider channels */
    public function test_inbound_messages_keep_arriving_at_the_limit(string $channel): void
    {
        $this->customerWrites($channel, 'أوّل');
        $contact = $this->customer($channel);
        $this->reachTheLimit($contact);

        $this->customerWrites($channel, 'بعد الحدّ');

        $this->assertTrue(Chat::where('contact_id', $contact->id)->where('type', 'inbound')->where('metadata', 'like', '%بعد الحدّ%')->exists());
    }

    public function test_the_rating_survey_is_not_sent_at_the_limit(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $contact = $this->customer(Channel::WHATSAPP);
        $this->agentReplies($contact, 'تفضّل');
        $this->reachTheLimit($contact);
        $sent = count($this->sentMessages());

        $this->agentCloses($contact);

        $this->assertCount($sent, $this->sentMessages());
        $this->assertSame(0, \App\Models\ConversationRating::where('contact_id', $contact->id)->count());
    }

    public function test_the_rating_survey_is_still_sent_below_the_limit(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $contact = $this->customer(Channel::WHATSAPP);
        $this->agentReplies($contact, 'تفضّل');

        $this->agentCloses($contact);

        $this->assertSame(1, \App\Models\ConversationRating::where('contact_id', $contact->id)->whereNotNull('sent_at')->count());
    }
}

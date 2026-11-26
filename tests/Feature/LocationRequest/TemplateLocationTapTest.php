<?php

namespace Tests\Feature\LocationRequest;

use App\Jobs\ProcessAutoReplyJob;
use App\Jobs\SendTextMessageJob;
use App\Models\AutoReply;
use App\Models\Chat;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Template;
use App\Services\AutoReplyService;
use App\Services\WhatsappService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\Feature\Cycle\CycleTestCase;

/**
 * العميل يضغط زرّ «مشاركة الموقع» في قالب وصله.
 *
 * Meta تُرجع الضغطة رسالةً من نوع button تحمل الـ payload الذي حقنّاه عند
 * الإرسال. الضغطة نفسها تفتح نافذة الـ 24 ساعة، فنُرسل له فوراً رسالة طلب
 * الموقع بنصّ القالب — ولا تصل الضغطة إلى الردود الآلية ولا إلى المساعد
 * الذكي، فالـ payload رمزٌ داخلي لا كلام عميل.
 */
class TemplateLocationTapTest extends CycleTestCase
{
    private function template(array $attributes = []): Template
    {
        return Template::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '901',
            'name' => 'delivery_offer',
            'language' => 'ar',
            'category' => 'MARKETING',
            'status' => 'APPROVED',
            'metadata' => json_encode(['components' => [
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'مشاركة الموقع']]],
            ]], JSON_UNESCAPED_UNICODE),
            'location_request' => json_encode(['text' => 'مشاركة الموقع', 'body' => 'شاركنا موقعك يا {first_name}'], JSON_UNESCAPED_UNICODE),
            'created_by' => $this->owner->id,
        ], $attributes));
    }

    private function tap(string $payload, string $text = 'مشاركة الموقع'): void
    {
        $this->postJson($this->webhookUrl(), $this->payload('messages', [
            'contacts' => [['profile' => ['name' => 'أحمد'], 'wa_id' => '966502486051']],
            'messages' => [$this->textMessage([
                'type' => 'button',
                'button' => ['payload' => $payload, 'text' => $text],
                'context' => ['from' => '966500000000', 'id' => 'wamid.TEMPLATE'],
            ])],
        ]))->assertOk();
    }

    /** Graph وهمي يسجّل كل طلب ويردّ بمعرّف رسالة. @return array<int, array> */
    private function fakeMeta(): \ArrayObject
    {
        $requests = new \ArrayObject();
        $stack = \GuzzleHttp\HandlerStack::create(function ($request) use ($requests) {
            $requests[] = json_decode((string) $request->getBody(), true);

            return \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(200, [], json_encode(['messages' => [['id' => 'wamid.OUT' . count($requests)]]])));
        });
        $this->app->bind(\GuzzleHttp\Client::class, fn () => new \GuzzleHttp\Client(['handler' => $stack]));

        return $requests;
    }

    private function reserved(Template $template): string
    {
        return 'mnjz:location_request:' . $template->uuid;
    }

    public function test_a_tap_sends_the_location_request_and_skips_auto_replies(): void
    {
        Bus::fake([ProcessAutoReplyJob::class, SendTextMessageJob::class]);
        $this->contact(['first_name' => 'سارة']);
        $template = $this->template();

        $this->tap($this->reserved($template));

        Bus::assertNotDispatched(ProcessAutoReplyJob::class);
        Bus::assertDispatched(SendTextMessageJob::class, 1);
        Bus::assertDispatched(SendTextMessageJob::class, fn (SendTextMessageJob $job) => $job->queue === 'autoreplies'
            && $job->type === WhatsappService::TYPE_LOCATION_REQUEST
            && $job->messageContent === 'شاركنا موقعك يا سارة'
            && $job->organizationId === $this->organization->id
            && $job->userId === null);

        // الضغطة نفسها محفوظة في المحادثة كأي رسالة واردة.
        $chat = Chat::where('type', 'inbound')->firstOrFail();
        $this->assertSame('button', json_decode($chat->metadata, true)['type']);
    }

    public function test_the_whole_cycle_reaches_meta_as_a_location_request(): void
    {
        $template = $this->template();
        \Illuminate\Support\Facades\Http::fake();
        $requests = $this->fakeMeta();

        $this->tap($this->reserved($template));

        $sent = collect($requests->getArrayCopy())->firstWhere('type', 'interactive');
        $this->assertNotNull($sent, 'لم تصل Meta رسالة طلب الموقع');
        $this->assertSame('location_request_message', $sent['interactive']['type']);
        // جهة الاتصال أنشأها الـ webhook باسم ملفّ واتساب.
        $this->assertSame('شاركنا موقعك يا أحمد', $sent['interactive']['body']['text']);

        $outbound = Chat::where('type', 'outbound')->firstOrFail();
        $this->assertTrue(json_decode($outbound->metadata, true)['location_request']);
    }

    public function test_nothing_is_sent_once_the_message_limit_is_reached(): void
    {
        $plan = SubscriptionPlan::create([
            'name' => 'Tiny', 'price' => 0, 'period' => 'monthly',
            'metadata' => json_encode(['message_limit' => 0]),
        ]);
        Subscription::where('organization_id', $this->organization->id)->update(['plan_id' => $plan->id]);
        Bus::fake([ProcessAutoReplyJob::class, SendTextMessageJob::class]);

        $this->tap($this->reserved($this->template()));

        Bus::assertNotDispatched(SendTextMessageJob::class);
        Bus::assertNotDispatched(ProcessAutoReplyJob::class);
    }

    public function test_outside_working_hours_the_request_is_still_sent(): void
    {
        \App\Models\Addon::factory()->create(['name' => 'Working Hours', 'status' => 1, 'is_active' => 1]);
        $metadata = json_decode($this->organization->metadata, true);
        $metadata['working_hours'] = [['day' => (int) now()->addDays(2)->dayOfWeek, 'open' => '09:00', 'close' => '09:01']];
        \App\Models\Organization::where('id', $this->organization->id)->update(['metadata' => json_encode($metadata)]);
        Bus::fake([ProcessAutoReplyJob::class, SendTextMessageJob::class]);

        $this->tap($this->reserved($this->template()));

        Bus::assertDispatched(SendTextMessageJob::class, fn ($job) => $job->type === WhatsappService::TYPE_LOCATION_REQUEST);
    }

    public function test_a_deleted_template_still_answers_with_its_text(): void
    {
        Bus::fake([ProcessAutoReplyJob::class, SendTextMessageJob::class]);
        $template = $this->template();
        $template->delete();

        $this->tap($this->reserved($template));

        Bus::assertDispatched(SendTextMessageJob::class, fn ($job) => str_starts_with($job->messageContent, 'شاركنا موقعك'));
    }

    public function test_an_unknown_template_falls_back_to_the_default_text(): void
    {
        Bus::fake([ProcessAutoReplyJob::class, SendTextMessageJob::class]);

        $this->tap('mnjz:location_request:' . Str::uuid());

        Bus::assertNotDispatched(ProcessAutoReplyJob::class);
        Bus::assertDispatched(SendTextMessageJob::class, fn ($job) => $job->type === WhatsappService::TYPE_LOCATION_REQUEST
            && $job->messageContent === 'Please share your location so we can reach you accurately.');
    }

    public function test_another_organizations_template_is_not_used(): void
    {
        Bus::fake([ProcessAutoReplyJob::class, SendTextMessageJob::class]);
        $other = \App\Models\Organization::factory()->create(['created_by' => $this->owner->id]);
        $foreign = $this->template(['organization_id' => $other->id]);

        $this->tap($this->reserved($foreign));

        Bus::assertDispatched(SendTextMessageJob::class, fn ($job) => $job->messageContent === 'Please share your location so we can reach you accurately.');
    }

    // ------------------------------------------------ ما لم يتغيّر

    public function test_an_ordinary_button_payload_still_reaches_auto_replies(): void
    {
        Bus::fake([ProcessAutoReplyJob::class, SendTextMessageJob::class]);

        $this->tap('YES', 'نعم');

        Bus::assertDispatched(ProcessAutoReplyJob::class, 1);
        Bus::assertNotDispatched(SendTextMessageJob::class);
    }

    public function test_the_reserved_payload_is_never_matched_as_a_trigger(): void
    {
        $requests = $this->fakeMeta();
        $contact = $this->contact();
        $template = $this->template();
        AutoReply::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'name' => 'catch all',
            'trigger' => $this->reserved($template),
            'match_criteria' => 'exact match',
            'metadata' => json_encode(['type' => 'text', 'data' => ['text' => 'should not be sent']]),
            'created_by' => $this->owner->id,
        ]);
        $chat = $this->chat($contact, [
            'type' => 'inbound',
            'metadata' => json_encode(['type' => 'button', 'button' => ['payload' => $this->reserved($template), 'text' => 'مشاركة الموقع']]),
        ]);

        (new AutoReplyService())->checkAutoReply($chat->fresh(), false);

        $this->assertSame([], $requests->getArrayCopy(), 'ردٌّ آلي طابق الـ payload المحجوز');
        $this->assertSame(0, Chat::where('type', 'outbound')->count());
    }
}

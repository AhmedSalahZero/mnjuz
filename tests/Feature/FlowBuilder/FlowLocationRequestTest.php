<?php

namespace Tests\Feature\FlowBuilder;

use App\Events\NewChatEvent;
use App\Models\Addon;
use App\Models\Chat;
use App\Models\Contact;
use App\Services\Messaging\Channel;
use App\Services\WebChat\WebChatWidgetService;
use App\Models\WebChatVisitor;
use Illuminate\Support\Facades\Event;
use Modules\FlowBuilder\Validators\FlowValidator;
use Tests\Support\ClosesPlanChannels;

/**
 * خطوة «طلب الموقع» في منشئ المسارات.
 *
 * ترسل رسالة طلب الموقع (location_request_message) وتنتظر: على واتساب لا
 * يمضي المسار إلا حين يشارك العميل موقعه. والنصّ أمامها يُعاد عليه الطلب
 * مرّة، ثم تنتهي الجلسة فتجيبه بقية الردود — كما تفعل الأزرار.
 *
 * والموقع لم يكن يصل إلى الأتمتة أصلاً، فبقي كذلك في كل ما عدا هذه الخطوة:
 * لا يبدأ مساراً، ولا يُجيبه ردٌّ آلي ولا المساعد الذكي.
 */
class FlowLocationRequestTest extends FlowBuilderTestCase
{
    use ClosesPlanChannels;

    private function locationNode(string $id, string $body): array
    {
        return [
            'id' => $id,
            'type' => 'location_request',
            'label' => 'location_request node',
            'position' => ['x' => 0, 'y' => 0],
            'data' => ['title' => 'location_request', 'metadata' => ['fields' => [
                'type' => 'location request',
                'body' => $body,
            ]]],
        ];
    }

    /** مسار: البداية ← طلب الموقع ← شكر. */
    private function deliveryFlow(string $trigger = 'keywords'): void
    {
        $this->makeFlow([
            $this->startNode($trigger, $trigger === 'keywords' ? 'توصيل' : null),
            $this->locationNode('2', 'شاركنا موقعك يا {first_name}'),
            $this->textNode('3', 'شكراً، وصلنا موقعك'),
        ], [['1', '2'], ['2', '3']]);
    }

    private function receiveLocation(?Contact $contact = null): Chat
    {
        $contact ??= $this->contact;

        $chat = Chat::create([
            'organization_id' => $contact->organization_id,
            'contact_id' => $contact->id,
            'type' => 'inbound',
            'metadata' => json_encode([
                'type' => 'location',
                'location' => ['latitude' => 24.7136, 'longitude' => 46.6753, 'name' => 'المكتب', 'address' => 'الرياض'],
                'context' => ['id' => 'wamid.FLOW-1'],
            ]),
            'status' => 'delivered',
        ]);
        app(\App\Services\AutoReplyService::class)->checkAutoReply($chat, false);

        return $chat;
    }

    // ------------------------------------------------- الإرسال والانتظار

    public function test_the_step_sends_a_location_request_and_waits(): void
    {
        $this->deliveryFlow();

        $this->receive('توصيل');

        $messages = $this->sentMessages();
        $this->assertCount(1, $messages);
        $this->assertSame('interactive', $messages[0]['type']);
        $this->assertSame([
            'type' => 'location_request_message',
            'body' => ['text' => 'شاركنا موقعك يا Maitha'],
            'action' => ['name' => 'send_location'],
        ], $messages[0]['interactive']);
        $this->assertSame('2', (string) $this->flowSession()->current_step);
    }

    public function test_sharing_the_location_moves_the_flow_on(): void
    {
        $this->deliveryFlow();

        $this->receive('توصيل');
        $this->receiveLocation();

        $this->assertSame(['شاركنا موقعك يا Maitha', 'شكراً، وصلنا موقعك'], $this->sentBodies());
        // الجلسة على آخر خطوة حتى الرسالة التالية، كأيّ خطوة نصّ.
        $this->assertSame('3', (string) $this->flowSession()->current_step);
    }

    public function test_text_instead_of_a_location_repeats_the_request_once_then_hands_over(): void
    {
        $this->deliveryFlow();
        $this->basicReply('السعر', 'الأسعار في الكتالوج');

        $this->receive('توصيل');
        $this->receive('كم السعر؟');

        $this->assertSame(['شاركنا موقعك يا Maitha', 'شاركنا موقعك يا Maitha'], $this->sentBodies());
        $this->assertSame(1, (int) $this->flowSession()->unmatched_replies);

        $this->receive('كم السعر؟');

        $this->assertSame(['شاركنا موقعك يا Maitha', 'شاركنا موقعك يا Maitha', 'الأسعار في الكتالوج'], $this->sentBodies());
        $this->assertNull($this->flowSession());
    }

    public function test_a_location_after_the_repeat_still_works(): void
    {
        $this->deliveryFlow();

        $this->receive('توصيل');
        $this->receive('ممم');
        $this->receiveLocation();

        $this->assertSame(['شاركنا موقعك يا Maitha', 'شاركنا موقعك يا Maitha', 'شكراً، وصلنا موقعك'], $this->sentBodies());
    }

    public function test_a_keyword_while_waiting_starts_its_flow(): void
    {
        $this->deliveryFlow();
        $this->makeFlow([$this->startNode('keywords', 'القائمة'), $this->textNode('2', 'هذه القائمة')], [['1', '2']]);

        $this->receive('توصيل');
        $this->receive('القائمة');

        $this->assertSame(['شاركنا موقعك يا Maitha', 'هذه القائمة'], $this->sentBodies());
    }

    // ------------------------------------------------- الموقع خارج هذه الخطوة

    public function test_a_location_never_starts_a_flow(): void
    {
        $this->deliveryFlow('first_message');

        $this->receiveLocation();

        $this->assertSame([], $this->sentMessages());
        $this->assertNull($this->flowSession());
    }

    public function test_a_location_does_not_answer_a_text_or_buttons_step(): void
    {
        $this->makeFlow([
            $this->startNode('keywords', 'start'),
            $this->buttonsNode('2', 'هل تؤكد الطلب؟', ['نعم', 'لا']),
            $this->textNode('3', 'تم التأكيد'),
        ], [['1', '2'], ['2', '3', 'a']]);

        $this->receive('start');
        $this->receiveLocation();

        $this->assertSame(['هل تؤكد الطلب؟'], $this->sentBodies(), 'الموقع لا يُعيد السؤال ولا يمضي بالمسار');
        $this->assertSame('2', (string) $this->flowSession()->current_step);
        $this->assertSame(0, (int) $this->flowSession()->unmatched_replies);
    }

    public function test_a_location_never_reaches_basic_replies(): void
    {
        // ردٌّ يطابق النصّ الفارغ كان سيُجيب أيّ رسالة بلا نصّ.
        $this->basicReply(' ', 'رد عام');

        $this->receiveLocation();

        $this->assertSame([], $this->sentMessages());
    }

    public function test_an_expired_session_ignores_the_location(): void
    {
        $this->makeFlow([
            $this->startNode('keywords', 'توصيل'),
            $this->locationNode('2', 'شاركنا موقعك'),
            $this->textNode('3', 'شكراً'),
        ], [['1', '2'], ['2', '3']], ['trigger_timeout' => 1]);

        $this->receive('توصيل');
        $this->travel(2)->hours();
        $this->receiveLocation();

        $this->assertSame(['شاركنا موقعك'], $this->sentBodies());
    }

    // ------------------------------------------------- القنوات الأخرى

    public function test_on_the_web_chat_the_request_goes_as_text_and_any_reply_moves_on(): void
    {
        // المحادثة المباشرة تحتاج أن تكون في الباقة.
        Addon::where('name', 'Web Chat')->update(['status' => 1, 'is_active' => 1]);
        $this->openChannels(Channel::WEBCHAT);

        Event::fake([NewChatEvent::class, \App\Events\WebChatVisitorEvent::class]);
        $widget = app(WebChatWidgetService::class)->ensureForOrganization($this->organization->id, 'متجر الاختبار');
        $visitor = WebChatVisitor::create([
            'organization_id' => $this->organization->id,
            'channel_account_id' => $widget->id,
            'token_hash' => WebChatVisitor::hashToken(WebChatVisitor::newToken()),
            'name' => 'سارة',
        ]);
        $web = Contact::create([
            'organization_id' => $this->organization->id,
            'channel' => Channel::WEBCHAT,
            'channel_identifier' => $visitor->uuid,
            'channel_account_id' => $widget->id,
            'first_name' => 'سارة',
            'created_by' => 0,
        ]);
        $this->deliveryFlow();

        app(\App\Services\AutoReplyService::class)->checkAutoReply($this->inbound('توصيل', $web), false);
        app(\App\Services\AutoReplyService::class)->checkAutoReply($this->inbound('حي النرجس، الرياض', $web), false);

        $outbound = Chat::where('contact_id', $web->id)->where('type', 'outbound')->orderBy('id')->get()
            ->map(fn (Chat $chat) => json_decode($chat->metadata, true)['text']['body'] ?? null)->all();
        $this->assertSame(['شاركنا موقعك يا سارة', 'شكراً، وصلنا موقعك'], $outbound);
        $this->assertSame([], $this->sentMessages(), 'لا شيء إلى واتساب');
    }

    // ------------------------------------------------- الحفظ والنشر

    public function test_the_step_publishes(): void
    {
        $graph = ['nodes' => [$this->startNode('keywords', 'توصيل'), $this->locationNode('2', 'شاركنا موقعك')]];

        $this->assertTrue((new FlowValidator())->validateMessageNodes($graph));
    }

    public function test_an_empty_or_too_long_request_is_refused(): void
    {
        $cases = [
            '' => 'The message text is required.',
            str_repeat('م', 1025) => 'The message text cannot be longer than 1024 characters.',
        ];

        foreach ($cases as $body => $message) {
            $result = (new FlowValidator())->validateMessageNodes([
                'nodes' => [$this->startNode('keywords', 'توصيل'), $this->locationNode('2', (string) $body)],
            ]);

            $this->assertIsArray($result, 'يجب أن يُرفض: ' . mb_strlen((string) $body));
            $this->assertSame([['node_id' => '2', 'node_type' => 'location_request', 'message' => $message]], $result);
        }
    }
}

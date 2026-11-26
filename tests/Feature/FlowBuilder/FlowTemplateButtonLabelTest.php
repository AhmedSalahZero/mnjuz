<?php

namespace Tests\Feature\FlowBuilder;

use App\Models\Chat;

/**
 * ضغطة زرّ القالب (رسالة type=button) تُطابَق بنصّ الزرّ إن لم تطابق قيمته.
 *
 * واتساب يرسل مع ضغطة زرّ الردّ السريع في القالب قيمتين: payload (ما كتبه
 * التاجر في «القيمة» عند إنشاء الحملة) وtext (ما رآه العميل على الزرّ).
 * المطابقة كانت بالقيمة وحدها. وفي الإنتاج (المنشأة 24) كتب التاجر «1» قيمةً
 * لزرّ «غير مهتم»، فضغطه العملاء ولم يعمل مسار الإيقاف: لم يُنزعوا من
 * مجموعاتهم ولم يُعلَّموا منسحبين، ووصلتهم الحملات بعدها.
 *
 * القيمة تبقى أولاً (تاجرٌ يوجّه الأزرار بقيمها لا يتغيّر عليه شيء)، والنصّ
 * بعدها، وفي اختيار المسار وحده: الردود الآلية والمساعد الذكي كما كانت.
 */
class FlowTemplateButtonLabelTest extends FlowBuilderTestCase
{
    /** ضغطة زرّ ردّ سريع في قالب حملة، كما يرسلها webhook واتساب. */
    private function receiveTemplateButton(string $payload, string $text): Chat
    {
        $chat = Chat::create([
            'organization_id' => $this->contact->organization_id,
            'contact_id' => $this->contact->id,
            'type' => 'inbound',
            'metadata' => json_encode(['type' => 'button', 'button' => ['payload' => $payload, 'text' => $text]], JSON_UNESCAPED_UNICODE),
            'status' => 'delivered',
        ]);
        app(\App\Services\AutoReplyService::class)->checkAutoReply($chat, false);

        return $chat;
    }

    private function stopFlow(string $keyword = 'غير مهتم'): void
    {
        $this->makeFlow([
            $this->startNode('keywords', $keyword),
            $this->actionNode('2', 'remove_from_group'),
            $this->textNode('3', 'تم إيقاف العروض'),
        ], [['1', '2'], ['2', '3']]);
    }

    public function test_a_numeric_payload_starts_the_flow_of_its_label(): void
    {
        $this->stopFlow();

        $this->receiveTemplateButton('1', 'غير مهتم');

        $this->assertNotNull($this->contact->fresh()->marketing_opted_out_at, 'the stop button did not opt the customer out');
        $this->assertContains('تم إيقاف العروض', $this->sentBodies());
    }

    /** في جلسة قائمة: ضغطة الإيقاف تنقله إلى مسار الإيقاف لا تُعيد عليه السؤال. */
    public function test_the_label_switches_flows_during_an_active_session(): void
    {
        $this->makeFlow([
            $this->startNode('keywords', 'عروض'),
            $this->buttonsNode('2', 'اختر القسم', ['عطور', 'ساعات']),
        ], [['1', '2']]);
        $this->stopFlow();

        $this->receive('عروض');
        $this->assertNotNull($this->flowSession(), 'the menu flow keeps a session open');

        $this->receiveTemplateButton('1', 'غير مهتم');

        $this->assertNotNull($this->contact->fresh()->marketing_opted_out_at);
        $this->assertSame(['اختر القسم', 'تم إيقاف العروض'], $this->sentBodies(), 'the menu question was asked again instead');
    }

    /** النصّ يمرّ بالتوحيد نفسه: «إيقاف تلقي الإعلانات» على الزرّ والكلمة بلا همزات. */
    public function test_folding_applies_to_labels(): void
    {
        $this->stopFlow('ايقاف تلقي الأعلانات');

        $this->receiveTemplateButton('stop', 'إيقاف تلقي الإعلانات');

        $this->assertNotNull($this->contact->fresh()->marketing_opted_out_at);
    }

    // ---------------------------------------- ما يجب ألّا يتغيّر

    /** قيمة تطابق مساراً تختاره، ولو طابق النصّ مساراً آخر. */
    public function test_the_payload_wins_when_both_match(): void
    {
        $this->stopFlow();
        $this->makeFlow([
            $this->startNode('keywords', 'مهتم جدا'),
            $this->textNode('2', 'سيتواصل معك فريق المبيعات'),
        ], [['1', '2']]);

        $this->receiveTemplateButton('مهتم جدا', 'غير مهتم');

        $this->assertNull($this->contact->fresh()->marketing_opted_out_at);
        $this->assertSame(['سيتواصل معك فريق المبيعات'], $this->sentBodies());
    }

    /** الردود الآلية تقرأ القيمة كما كانت: لا تتغيّر ردود من لم يطلب شيئاً. */
    public function test_basic_replies_still_read_the_payload_only(): void
    {
        $this->basicReply('غير مهتم', 'ردّ آلي');

        $this->receiveTemplateButton('1', 'غير مهتم');

        $this->assertNotContains('ردّ آلي', $this->sentBodies());
    }

    /** رسالة نصّية عادية لا تتأثّر: لا «نصّ زرّ» لها. */
    public function test_a_plain_text_message_is_matched_as_before(): void
    {
        $this->stopFlow();

        $this->receive('غير مهتم');

        $this->assertNotNull($this->contact->fresh()->marketing_opted_out_at);
    }
}

<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * رسالة لم يُرسل واتساب محتواها (رمز 131051) كما يراها الموظّف.
 *
 * الفقاعة كانت تعرض نصّ Meta الإنجليزي، فظنّ الموظّفون أن النظام أضاع بيانات
 * العميل. المنطق والرسم يُختبران في tests/js/unsupported-message.mjs (تُشغّله
 * Tests\Unit\JavascriptSuiteTest مع بقية السكربتات)؛ هذا الملف يحرس الترجمة
 * العربية للجمل التي يقرؤها الموظّف.
 */
class UnsupportedMessageNoticeTest extends TestCase
{
    /**
     * كل جملة يقرؤها الموظّف مترجمة فعلاً، والنصّ العربي لرسالة العميل هو ما
     * اختاره صاحب المنصّة حرفياً.
     */
    public function test_every_sentence_has_its_arabic_translation(): void
    {
        $ar = json_decode(file_get_contents(base_path('lang/ar.json')), true);

        $expected = [
            'WhatsApp rejected the format of this customer message. Ask the customer to resend it or send a screenshot.'
                => 'رفض واتساب صيغة الرسالة المرسلة من العميل. اطلب من العميل إعادة إرسالها أو إرسال صورة من الشاشة.',
            'WhatsApp did not deliver the content of this message.'
                => 'لم يُرسل واتساب محتوى هذه الرسالة.',
            'Several photos were sent; they appear below.'
                => 'أُرسلت مجموعة صور وتظهر أدناه.',
            'This message type cannot be displayed here.'
                => 'لا يمكن عرض هذا النوع من الرسائل هنا.',
        ];

        foreach ($expected as $key => $arabic) {
            $this->assertArrayHasKey($key, $ar, "«{$key}» بلا ترجمة عربية");
            $this->assertSame($arabic, $ar[$key]);
        }
    }

    /** الجمل في الواجهة هي نفسها مفاتيح الترجمة — تغيّر أحدهما وحده يُظهر الإنجليزية. */
    public function test_the_interface_uses_the_translated_keys(): void
    {
        $notice = file_get_contents(base_path('resources/js/Composables/unsupportedMessage.js'));
        $thread = file_get_contents(base_path('resources/js/Components/ChatComponents/ChatThread.vue'));

        $this->assertStringContainsString(
            "'WhatsApp rejected the format of this customer message. Ask the customer to resend it or send a screenshot.'",
            $notice
        );
        $this->assertStringContainsString("'WhatsApp did not deliver the content of this message.'", $notice);
        $this->assertStringContainsString("'This message type cannot be displayed here.'", $notice);
        $this->assertStringContainsString("\$t('Several photos were sent; they appear below.')", $thread);
    }
}

<?php

namespace Tests\Feature\ConversationCycle;

use App\Services\Messaging\Channel;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * محادثة سكت فيها العميل 25 ساعة، كما تصل صفحة المحادثات على الويب.
 *
 * الصفحة (ChatForm وعدّاد الترويسة) تفتح حقل الكتابة أو تقفله بحسب
 * messaging_window_hours: رقمٌ هو مدّة النافذة، و null قناةٌ بلا نافذة
 * (تيليجرام والمحادثة المباشرة). هنا نثبت ما يرسله الخادم من الصفحة
 * الحقيقية، وأنه يقبل الردّ حيث لا نافذة ويرفضه في واتساب.
 * سلوك الواجهة نفسه في tests/js/chat-composer-layout.mjs و messaging-window.mjs.
 */
class OldConversationWindowTest extends ConversationCycleTestCase
{
    /** @return array<string, array{0: string, 1: ?int, 2: bool}> القناة، مدّة نافذتها، هل تُقبل الكتابة بعد 25 ساعة */
    public static function windows(): array
    {
        return [
            Channel::WHATSAPP => [Channel::WHATSAPP, 24, false],
            Channel::TELEGRAM => [Channel::TELEGRAM, null, true],
            Channel::WEBCHAT => [Channel::WEBCHAT, null, true],
        ];
    }

    #[DataProvider('windows')]
    public function test_the_chat_page_gets_the_channel_window_after_25_hours(string $channel, ?int $hours, bool $open): void
    {
        $this->customerWrites($channel, 'مرحبا');
        $this->travel(25)->hours();

        $contact = $this->asOwner()
            ->get('/chats/' . $this->customer($channel)->uuid)
            ->assertOk()
            ->viewData('page')['props']['contact'];

        $this->assertArrayHasKey('messaging_window_hours', $contact);
        $this->assertSame($hours, $contact['messaging_window_hours']);
        $this->assertSame($open, $contact['is_messaging_window_open']);
        // الوقت يصل على كل قناة: الواجهة لا تستنتج منه وحده أن النافذة مغلقة.
        $this->assertNotNull($contact['last_inbound_chat_created_at_iso']);
    }

    #[DataProvider('windows')]
    public function test_the_agent_reply_after_25_hours_follows_the_channel_window(string $channel, ?int $hours, bool $open): void
    {
        $this->customerWrites($channel, 'مرحبا');
        $this->travel(25)->hours();

        $text = 'ردّ بعد يوم ' . Str::random(6);
        $response = $this->asOwner()->post('/chats', [
            'uuid' => $this->customer($channel)->uuid,
            'message' => $text,
            'type' => 'text',
            'tempMessageId' => (string) Str::uuid(),
        ]);

        if ($open) {
            $response->assertOk();
            $this->assertContains($text, $this->deliveredTexts($channel), 'الردّ لم يصل المنصّة');

            return;
        }

        $response->assertStatus(422)->assertJsonPath(
            'message',
            __('Whatsapp does not allow sending messages 24 hours after they last messaged you. However, you can send them a template message')
        );
        $this->assertNotContains($text, $this->deliveredTexts($channel), 'ردٌّ خرج بعد إغلاق نافذة واتساب');
    }
}

<?php

namespace Tests\Feature\WebChat;

use Illuminate\Support\Str;

/**
 * الـ widget يعرض errors من الخادم كما هي (intake.ts)، ويطلب بـ ?lang=
 * (SetApiLanguage). بالعربية كانت الرسالة إنجليزية، وفيها القيمة الخام
 * «text» للنوع.
 */
class WidgetValidationLanguageTest extends WebChatTestCase
{
    private function sendEmpty(string $token, string $language)
    {
        return $this->postJson($this->url('messages') . '?lang=' . $language, [
            'client_message_id' => (string) Str::uuid(),
            'type' => 'text',
            'text' => '',
        ], ['X-Webchat-Token' => $token]);
    }

    public function test_an_arabic_visitor_gets_the_error_in_arabic(): void
    {
        [$token] = $this->openSession();

        $this->sendEmpty($token, 'ar')
            ->assertStatus(422)
            ->assertJsonPath('errors.text.0', 'حقل النص مطلوب عندما تكون قيمة النوع «نص».');
    }

    public function test_an_english_visitor_keeps_the_english_error(): void
    {
        [$token] = $this->openSession();

        $this->sendEmpty($token, 'en')
            ->assertStatus(422)
            ->assertJsonPath('errors.text.0', 'The text field is required when type is text.');
    }
}

<?php

namespace Tests\Feature\MobileApi;

/**
 * التطبيق يعرض حقل message وحده (StoreContactRequest::failedValidation)،
 * وهو أول رسالة validation. بـ Accept-Language: ar كانت تصل إنجليزية.
 */
class MobileArabicValidationTest extends MobileApiTestCase
{
    private function tooLongAddress(): array
    {
        return [
            'first_name' => 'سارة',
            'phone' => '+966501234567',
            'state' => str_repeat('x', 256),
            'zip' => str_repeat('1', 21),
        ];
    }

    public function test_an_arabic_app_gets_arabic_validation_messages(): void
    {
        $response = $this->postJson('/api/v1/contacts', $this->tooLongAddress(), ['Accept-Language' => 'ar'])
            ->assertStatus(400)
            ->assertJsonPath('errors.state.0', 'يجب ألا يزيد عدد أحرف حقل المنطقة على 255.')
            ->assertJsonPath('errors.zip.0', 'يجب ألا يزيد عدد أحرف حقل الرمز البريدي على 20.');

        $this->assertSame($response->json('errors.state.0'), $response->json('message'), 'التطبيق يعرض message وحده');
    }

    public function test_an_english_app_keeps_the_english_messages(): void
    {
        $this->postJson('/api/v1/contacts', $this->tooLongAddress(), ['Accept-Language' => 'en'])
            ->assertStatus(400)
            ->assertJsonPath('message', 'The state field must not be greater than 255 characters.')
            ->assertJsonPath('errors.zip.0', 'The zip field must not be greater than 20 characters.');
    }
}

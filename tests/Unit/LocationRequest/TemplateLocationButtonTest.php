<?php

namespace Tests\Unit\LocationRequest;

use App\Services\LocationRequest\TemplateLocationButton;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * زرّ «طلب الموقع» في القالب.
 *
 * Meta لا تقبل طلب الموقع داخل القالب، فالزرّ يصلها QUICK_REPLY عادياً،
 * ونحن نحمّله عند الإرسال payload محجوزاً نعرفه حين يضغطه العميل. هذه
 * الاختبارات تحرس الأجزاء النقيّة: قراءة الطلب، وإيجاد الزرّ في مكوّنات
 * Meta، وحقن الـ payload.
 */
class TemplateLocationButtonTest extends TestCase
{
    private function metadata(array $buttons): array
    {
        return ['components' => [
            ['type' => 'BODY', 'text' => 'Hi'],
            ['type' => 'BUTTONS', 'buttons' => $buttons],
        ]];
    }

    // ------------------------------------------------ قراءة طلب الإنشاء

    public function test_a_flagged_quick_reply_becomes_the_config(): void
    {
        $result = TemplateLocationButton::fromRequestButtons([
            ['type' => 'QUICK_REPLY', 'text' => 'Yes'],
            ['type' => 'QUICK_REPLY', 'text' => ' مشاركة الموقع ', 'location_request' => 'true', 'location_body' => ' شاركنا موقعك '],
        ], 'MARKETING');

        $this->assertNull($result['error']);
        $this->assertSame(['text' => 'مشاركة الموقع', 'body' => 'شاركنا موقعك'], $result['config']);
    }

    public function test_no_flagged_button_means_no_config(): void
    {
        $result = TemplateLocationButton::fromRequestButtons([
            ['type' => 'QUICK_REPLY', 'text' => 'Yes', 'location_request' => 'false'],
            ['type' => 'URL', 'text' => 'Open', 'url' => 'https://x.test'],
        ], 'UTILITY');

        $this->assertSame(['config' => null, 'error' => null, 'params' => []], $result);
        $this->assertSame(['config' => null, 'error' => null, 'params' => []], TemplateLocationButton::fromRequestButtons(null, 'UTILITY'));
    }

    public function test_authentication_templates_ignore_the_flag(): void
    {
        $result = TemplateLocationButton::fromRequestButtons([
            ['type' => 'QUICK_REPLY', 'text' => 'Share', 'location_request' => true, 'location_body' => 'Body'],
        ], 'AUTHENTICATION');

        $this->assertNull($result['config']);
        $this->assertNull($result['error']);
    }

    public static function invalidButtons(): array
    {
        $flag = fn (array $extra = []) => array_merge(['type' => 'QUICK_REPLY', 'text' => 'Share', 'location_request' => '1', 'location_body' => 'Body'], $extra);

        return [
            'two flagged buttons' => [[$flag(), $flag(['text' => 'Other'])], 'Only one location request button is allowed.'],
            'not a quick reply' => [[['type' => 'URL', 'text' => 'Share', 'url' => 'https://x.test', 'location_request' => true, 'location_body' => 'Body']], 'The location request button must be a quick reply.'],
            'empty label' => [[$flag(['text' => '   '])], 'The location request button text is required.'],
            'label over 25' => [[$flag(['text' => str_repeat('ب', 26)])], 'The location request button text may not be greater than :max characters.'],
            'empty body' => [[$flag(['location_body' => ' '])], 'The location request message is required.'],
            'body over 1024' => [[$flag(['location_body' => str_repeat('م', 1025)])], 'The location request message may not be greater than :max characters.'],
            'label used by another quick reply' => [[['type' => 'QUICK_REPLY', 'text' => 'share'], $flag()], 'The location request button text must differ from the other quick reply buttons.'],
        ];
    }

    #[DataProvider('invalidButtons')]
    public function test_invalid_requests_are_refused(array $buttons, string $error): void
    {
        $result = TemplateLocationButton::fromRequestButtons($buttons, 'MARKETING');

        $this->assertNull($result['config']);
        $this->assertSame($error, $result['error']);
    }

    public function test_limits_are_counted_in_characters_not_bytes(): void
    {
        $result = TemplateLocationButton::fromRequestButtons([
            ['type' => 'QUICK_REPLY', 'text' => str_repeat('ب', 25), 'location_request' => true, 'location_body' => str_repeat('م', 1024)],
        ], 'MARKETING');

        $this->assertNull($result['error']);
        $this->assertSame(25, mb_strlen($result['config']['text']));
    }

    // ------------------------------------------------ إيجاد الزرّ في مكوّنات Meta

    public function test_the_index_follows_metas_order_not_the_forms(): void
    {
        // createTemplate تقدّم أزرار QUICK_REPLY، وMeta تُرجع ترتيبها.
        $metadata = $this->metadata([
            ['type' => 'QUICK_REPLY', 'text' => 'Yes'],
            ['type' => 'QUICK_REPLY', 'text' => 'مشاركة الموقع'],
            ['type' => 'URL', 'text' => 'Open', 'url' => 'https://x.test'],
        ]);

        $this->assertSame(1, TemplateLocationButton::buttonIndex($metadata, 'مشاركة الموقع'));
        $this->assertSame(1, TemplateLocationButton::buttonIndex(json_encode($metadata), ' مشاركة الموقع '));
    }

    public function test_only_quick_replies_are_matched(): void
    {
        $metadata = $this->metadata([
            ['type' => 'URL', 'text' => 'Share', 'url' => 'https://x.test'],
        ]);

        $this->assertNull(TemplateLocationButton::buttonIndex($metadata, 'Share'));
        $this->assertNull(TemplateLocationButton::buttonIndex($this->metadata([]), 'Share'));
        $this->assertNull(TemplateLocationButton::buttonIndex('not json', 'Share'));
        $this->assertNull(TemplateLocationButton::buttonIndex(null, 'Share'));
    }

    public function test_component_type_is_read_case_insensitively(): void
    {
        $metadata = ['components' => [
            ['type' => 'buttons', 'buttons' => [['type' => 'quick_reply', 'text' => 'Share']]],
        ]];

        $this->assertSame(0, TemplateLocationButton::buttonIndex((object) json_decode(json_encode($metadata)), 'Share'));
    }

    // ------------------------------------------------ الـ payload

    public function test_payload_round_trip(): void
    {
        $uuid = '7b0a6c1e-2f3d-4a5b-8c9d-0e1f2a3b4c5d';
        $payload = TemplateLocationButton::payload($uuid);

        $this->assertSame('mnjz:location_request:' . $uuid, $payload);
        $this->assertSame($uuid, TemplateLocationButton::templateUuidFromPayload($payload));
        $this->assertTrue(TemplateLocationButton::isReservedPayload($payload));
    }

    public function test_foreign_payloads_are_not_ours(): void
    {
        foreach (['YES', '', null, 'mnjz:location_request:', 'mnjz:location_request:not-a-uuid', 'x mnjz:location_request:7b0a6c1e-2f3d-4a5b-8c9d-0e1f2a3b4c5d', ['a']] as $payload) {
            $this->assertNull(TemplateLocationButton::templateUuidFromPayload($payload));
            $this->assertFalse(TemplateLocationButton::isReservedPayload($payload));
        }
    }

    // ------------------------------------------------ الحقن

    public function test_inject_replaces_the_merchant_payload_at_the_same_index_only(): void
    {
        $content = [
            'name' => 'promo',
            'language' => ['code' => 'ar'],
            'components' => [
                ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Sara']]],
                ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => 0, 'parameters' => [['type' => 'payload', 'payload' => 'yes']]],
                ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => '1', 'parameters' => [['type' => 'payload', 'payload' => '+966500000001']]],
            ],
        ];

        $result = TemplateLocationButton::inject($content, 1, 'uuid-1');

        $this->assertSame('promo', $result['name']);
        $this->assertSame([
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Sara']]],
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => 0, 'parameters' => [['type' => 'payload', 'payload' => 'yes']]],
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => 1, 'parameters' => [['type' => 'payload', 'payload' => 'mnjz:location_request:uuid-1']]],
        ], $result['components']);
    }

    public function test_inject_adds_components_when_the_content_had_none(): void
    {
        $result = TemplateLocationButton::inject(['name' => 'promo', 'language' => ['code' => 'ar']], 0, 'u');

        $this->assertSame([
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => 0, 'parameters' => [['type' => 'payload', 'payload' => 'mnjz:location_request:u']]],
        ], $result['components']);
    }

    public function test_normalize_content_accepts_arrays_objects_and_json(): void
    {
        $array = ['name' => 'promo', 'language' => ['code' => 'ar']];

        $this->assertSame($array, TemplateLocationButton::normalizeContent($array));
        $this->assertSame($array, TemplateLocationButton::normalizeContent(json_decode(json_encode($array))));
        $this->assertSame($array, TemplateLocationButton::normalizeContent(json_encode($array)));
        $this->assertNull(TemplateLocationButton::normalizeContent('garbage'));
        $this->assertNull(TemplateLocationButton::normalizeContent(42));
        $this->assertNull(TemplateLocationButton::normalizeContent(null));
    }

    // ------------------------------------------------ التخزين

    public function test_encode_and_decode(): void
    {
        $config = ['text' => 'مشاركة الموقع', 'body' => 'شاركنا موقعك'];

        $this->assertSame('{"text":"مشاركة الموقع","body":"شاركنا موقعك"}', TemplateLocationButton::encode($config));
        $this->assertSame($config, TemplateLocationButton::decode(TemplateLocationButton::encode($config)));
        $this->assertNull(TemplateLocationButton::encode(null));
        $this->assertNull(TemplateLocationButton::decode(null));
        $this->assertNull(TemplateLocationButton::decode('{"text":""}'));
        $this->assertNull(TemplateLocationButton::decode('nope'));
    }
}

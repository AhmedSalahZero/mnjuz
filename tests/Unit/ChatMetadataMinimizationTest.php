<?php

namespace Tests\Unit;

use App\Helpers\ChatMetadataHelper;
use PHPUnit\Framework\TestCase;

/**
 * تقليص حمولة الويب هوك قبل حفظها في chats.metadata.
 *
 * ثلاثة أنواع — system و edit و revoke — كانت تسقط في الفرع الافتراضي فتُحفظ
 * خاماً بكل حقول الويب هوك (from و id و timestamp مع كل صف)، ولا تجد فرعاً
 * يعرضها فتظهر فقاعةً فارغة. الحمولات أدناه منسوخة حرفياً من قاعدة البيانات
 * الإنتاجية، لا مُختلَقة.
 *
 * reaction ليست منها: طُلب إبقاؤها بلا معالجة، ويحرس ذلك اختبار صريح أدناه.
 */
class ChatMetadataMinimizationTest extends TestCase
{
    // -------------------------------------------------------------- system

    public function test_system_keeps_the_body_and_the_new_number(): void
    {
        $out = ChatMetadataHelper::minimalPayloadForStorage([
            'from' => '966596771718',
            'id' => 'wamid.HBgMOTY2NTk2NzcxNzE4FQIAEhgJNTMzNjQ5OTc4AA==',
            'timestamp' => '1763646618',
            'type' => 'system',
            'system' => [
                'body' => 'User A changed from 966596771718 to 201273635016',
                'wa_id' => '201273635016',
                'type' => 'user_changed_number',
            ],
        ]);

        $this->assertSame([
            'type' => 'system',
            'system' => [
                'body' => 'User A changed from 966596771718 to 201273635016',
                'wa_id' => '201273635016',
                'type' => 'user_changed_number',
            ],
        ], $out);
    }

    // ---------------------------------------------------------------- edit

    /** @return array<string, mixed> */
    private function realEditPayload(): array
    {
        return [
            'from' => '966560294085',
            'to' => '966543553452',
            'id' => 'wamid.HBgMOTY2NTQzNTUzNDUyFQIAERgUMkE2RkE5NkQ1OUYwOEJDNjQyODcA',
            'to_user_id' => 'SA.1970102981059672',
            'timestamp' => '1784959284',
            'type' => 'edit',
            'edit' => [
                'original_message_id' => 'wamid.HBgMOTY2NTQzNTUzNDUyFQIAERgUMkFFMzgwNDE1MDA0MzBFODU2ODIA',
                'message' => ['type' => 'text', 'text' => ['body' => 'اهو']],
            ],
        ];
    }

    /** النصّ بعد التعديل هو المحتوى الوحيد المعروض، فيُحفظ كاملاً. */
    public function test_edit_keeps_the_new_message_body(): void
    {
        $out = ChatMetadataHelper::minimalPayloadForStorage($this->realEditPayload());

        $this->assertSame('اهو', $out['edit']['message']['text']['body']);
        $this->assertSame(
            'wamid.HBgMOTY2NTQzNTUzNDUyFQIAERgUMkFFMzgwNDE1MDA0MzBFODU2ODIA',
            $out['edit']['original_message_id']
        );
        $this->assertArrayNotHasKey('to_user_id', $out);
        $this->assertArrayNotHasKey('from', $out);
    }

    public function test_edit_without_a_message_block_keeps_what_exists(): void
    {
        $out = ChatMetadataHelper::minimalPayloadForStorage([
            'type' => 'edit',
            'edit' => ['original_message_id' => 'wamid.X'],
        ]);

        $this->assertSame(['type' => 'edit', 'edit' => ['original_message_id' => 'wamid.X']], $out);
    }

    // -------------------------------------------------------------- revoke

    public function test_revoke_keeps_only_the_original_message_id(): void
    {
        $out = ChatMetadataHelper::minimalPayloadForStorage([
            'from' => '966531291799',
            'from_user_id' => 'SA.1027825096659190',
            'id' => 'wamid.HBgMOTY2NTMxMjkxNzk5FQIAEhgUM0FBQThEMUQ5QzM1M0VFODM2N0YA',
            'timestamp' => '1785144274',
            'type' => 'revoke',
            'revoke' => [
                'original_message_id' => 'wamid.HBgMOTY2NTMxMjkxNzk5FQIAEhgUM0FDNTM1MjI0NEFEMjc2NzIzRkQA',
            ],
        ]);

        $this->assertSame([
            'type' => 'revoke',
            'revoke' => [
                'original_message_id' => 'wamid.HBgMOTY2NTMxMjkxNzk5FQIAEhgUM0FDNTM1MjI0NEFEMjc2NzIzRkQA',
            ],
        ], $out);
    }

    // --------------------------------------------------------- unsupported

    /**
     * رسالة لم تُرسل Meta محتواها (131051). الشكل منسوخ من صفّ إنتاجي
     * محفوظ قبل 2026-02-09 — حين كانت الحمولة تُحفظ خاماً — بأرقام مُبدَّلة.
     *
     * @return array<string, mixed>
     */
    private function unsupportedPayload(array $unsupported = ['type' => 'unknown']): array
    {
        return [
            'from' => '966500000001',
            'id' => 'wamid.HBgMOTY2NTAwMDAwMDAxFQIAEhgUQUFBQUFBQUFBQUFBQUFBQUFBQUEA',
            'timestamp' => '1770583147',
            'errors' => [$this->unsupportedError()],
            'type' => 'unsupported',
            'unsupported' => $unsupported,
        ];
    }

    /** @return array<string, mixed> */
    private function unsupportedError(): array
    {
        return [
            'code' => 131051,
            'title' => 'Message type unknown',
            'message' => 'Message type unknown',
            'error_data' => ['details' => 'Message type is currently not supported.'],
        ];
    }

    /**
     * ما تقوله Meta عمّا أرسله العميل يُحفظ في مفتاح مستقلّ على المستوى
     * الأول. لا يُحفظ داخل `unsupported`: التطبيق يستلم اليوم
     * `"unsupported": null`، والكائن مكانه قد يكسر نسخه القديمة.
     */
    public function test_unsupported_keeps_what_meta_says_the_customer_sent(): void
    {
        $out = ChatMetadataHelper::minimalPayloadForStorage($this->unsupportedPayload(['type' => 'video_note']));

        $this->assertSame([
            'type' => 'unsupported',
            'errors' => [$this->unsupportedError()],
            'unsupported_type' => 'video_note',
        ], $out);
    }

    /** حمولة بلا كتلة unsupported (كما في أغلب الصفوف القديمة) تبقى على شكلها. */
    public function test_unsupported_without_a_type_keeps_the_old_shape(): void
    {
        $payload = $this->unsupportedPayload();
        unset($payload['unsupported']);

        $this->assertSame([
            'type' => 'unsupported',
            'errors' => [$this->unsupportedError()],
        ], ChatMetadataHelper::minimalPayloadForStorage($payload));
    }

    /**
     * يُحفظ النوع نصّاً غير فارغ فقط — قيمة أخرى لا معنى لها في العرض.
     *
     * @dataProvider unusableUnsupportedTypes
     */
    public function test_an_unusable_unsupported_type_is_not_stored(mixed $unsupported): void
    {
        $payload = $this->unsupportedPayload();
        $payload['unsupported'] = $unsupported;

        $out = ChatMetadataHelper::minimalPayloadForStorage($payload);

        $this->assertSame(['type' => 'unsupported', 'errors' => [$this->unsupportedError()]], $out);
    }

    public static function unusableUnsupportedTypes(): array
    {
        return [
            'نصّ فارغ' => [['type' => '']],
            'مصفوفة' => [['type' => ['unknown']]],
            'رقم' => [['type' => 7]],
            'كتلة نصّية لا مصفوفة' => ['unknown'],
            'null' => [null],
        ];
    }

    // -------------------------------------------- ألّا ينكسر ما كان يعمل

    /**
     * كود إنتاجي: الأنواع التي كانت تُقلَّص قبل هذا التغيير يجب أن تخرج
     * كما كانت حرفاً بحرف.
     *
     * @dataProvider untouchedTypes
     */
    public function test_previously_handled_types_are_unchanged(array $payload, array $expected): void
    {
        $this->assertSame($expected, ChatMetadataHelper::minimalPayloadForStorage($payload));
    }

    public static function untouchedTypes(): array
    {
        return [
            'نصّ' => [
                ['from' => '9665', 'id' => 'wamid.A', 'timestamp' => '1', 'type' => 'text', 'text' => ['body' => 'مرحباً']],
                ['type' => 'text', 'text' => ['body' => 'مرحباً']],
            ],
            'موقع' => [
                [
                    'from' => '9665', 'id' => 'wamid.B', 'timestamp' => '1', 'type' => 'location',
                    'location' => ['latitude' => 21.48, 'longitude' => 39.19, 'name' => 'Ladyes', 'address' => 'جدة'],
                ],
                [
                    'type' => 'location',
                    'location' => ['latitude' => 21.48, 'longitude' => 39.19, 'name' => 'Ladyes', 'address' => 'جدة'],
                ],
            ],
            'زرّ' => [
                ['from' => '9665', 'id' => 'wamid.C', 'timestamp' => '1', 'type' => 'button', 'button' => ['text' => 'نعم', 'payload' => 'YES']],
                ['type' => 'button', 'button' => ['text' => 'نعم', 'payload' => 'YES']],
            ],
        ];
    }

    /**
     * نوع لم تعرفه Meta بعد يجب أن يبقى خاماً لا أن يُفقَد: الفرع الافتراضي
     * هو شبكة الأمان الوحيدة لما لم يُكتب له فرع.
     */
    public function test_a_genuinely_unknown_type_still_falls_through_untouched(): void
    {
        $payload = ['type' => 'order', 'order' => ['catalog_id' => '123'], 'from' => '9665'];

        $this->assertSame($payload, ChatMetadataHelper::minimalPayloadForStorage($payload));
    }

    /**
     * التفاعل بالإيموجي يبقى بلا معالجة بقرار صريح: يسقط في الفرع الافتراضي
     * فيُحفظ كما وصل. لو أُدرج له فرع يوماً فليكن بقرار لا بالسهو.
     */
    public function test_reactions_are_deliberately_left_unprocessed(): void
    {
        $payload = [
            'from' => '966564127797',
            'id' => 'wamid.HBgMOTY2NTY0MTI3Nzk3FQIAEhgWM0VCMEI1M0EyRjJERkJEREU3QjBBNwA=',
            'timestamp' => '1761642669',
            'type' => 'reaction',
            'reaction' => ['message_id' => 'wamid.PARENT', 'emoji' => '❤️'],
        ];

        $this->assertSame($payload, ChatMetadataHelper::minimalPayloadForStorage($payload));
    }

    public function test_payload_without_a_type_is_returned_untouched(): void
    {
        $payload = ['from' => '9665', 'id' => 'wamid.Z'];

        $this->assertSame($payload, ChatMetadataHelper::minimalPayloadForStorage($payload));
    }

    /** النسخ المفرّغة تبقى قابلة للترميز JSON — تُحفظ في عمود نصّي. */
    public function test_every_new_type_survives_a_json_round_trip(): void
    {
        foreach ([$this->realEditPayload()] as $payload) {
            $out = ChatMetadataHelper::minimalPayloadForStorage($payload);
            $encoded = json_encode($out, JSON_UNESCAPED_UNICODE);

            $this->assertIsString($encoded);
            $this->assertSame($out, json_decode($encoded, true));
        }
    }
}

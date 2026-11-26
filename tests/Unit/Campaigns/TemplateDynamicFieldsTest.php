<?php

namespace Tests\Unit\Campaigns;

use App\Services\TemplateDynamicFields;
use App\Traits\TemplateTrait;
use PHPUnit\Framework\TestCase;

/**
 * حقول جهة الاتصال المخصّصة («عدد الطلبات» مثلاً) متغيّراً ديناميكياً في
 * قالب واتساب: تُحفظ في الحملة «field:<اسم الحقل>»، وتُقرأ عند الإرسال من
 * contacts.metadata بمفتاح الاسم نفسه الذي يكتب به نموذج جهة الاتصال.
 *
 * بلا قاعدة بيانات: ما يُبنى لكل عميل قبل أن يذهب إلى Meta.
 */
class TemplateDynamicFieldsTest extends TestCase
{
    private object $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->builder = new class {
            use TemplateTrait;
        };
    }

    private function contact(mixed $metadata = null, array $attributes = []): object
    {
        return (object) array_merge([
            'first_name' => 'سارة',
            'last_name' => 'علي',
            'email' => 's@example.com',
            'phone' => '+966500000011',
            'metadata' => $metadata,
        ], $attributes);
    }

    private function dynamic(string $id): array
    {
        return ['type' => 'text', 'selection' => 'dynamic', 'value' => $id];
    }

    /** @return list<string> نصوص متغيّرات المتن كما تصل Meta. */
    private function bodyTexts(object $contact, array $ids): array
    {
        $template = $this->builder->buildTemplate('offer', 'ar', json_decode(json_encode([
            'body' => ['parameters' => array_map(fn ($id) => $this->dynamic($id), $ids)],
        ])), $contact);

        foreach ($template['components'] as $component) {
            if ($component['type'] === 'body') {
                return array_column($component['parameters'], 'text');
            }
        }

        return [];
    }

    public function test_a_custom_field_is_read_from_the_contact_metadata(): void
    {
        // contacts.metadata نصّ JSON في النموذج الحقيقي (لا cast).
        $this->assertSame('7', TemplateDynamicFields::resolve($this->contact('{"عدد الطلبات":"7","المدينة":"جدة"}'), 'field:عدد الطلبات'));
        $this->assertSame('جدة', TemplateDynamicFields::resolve($this->contact('{"عدد الطلبات":"7","المدينة":"جدة"}'), 'field:المدينة'));

        // ومصفوفة أو كائن حين يصل مفكوكاً.
        $this->assertSame('7', TemplateDynamicFields::resolve($this->contact(['عدد الطلبات' => '7']), 'field:عدد الطلبات'));
        $this->assertSame('7', TemplateDynamicFields::resolve($this->contact((object) ['عدد الطلبات' => '7']), 'field:عدد الطلبات'));

        $this->assertSame(['7', 'سارة'], $this->bodyTexts($this->contact('{"عدد الطلبات":"7"}'), ['field:عدد الطلبات', 'first name']));
    }

    /**
     * قرار المالك: حقل مخصّص فارغ يصل «-». رقم الجوال (بديل الحقول الأساسية)
     * لا معنى له مكان «عدد الطلبات».
     */
    public function test_an_empty_custom_field_is_sent_as_a_dash_not_the_phone(): void
    {
        $cases = [
            'empty string' => '{"عدد الطلبات":""}',
            'spaces only' => '{"عدد الطلبات":"   "}',
            'null value' => '{"عدد الطلبات":null}',
            'missing key' => '{"المدينة":"جدة"}',
            'empty array' => '{"عدد الطلبات":[]}',
            'no metadata' => null,
            'empty metadata' => '',
            'broken json' => '{not json',
        ];

        foreach ($cases as $case => $metadata) {
            $this->assertSame(['-'], $this->bodyTexts($this->contact($metadata), ['field:عدد الطلبات']), $case);
        }

        // جهة اتصال بلا خاصّية metadata إطلاقاً (كائنات الاختبارات القديمة).
        $withoutMetadata = (object) ['first_name' => 'سارة', 'phone' => '+966500000011'];
        $this->assertSame(['-'], $this->bodyTexts($withoutMetadata, ['field:عدد الطلبات']));
    }

    public function test_the_built_in_fields_keep_their_phone_fallback(): void
    {
        $this->assertSame(['+966500000011'], $this->bodyTexts($this->contact(null, ['email' => null]), ['email']));
    }

    /** القيم في JSON أرقام ومنطقيّات ومصفوفات (مربّع الاختيار، الاستيراد). */
    public function test_values_are_turned_into_text(): void
    {
        $contact = $this->contact(['count' => 12, 'zero' => 0, 'vip' => true, 'off' => false, 'tags' => ['أ', ' ', 'ب'], 'price' => 9.5]);

        $this->assertSame('12', TemplateDynamicFields::resolve($contact, 'field:count'));
        $this->assertSame('0', TemplateDynamicFields::resolve($contact, 'field:zero'), 'zero is a value, not empty');
        $this->assertSame('1', TemplateDynamicFields::resolve($contact, 'field:vip'));
        $this->assertSame('0', TemplateDynamicFields::resolve($contact, 'field:off'));
        $this->assertSame('أ, ب', TemplateDynamicFields::resolve($contact, 'field:tags'));
        $this->assertSame('9.5', TemplateDynamicFields::resolve($contact, 'field:price'));
    }

    /**
     * Meta ترفض متغيّراً فيه سطر جديد أو tab أو أكثر من أربع مسافات متتالية
     * (132018)، وحقل «نصّ طويل» يُكتب بأسطر.
     */
    public function test_line_breaks_tabs_and_runs_of_spaces_become_one_space(): void
    {
        $contact = $this->contact(['العنوان' => "  شارع الملك فهد\nحي العليا\r\n\tالرياض     12211  "]);

        $this->assertSame('شارع الملك فهد حي العليا الرياض 12211', TemplateDynamicFields::resolve($contact, 'field:العنوان'));
    }

    /** حقل باسم «email» لا يختلط بالبريد الأساسي: البادئة تفصل بينهما. */
    public function test_a_field_named_like_a_built_in_reads_the_field(): void
    {
        $contact = $this->contact(['email' => 'work@example.com', 'name' => 'اسم المتجر']);

        $this->assertSame('work@example.com', TemplateDynamicFields::resolve($contact, 'field:email'));
        $this->assertSame('s@example.com', TemplateDynamicFields::resolve($contact, 'email'));
        $this->assertSame('اسم المتجر', TemplateDynamicFields::resolve($contact, 'field:name'));
        $this->assertSame('سارة علي', TemplateDynamicFields::resolve($contact, 'name'));
    }

    /** الأساسية كما كانت تماماً في getParameters، والمجهول null كما كان. */
    public function test_built_in_ids_and_unknown_ids_are_unchanged(): void
    {
        $contact = $this->contact(null, ['email' => null]);

        $this->assertSame('سارة', TemplateDynamicFields::resolve($contact, 'first name'));
        $this->assertSame('علي', TemplateDynamicFields::resolve($contact, 'last name'));
        $this->assertSame('سارة علي', TemplateDynamicFields::resolve($contact, 'name'));
        $this->assertSame('+966500000011', TemplateDynamicFields::resolve($contact, 'phone'));
        $this->assertNull(TemplateDynamicFields::resolve($contact, 'email'));
        $this->assertNull(TemplateDynamicFields::resolve($contact, 'favourite color'));
        $this->assertNull(TemplateDynamicFields::resolve($contact, 'field:'));
        $this->assertNull(TemplateDynamicFields::resolve($contact, ''));

        $this->assertSame(['first name', 'last name', 'name', 'phone', 'email'], array_keys(TemplateDynamicFields::BUILT_IN));
        $this->assertSame('field:عدد الطلبات', TemplateDynamicFields::customId('عدد الطلبات'));
    }

    /** كل خانة نصّية في القالب: الترويسة، والمتن، والأزرار الثلاثة، وبطاقات الـ carousel. */
    public function test_a_custom_field_fills_every_text_slot_of_the_template(): void
    {
        $contact = $this->contact('{"رقم الطلب":"A-1001"}');
        $metadata = json_decode(json_encode([
            'header' => ['format' => 'TEXT', 'parameters' => [$this->dynamic('field:رقم الطلب')]],
            'body' => ['parameters' => [$this->dynamic('field:رقم الطلب')]],
            'buttons' => [
                ['type' => 'URL', 'text' => 'تتبّع', 'parameters' => [['type' => 'dynamic', 'value' => 'field:رقم الطلب']]],
                ['type' => 'COPY_CODE', 'text' => 'انسخ', 'parameters' => [['type' => 'dynamic', 'value' => 'field:رقم الطلب']]],
                ['type' => 'QUICK_REPLY', 'text' => 'استفسار', 'parameters' => [['type' => 'dynamic', 'value' => 'field:رقم الطلب']]],
            ],
        ]));

        $template = $this->builder->buildTemplate('order', 'ar', $metadata, $contact);

        $this->assertSame([
            ['type' => 'header', 'parameters' => [['type' => 'text', 'text' => 'A-1001']]],
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'A-1001']]],
            ['type' => 'button', 'sub_type' => 'url', 'index' => 0, 'parameters' => [['type' => 'text', 'text' => 'A-1001']]],
            ['type' => 'button', 'sub_type' => 'copy_code', 'index' => 1, 'parameters' => [['type' => 'coupon_code', 'coupon_code' => 'A-1001']]],
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => 2, 'parameters' => [['type' => 'payload', 'payload' => 'A-1001']]],
        ], $template['components']);
    }

    public function test_a_custom_field_fills_a_carousel_card_body(): void
    {
        $contact = $this->contact('{"المدينة":"جدة"}');
        $metadata = json_decode(json_encode([
            'body' => ['parameters' => []],
            'carousel' => ['format' => 'IMAGE', 'cards' => [[
                'card_index' => 0,
                'header' => ['type' => 'IMAGE', 'selection' => 'default', 'value' => 'https://cdn.example.com/1.jpg'],
                'body' => ['text' => 'فرعنا في {{1}}', 'parameters' => [$this->dynamic('field:المدينة')]],
                'buttons' => [],
            ]]],
        ]));

        $template = $this->builder->buildTemplate('cards', 'ar', $metadata, $contact);
        $carousel = collect($template['components'])->firstWhere('type', 'carousel');
        $body = collect($carousel['cards'][0]['components'])->firstWhere('type', 'body');

        $this->assertSame([['type' => 'text', 'text' => 'جدة']], $body['parameters']);
    }
}

<?php

namespace Tests\Feature\LocationRequest;

use App\Models\Template;
use Illuminate\Support\Str;
use Tests\Feature\MobileApi\MobileApiTestCase;

/**
 * تطبيق الجوال وزرّ «طلب الموقع» في القوالب.
 *
 * التطبيق لا ينشئ القوالب؛ يعرضها ويرسلها. فالمطلوب علامةٌ يعرف بها الزرّ
 * فلا يطلب له payload — إضافةً على الشكل القائم، فالنسخ المثبّتة لا تنكسر.
 */
class MobileTemplateLocationTest extends MobileApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // TemplateResource تنسّق updated_at بإعدادَي النظام هذين.
        \App\Models\Setting::create(['key' => 'date_format', 'value' => 'Y-m-d']);
        \App\Models\Setting::create(['key' => 'time_format', 'value' => 'H:i']);
    }

    private function template(?string $config): Template
    {
        return Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => (string) random_int(100000, 999999),
            'name' => 'delivery_offer',
            'category' => 'MARKETING',
            'language' => 'ar',
            'status' => 'APPROVED',
            'metadata' => json_encode(['name' => 'delivery_offer', 'components' => [
                ['type' => 'BODY', 'text' => 'مرحباً'],
                ['type' => 'BUTTONS', 'buttons' => [
                    ['type' => 'QUICK_REPLY', 'text' => 'نعم'],
                    ['type' => 'QUICK_REPLY', 'text' => 'مشاركة الموقع'],
                ]],
            ]], JSON_UNESCAPED_UNICODE),
            'location_request' => $config,
            'created_by' => $this->owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_the_campaign_template_flags_the_location_button(): void
    {
        $template = $this->template('{"text":"مشاركة الموقع","body":"شاركنا موقعك"}');

        $this->getJson('/api/v1/campaigns/templates/' . $template->uuid)
            ->assertOk()
            ->assertJsonPath('data.parameters.buttons.0.location_request', false)
            ->assertJsonPath('data.parameters.buttons.1.location_request', true)
            // الهيكل نفسه كما كان: النسخ القديمة ترسله فيُتجاهَل عند الإرسال.
            ->assertJsonPath('data.parameters.buttons.1.parameters', [['type' => 'static', 'value' => null]]);
    }

    public function test_a_template_without_the_button_flags_nothing(): void
    {
        $template = $this->template(null);

        $this->getJson('/api/v1/campaigns/templates/' . $template->uuid)
            ->assertOk()
            ->assertJsonPath('data.parameters.buttons.0.location_request', false)
            ->assertJsonPath('data.parameters.buttons.1.location_request', false);
    }

    public function test_the_template_list_says_which_templates_have_the_button(): void
    {
        $with = $this->template('{"text":"مشاركة الموقع","body":"شاركنا موقعك"}');
        $without = $this->template(null);

        $rows = collect($this->getJson('/api/v1/list-templates')->assertOk()->json('data'))->keyBy('uuid');

        $this->assertTrue($rows[(string) $with->uuid]['location_request']);
        $this->assertFalse($rows[(string) $without->uuid]['location_request']);
        // النصّ نفسه لا يخرج للتطبيق: لا حاجة له به.
        $this->assertArrayNotHasKey('body', (array) $rows[(string) $with->uuid]);
    }
}

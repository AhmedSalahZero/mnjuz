<?php

namespace Tests\Feature\LocationRequest;

use App\Http\Requests\MobileStoreCampaign;
use App\Http\Requests\StoreCampaign;
use App\Jobs\ProcessSingleCampaignLogJob;
use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\Template;
use App\Services\WhatsappService;
use Illuminate\Support\Str;
use Tests\Feature\Carousel\CarouselTestCase;

/**
 * إرسال قالب فيه زرّ «طلب الموقع».
 *
 * كل مسارات الإرسال تمرّ بـ WhatsappService::sendTemplateMessage، وهناك
 * يُحقن payload الزرّ المحجوز — مكان ما كتبه التاجر لهذا الزرّ إن كتب.
 * والقالب بلا الزرّ يصل Meta كما كان بالضبط.
 */
class TemplateLocationSendTest extends CarouselTestCase
{
    private function locationTemplate(string $label = 'مشاركة الموقع', ?string $storedLabel = null): Template
    {
        return Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '777',
            'name' => 'delivery_offer',
            'language' => 'ar',
            'category' => 'MARKETING',
            'status' => 'APPROVED',
            'metadata' => json_encode(['components' => [
                ['type' => 'BODY', 'text' => 'مرحباً {{1}}', 'example' => ['body_text' => [['سارة']]]],
                ['type' => 'BUTTONS', 'buttons' => [
                    ['type' => 'QUICK_REPLY', 'text' => 'نعم'],
                    ['type' => 'QUICK_REPLY', 'text' => $label],
                    ['type' => 'URL', 'text' => 'المتجر', 'url' => 'https://shop.test'],
                ]],
            ]], JSON_UNESCAPED_UNICODE),
            'location_request' => json_encode(['text' => $storedLabel ?? $label, 'body' => 'شاركنا موقعك يا {first_name}'], JSON_UNESCAPED_UNICODE),
            'created_by' => $this->owner->id,
        ]);
    }

    private function reserved(Template $template): string
    {
        return 'mnjz:location_request:' . $template->uuid;
    }

    private function sentTemplate(): array
    {
        $calls = $this->graphCalls('/2/messages');
        $this->assertCount(1, $calls);

        return $this->graphJson($calls[0])['template'];
    }

    private function buttonComponents(array $template): array
    {
        return array_values(array_filter($template['components'] ?? [], fn ($c) => $c['type'] === 'button'));
    }

    private function service(): WhatsappService
    {
        return new WhatsappService('t', 'v21.0', '1', '2', '3', $this->organization->id);
    }

    // ------------------------------------------------ المسارات

    public function test_sending_from_the_chat_overrides_the_merchant_payload(): void
    {
        $template = $this->locationTemplate();

        $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->from('/chats/' . $this->contact->uuid)
            ->post('/chat/' . $this->contact->uuid . '/send/template', [
                'template' => (string) $template->uuid,
                'header' => ['format' => null, 'parameters' => []],
                'body' => ['text' => 'مرحباً {{1}}', 'parameters' => [['type' => 'text', 'selection' => 'static', 'value' => 'سارة']]],
                'footer' => ['text' => null],
                'buttons' => [
                    ['type' => 'QUICK_REPLY', 'text' => 'نعم', 'parameters' => [['type' => 'static', 'value' => 'yes']]],
                    ['type' => 'QUICK_REPLY', 'text' => 'مشاركة الموقع', 'parameters' => [['type' => 'static', 'value' => 'typed-by-merchant']]],
                    ['type' => 'URL', 'text' => 'المتجر', 'parameters' => []],
                ],
            ])->assertRedirect()->assertSessionHas('status.type', 'success');

        $this->assertSame([
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => 0, 'parameters' => [['type' => 'payload', 'payload' => 'yes']]],
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => 1, 'parameters' => [['type' => 'payload', 'payload' => $this->reserved($template)]]],
        ], $this->buttonComponents($this->sentTemplate()));
    }

    public function test_a_campaign_send_carries_the_reserved_payload(): void
    {
        $template = $this->locationTemplate();
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'name' => 'Delivery',
            'status' => 'ongoing',
            'template_id' => $template->id,
            'contact_group_id' => 0,
            'metadata' => json_encode([
                'header' => ['format' => null, 'parameters' => []],
                'body' => ['text' => 'مرحباً {{1}}', 'parameters' => [['type' => 'text', 'selection' => 'dynamic', 'value' => 'first name']]],
                'footer' => ['text' => null],
                // حملة الويب الجديدة: زرّ الموقع بلا معاملات.
                'buttons' => [
                    ['type' => 'QUICK_REPLY', 'text' => 'نعم', 'value' => null, 'parameters' => [['type' => 'static', 'value' => 'yes']]],
                    ['type' => 'QUICK_REPLY', 'text' => 'مشاركة الموقع', 'value' => null, 'parameters' => []],
                    ['type' => 'URL', 'text' => 'المتجر', 'value' => 'https://shop.test', 'parameters' => []],
                ],
                'media' => null,
            ], JSON_UNESCAPED_UNICODE),
            'created_by' => $this->owner->id,
            'scheduled_at' => now(),
        ]);
        $log = CampaignLog::create(['campaign_id' => $campaign->id, 'contact_id' => $this->contact->id, 'status' => 'pending']);

        (new ProcessSingleCampaignLogJob($log))->handle();

        $sent = $this->sentTemplate();
        $this->assertSame([['type' => 'text', 'text' => 'Sara']], collect($sent['components'])->firstWhere('type', 'body')['parameters']);
        $this->assertSame([
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => 0, 'parameters' => [['type' => 'payload', 'payload' => 'yes']]],
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => 1, 'parameters' => [['type' => 'payload', 'payload' => $this->reserved($template)]]],
        ], $this->buttonComponents($sent));
        $this->assertSame('success', $log->fresh()->status);
    }

    public function test_content_without_components_gains_the_button(): void
    {
        // تطبيق الجوال والـ API قد يرسلان {name, language} فقط.
        $template = $this->locationTemplate();

        $this->service()->sendTemplateMessage($this->contact->uuid, ['name' => 'delivery_offer', 'language' => ['code' => 'ar']], $this->owner->id);

        $this->assertSame([
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => 1, 'parameters' => [['type' => 'payload', 'payload' => $this->reserved($template)]]],
        ], $this->buttonComponents($this->sentTemplate()));
    }

    public function test_a_campaign_looks_the_template_up_once_per_service(): void
    {
        $template = $this->locationTemplate();
        $service = $this->service();

        \DB::enableQueryLog();
        for ($i = 0; $i < 3; $i++) {
            $service->sendTemplateMessage($this->contact->uuid, ['name' => 'delivery_offer', 'language' => ['code' => 'ar']], $this->owner->id);
        }
        $lookups = array_filter(\DB::getQueryLog(), fn ($q) => str_contains($q['query'], '`location_request` is not null'));
        \DB::disableQueryLog();

        $this->assertCount(1, $lookups);
        $calls = $this->graphCalls('/2/messages');
        $this->assertCount(3, $calls);
        foreach ($calls as $call) {
            $this->assertSame($this->reserved($template), $this->buttonComponents($this->graphJson($call)['template'])[0]['parameters'][0]['payload']);
        }
    }

    public function test_a_label_that_no_longer_matches_injects_nothing(): void
    {
        // غيّر التاجر نصّ الزرّ من WhatsApp Manager: لا نخمّن أيّ زرّ هو.
        $this->locationTemplate('نص آخر', 'مشاركة الموقع');
        $content = ['name' => 'delivery_offer', 'language' => ['code' => 'ar']];

        $this->service()->sendTemplateMessage($this->contact->uuid, $content, $this->owner->id);

        $this->assertSame($content, $this->sentTemplate());
    }

    public function test_another_organizations_template_with_the_same_name_is_ignored(): void
    {
        $template = $this->locationTemplate();
        $other = \App\Models\Organization::factory()->create(['created_by' => $this->owner->id]);
        $template->forceFill(['organization_id' => $other->id])->save();
        $content = ['name' => 'delivery_offer', 'language' => ['code' => 'ar']];

        $this->service()->sendTemplateMessage($this->contact->uuid, $content, $this->owner->id);

        $this->assertSame($content, $this->sentTemplate());
    }

    public function test_a_template_without_the_button_reaches_meta_unchanged(): void
    {
        $this->makeStandardTemplate();
        $content = [
            'name' => 'standard_promo',
            'language' => ['code' => 'ar'],
            'components' => [
                ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => '0', 'parameters' => [['type' => 'payload', 'payload' => 'yes']]],
            ],
        ];

        $this->service()->sendTemplateMessage($this->contact->uuid, $content, $this->owner->id);

        $calls = $this->graphCalls('/2/messages');
        $this->assertSame(
            json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            json_encode($this->graphJson($calls[0])['template'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    // ------------------------------------------------ حفظ الحملة

    private function campaignInput(Template $template, array $locationParameters): array
    {
        return [
            'name' => 'Delivery',
            'template' => (string) $template->uuid,
            'contacts' => 'all',
            'skip_schedule' => true,
            'header' => ['format' => null, 'parameters' => []],
            'body' => ['text' => 'مرحباً {{1}}', 'parameters' => [['type' => 'text', 'selection' => 'static', 'value' => 'سارة']]],
            'footer' => ['text' => null],
            'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'نعم', 'parameters' => [['type' => 'static', 'value' => 'yes']]],
                ['type' => 'QUICK_REPLY', 'text' => 'مشاركة الموقع', 'parameters' => $locationParameters],
                ['type' => 'URL', 'text' => 'المتجر', 'parameters' => []],
            ],
        ];
    }

    public function test_a_campaign_saves_without_a_payload_for_the_location_button(): void
    {
        $template = $this->locationTemplate();

        $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->post('/campaigns', $this->campaignInput($template, [['type' => 'static', 'value' => null]]), ['Accept' => 'application/json'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Campaign::count());
    }

    public function test_other_quick_replies_still_require_their_payload(): void
    {
        $template = $this->locationTemplate();
        session(['current_organization' => $this->organization->id]);

        $rules = StoreCampaign::create('/campaigns', 'POST', $this->campaignInput($template, [['type' => 'static', 'value' => null]]))->rules();

        $this->assertSame('required|max:25', $rules['buttons.0.parameters.0.value']);
        $this->assertSame('nullable|max:25', $rules['buttons.1.parameters.0.value']);
    }

    public function test_the_mobile_campaign_request_relaxes_the_same_button(): void
    {
        $template = $this->locationTemplate();
        $this->owner->forceFill(['current_mobile_organization_id' => $this->organization->id])->save();

        $request = MobileStoreCampaign::create('/api/v1/campaigns', 'POST', $this->campaignInput($template, [['type' => 'static', 'value' => null]]));
        $request->setUserResolver(fn () => $this->owner);

        $rules = $request->rules();

        $this->assertSame('required|max:25', $rules['buttons.0.parameters.0.value']);
        $this->assertSame('nullable|max:25', $rules['buttons.1.parameters.0.value']);
    }

    public function test_a_template_without_the_button_keeps_the_old_rules(): void
    {
        $template = $this->makeStandardTemplate();
        session(['current_organization' => $this->organization->id]);

        $rules = StoreCampaign::create('/campaigns', 'POST', [
            'template' => (string) $template->uuid,
            'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Yes', 'parameters' => [['type' => 'static', 'value' => null]]]],
        ])->rules();

        $this->assertSame('required|max:25', $rules['buttons.0.parameters.0.value']);
    }
}

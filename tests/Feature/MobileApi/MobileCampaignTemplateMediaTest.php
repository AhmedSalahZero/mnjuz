<?php

namespace Tests\Feature\MobileApi;

use App\Models\Campaign;
use App\Models\ChatMedia;
use App\Models\Contact;
use App\Models\Template;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakesTemplateMedia;

/** ملف القالب في حملة تطبيق الجوال: إضافة لا تمسّ النسخ المنشورة. */
class MobileCampaignTemplateMediaTest extends MobileApiTestCase
{
    use FakesTemplateMedia;

    protected function planMetadata(): array
    {
        return parent::planMetadata() + ['campaign_limit' => 5];
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->fakeTemplateCdn();
        $this->cdn['sale.mp4'] = [200, $this->mp4()];
        Contact::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'first_name' => 'عميل',
            'phone' => '+966512345678',
            'created_by' => $this->owner->id,
        ]);
    }

    private function videoTemplate(?string $handle): Template
    {
        return $this->mediaHeaderTemplate($this->organization->id, $this->owner->id, 'VIDEO', $handle);
    }

    private function payload(Template $template): array
    {
        return [
            'name' => 'عرض الجمعة',
            'template' => (string) $template->uuid,
            'contacts' => 'all',
            'skip_schedule' => true,
            'header' => ['format' => 'VIDEO', 'parameters' => [['type' => 'VIDEO', 'selection' => 'template']]],
        ];
    }

    private function parameterOf(Template $template): array
    {
        return $this->getJson('/api/v1/campaigns/templates/' . $template->uuid)->assertOk()->json('data.parameters.header.parameters.0');
    }

    public function test_the_skeleton_says_the_template_file_is_ready_and_keeps_the_old_fields(): void
    {
        $url = $this->cdnUrl('sale.mp4');

        $this->assertSame([
            'type' => 'VIDEO',
            'selection' => 'upload',
            'value' => null,
            'example_url' => $url,
            'template_media' => ['available' => true, 'url' => $url],
        ], $this->parameterOf($this->videoTemplate($url)));
    }

    public function test_a_template_without_a_usable_file_says_so(): void
    {
        $this->assertSame(['available' => false, 'url' => null], $this->parameterOf($this->videoTemplate('4::dmlkZW8='))['template_media']);
        $this->assertSame(['available' => false, 'url' => null], $this->parameterOf($this->videoTemplate(null))['template_media']);
    }

    public function test_a_json_campaign_uses_the_template_file(): void
    {
        $this->postJson('/api/v1/campaigns', $this->payload($this->videoTemplate($this->cdnUrl('sale.mp4'))))->assertOk();

        $parameter = json_decode(Campaign::sole()->metadata, true)['header']['parameters'][0];
        $this->assertSame('template', $parameter['selection']);
        $this->assertSame(ChatMedia::sole()->path, $parameter['value']);
    }

    /** multipart يصل فيه كل شيء نصّاً. */
    public function test_a_multipart_campaign_uses_the_template_file(): void
    {
        $payload = $this->payload($this->videoTemplate($this->cdnUrl('sale.mp4')));
        $payload['skip_schedule'] = '1';
        $payload['header']['parameters'][0]['value'] = '';

        $this->post('/api/v1/campaigns', $payload, ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(1, Campaign::count());
    }

    public function test_a_file_that_cannot_be_copied_uses_the_mobile_envelope(): void
    {
        $this->cdn['sale.mp4'] = [403, ''];

        $this->postJson('/api/v1/campaigns', $this->payload($this->videoTemplate($this->cdnUrl('sale.mp4'))))
            ->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('statusCode', 400)
            ->assertJsonValidationErrors('header.parameters.0.value', 'errors');

        $this->assertSame(0, Campaign::count());
    }
}

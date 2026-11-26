<?php

namespace Tests\Feature\Templates;

use App\Models\Organization;
use App\Models\Template;
use Illuminate\Support\Str;
use Tests\Feature\Carousel\CarouselTestCase;

/**
 * GET /templates/{uuid} (صفحة التعديل وفرع الـ JSON) كان يبحث بالـ uuid وحده،
 * فيقرأ مستخدمُ أيّ منشأة قالبَ منشأة أخرى كاملاً إن عرف الـ uuid. التعديل
 * والحذف كانا مقيّدين بالمنشأة، والقراءة وحدها مفتوحة.
 */
class TemplateDetailScopingTest extends CarouselTestCase
{
    private function asOwner()
    {
        return $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id]);
    }

    private function foreignTemplate(): Template
    {
        $other = Organization::factory()->create(['created_by' => $this->owner->id]);

        return Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $other->id,
            'meta_id' => '777001',
            'name' => 'foreign_secret_offer',
            'language' => 'ar',
            'category' => 'MARKETING',
            'status' => 'APPROVED',
            'metadata' => json_encode([
                'name' => 'foreign_secret_offer',
                'language' => 'ar',
                'category' => 'MARKETING',
                'components' => [['type' => 'BODY', 'text' => 'Secret discount for VIP clients']],
            ]),
            'location_request' => json_encode(['text' => 'Share location', 'body' => 'Foreign location body']),
            'created_by' => $this->owner->id,
        ]);
    }

    private function assertLeaksNothing(string $content): void
    {
        $this->assertStringNotContainsString('foreign_secret_offer', $content);
        $this->assertStringNotContainsString('Secret discount for VIP clients', $content);
        $this->assertStringNotContainsString('Foreign location body', $content);
    }

    public function test_the_json_details_of_another_organizations_template_are_not_found(): void
    {
        $template = $this->foreignTemplate();

        $response = $this->asOwner()->getJson('/templates/' . $template->uuid);

        $response->assertNotFound();
        $this->assertLeaksNothing($response->getContent());
    }

    public function test_the_editor_for_another_organizations_template_is_not_found(): void
    {
        $template = $this->foreignTemplate();

        $response = $this->asOwner()->get('/templates/' . $template->uuid);

        $response->assertNotFound();
        $this->assertLeaksNothing($response->getContent());
    }

    public function test_the_own_template_still_opens_in_json_and_in_the_editor(): void
    {
        $template = $this->makeStandardTemplate();

        $this->asOwner()
            ->getJson('/templates/' . $template->uuid)
            ->assertOk()
            ->assertJsonPath('uuid', (string) $template->uuid)
            ->assertJsonPath('name', 'standard_promo');

        $this->asOwner()
            ->get('/templates/' . $template->uuid)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('User/Templates/Edit')
                ->where('template.uuid', (string) $template->uuid));
    }

    public function test_an_unknown_uuid_is_not_found(): void
    {
        $uuid = (string) Str::uuid();

        $this->asOwner()->getJson('/templates/' . $uuid)->assertNotFound();
        $this->asOwner()->get('/templates/' . $uuid)->assertNotFound();
    }

    public function test_a_deleted_own_template_is_not_found(): void
    {
        $template = $this->makeStandardTemplate();
        $template->delete();

        $this->asOwner()->getJson('/templates/' . $template->uuid)->assertNotFound();
        $this->asOwner()->get('/templates/' . $template->uuid)->assertNotFound();
    }

    /** المسارات الأخرى تحت /templates لا تمرّ بالتفاصيل: القائمة والمزامنة كما هي. */
    public function test_the_list_still_shows_only_own_templates(): void
    {
        $this->makeStandardTemplate();
        $this->foreignTemplate();

        $response = $this->asOwner()->getJson('/templates');

        $response->assertOk();
        $this->assertStringContainsString('standard_promo', $response->getContent());
        $this->assertLeaksNothing($response->getContent());
    }
}

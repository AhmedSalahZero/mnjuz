<?php

namespace Tests\Feature\Chat;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;

/**
 * خيار «أول من يرد يستلم المحادثة» في إعدادات التذاكر.
 *
 * طلبه تاجر واحد، فيبقى مطفأً لكل منشأة لم تفعّله: لا يُكتب مفتاحه حتى يُفعَّل
 * (الصفحة ترسل كل حقولها مع كل حفظ)، وصفحة قديمة لا ترسله لا تمحو ما حُفظ.
 */
class ConversationOwnershipSettingsTest extends FlowBuilderTestCase
{
    /** @return array<string, mixed> */
    private function metadata(): array
    {
        return json_decode((string) $this->organization->fresh()->metadata, true) ?: [];
    }

    private function ticketForm(array $overrides = []): array
    {
        return array_merge([
            'active' => true,
            'assignment_mode' => 'shared',
            'auto_assignment' => false,
            'reassign_reopened_chats' => false,
            'allow_agents_to_view_all_chats' => false,
            'encrypt_contacts_for_agents' => false,
            'rating_survey_active' => false,
            'rating_survey_message' => '',
            'rating_survey_button_label' => '',
            'rating_survey_cooldown_days' => 30,
        ], $overrides);
    }

    private function asOwner(): static
    {
        return $this->actingAs($this->owner, 'user')
            ->withSession(['current_organization' => $this->organization->id]);
    }

    public function test_the_option_is_off_by_default(): void
    {
        $props = $this->asOwner()->get('/settings/tickets')->assertOk()->viewData('page')['props'];

        $this->assertFalse($props['claimOnReply']);
    }

    public function test_saving_other_settings_never_creates_the_key(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm())->assertOk();
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['claim_on_reply' => false]))->assertOk();

        $this->assertArrayNotHasKey('claim_on_reply', $this->metadata()['tickets']);
    }

    public function test_the_owner_turns_it_on_and_off(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['claim_on_reply' => true]))->assertOk();
        $this->assertTrue($this->metadata()['tickets']['claim_on_reply']);
        $this->assertTrue($this->asOwner()->get('/settings/tickets')->viewData('page')['props']['claimOnReply']);

        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['claim_on_reply' => false]))->assertOk();
        $this->assertFalse($this->metadata()['tickets']['claim_on_reply']);
    }

    /** التطبيق والصفحات القديمة ترسل القيم المنطقية نصّاً أحياناً. */
    public function test_string_booleans_are_read_as_booleans(): void
    {
        $this->asOwner()->post('/settings/tickets', $this->ticketForm(['claim_on_reply' => '1']))->assertSuccessful();
        $this->assertTrue($this->metadata()['tickets']['claim_on_reply']);

        $this->asOwner()->post('/settings/tickets', $this->ticketForm(['claim_on_reply' => '0']))->assertSuccessful();
        $this->assertFalse($this->metadata()['tickets']['claim_on_reply']);
    }

    public function test_a_page_opened_before_the_option_existed_keeps_it(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['claim_on_reply' => true]))->assertOk();

        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm())->assertOk();

        $this->assertTrue($this->metadata()['tickets']['claim_on_reply']);
    }

    public function test_saving_drops_the_cached_settings(): void
    {
        Cache::put("org_settings_{$this->organization->id}", json_decode('{"tickets":{"active":false}}'), 1800);

        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['claim_on_reply' => true]))->assertOk();

        $this->assertNull(Cache::get("org_settings_{$this->organization->id}"));
    }

    public function test_an_agent_cannot_change_it(): void
    {
        $agent = User::factory()->create(['role' => 'user']);
        Team::factory()->create(['user_id' => $agent->id, 'organization_id' => $this->organization->id, 'role' => 'agent', 'created_by' => $this->owner->id]);

        $this->actingAs($agent, 'user')
            ->withSession(['current_organization' => $this->organization->id])
            ->postJson('/settings/tickets', $this->ticketForm(['claim_on_reply' => true]))
            ->assertForbidden();

        $this->assertArrayNotHasKey('claim_on_reply', $this->metadata()['tickets'] ?? []);
    }

    public function test_a_non_boolean_value_is_rejected(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['claim_on_reply' => 'maybe']))->assertStatus(422);

        $this->assertArrayNotHasKey('claim_on_reply', $this->metadata()['tickets'] ?? []);
    }
}

<?php

namespace Tests\Feature\Chat;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;

/**
 * خيار «منع ردّين في الوقت نفسه» (chat.reply_lock) في إعدادات التذاكر.
 *
 * طلبه تاجر واحد، فيبقى مطفأً لكل منشأة لم تفعّله: لا يُكتب مفتاحه حتى يُفعَّل
 * (الصفحة ترسل كل حقولها مع كل حفظ)، وصفحة قديمة لا ترسله لا تمحو ما حُفظ.
 * ويعمل في كل الأوضاع، والتذاكر نفسها مطفأة أيضاً.
 */
class ReplyLockSettingsTest extends FlowBuilderTestCase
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
            'assignment_mode' => 'auto',
            'auto_assignment' => true,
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

        $this->assertFalse($props['replyLock']);
        // الوصف يقول متى يُفتح الصندوق: من مدّة الحجز نفسها لا رقماً في الصفحة.
        $this->assertSame(\App\Services\Chat\ReplyLock::TTL_SECONDS, $props['replyLockSeconds']);
    }

    public function test_saving_other_settings_never_creates_the_key(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm())->assertOk();
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['reply_lock' => false]))->assertOk();

        $this->assertArrayNotHasKey('reply_lock', $this->metadata()['chat'] ?? []);
    }

    public function test_the_owner_turns_it_on_and_off_in_any_mode(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['reply_lock' => true]))->assertOk();
        $this->assertTrue($this->metadata()['chat']['reply_lock']);
        $this->assertTrue($this->asOwner()->get('/settings/tickets')->viewData('page')['props']['replyLock']);

        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['reply_lock' => false]))->assertOk();
        $this->assertFalse($this->metadata()['chat']['reply_lock']);
        $this->assertFalse($this->asOwner()->get('/settings/tickets')->viewData('page')['props']['replyLock']);
    }

    public function test_it_is_saved_with_ticketing_off(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['active' => false, 'reply_lock' => true]))->assertOk();

        $this->assertTrue($this->metadata()['chat']['reply_lock']);
    }

    /** التطبيق والصفحات القديمة ترسل القيم المنطقية نصّاً أحياناً. */
    public function test_string_booleans_are_read_as_booleans(): void
    {
        $this->asOwner()->post('/settings/tickets', $this->ticketForm(['reply_lock' => '1']))->assertSuccessful();
        $this->assertTrue($this->metadata()['chat']['reply_lock']);

        $this->asOwner()->post('/settings/tickets', $this->ticketForm(['reply_lock' => '0']))->assertSuccessful();
        $this->assertFalse($this->metadata()['chat']['reply_lock']);
    }

    public function test_a_page_opened_before_the_option_existed_keeps_it(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['reply_lock' => true]))->assertOk();

        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm())->assertOk();

        $this->assertTrue($this->metadata()['chat']['reply_lock']);
    }

    public function test_the_other_chat_settings_are_kept(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['always_wide_composer' => true]))->assertOk();

        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['reply_lock' => true]))->assertOk();

        $this->assertTrue($this->metadata()['chat']['always_wide_composer']);
        $this->assertTrue($this->metadata()['chat']['reply_lock']);
    }

    public function test_saving_drops_the_cached_settings(): void
    {
        Cache::put("org_settings_{$this->organization->id}", json_decode('{"chat":{"reply_lock":false}}'), 1800);

        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['reply_lock' => true]))->assertOk();

        $this->assertNull(Cache::get("org_settings_{$this->organization->id}"));
    }

    public function test_an_agent_cannot_change_it(): void
    {
        $agent = User::factory()->create(['role' => 'user']);
        Team::factory()->create(['user_id' => $agent->id, 'organization_id' => $this->organization->id, 'role' => 'agent', 'created_by' => $this->owner->id]);

        $this->actingAs($agent, 'user')
            ->withSession(['current_organization' => $this->organization->id])
            ->postJson('/settings/tickets', $this->ticketForm(['reply_lock' => true]))
            ->assertForbidden();

        $this->assertArrayNotHasKey('reply_lock', $this->metadata()['chat'] ?? []);
    }

    public function test_a_non_boolean_value_is_rejected(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['reply_lock' => 'maybe']))->assertStatus(422);

        $this->assertArrayNotHasKey('reply_lock', $this->metadata()['chat'] ?? []);
    }
}

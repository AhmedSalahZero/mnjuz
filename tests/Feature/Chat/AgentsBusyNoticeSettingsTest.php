<?php

namespace Tests\Feature\Chat;

use App\Models\Team;
use App\Models\User;
use App\Services\Chat\AgentsBusyNotice;
use App\Support\OrganizationRole;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;

/**
 * إعداد «كل الموظفين مشغولون» في صفحة إعدادات التذاكر (/settings/tickets).
 *
 * مطفأ افتراضياً فلا يتغيّر شيء عند أي منشأة. يُكتب فقط ما أرسلته الصفحة:
 * صفحة فُتحت قبل إضافة الخيار لا ترسله، فيبقى المحفوظ كما هو.
 */
class AgentsBusyNoticeSettingsTest extends FlowBuilderTestCase
{
    public function test_the_page_shows_the_option_off_with_the_default_text(): void
    {
        $props = $this->ticketSettingsProps()['busyNotice'];

        $this->assertFalse($props['active']);
        // النص الافتراضي يُعرض placeholder ولا يُملأ في الخانة، فلا يُحفظ نصّاً للتاجر.
        $this->assertSame('', $props['message']);
        $this->assertSame(AgentsBusyNotice::DEFAULT_MESSAGE, $props['default_message']);
        $this->assertSame(1, $props['max_open']);
        $this->assertSame(AgentsBusyNotice::MAX_OPEN_LIMIT, $props['max_open_limit']);
        $this->assertSame(AgentsBusyNotice::ACTIVE_WINDOW_MINUTES, $props['window_minutes']);
    }

    public function test_the_owner_turns_it_on_with_a_message_and_a_limit(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm([
            'busy_notice_active' => true,
            'busy_notice_message' => '  موظفونا مشغولون، نعود إليك قريباً  ',
            'busy_notice_max_open' => 3,
        ]))->assertOk();

        $this->assertSame(
            ['active' => true, 'message' => 'موظفونا مشغولون، نعود إليك قريباً', 'max_open' => 3],
            $this->metadata()['tickets']['busy_notice']
        );

        $props = $this->ticketSettingsProps()['busyNotice'];
        $this->assertTrue($props['active']);
        $this->assertSame('موظفونا مشغولون، نعود إليك قريباً', $props['message']);
        $this->assertSame(3, $props['max_open']);
    }

    public function test_turning_it_off_keeps_the_text_and_the_limit(): void
    {
        $this->storeNotice(['active' => true, 'message' => 'نص التاجر', 'max_open' => 4]);

        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['busy_notice_active' => false]))->assertOk();

        $this->assertSame(['active' => false, 'message' => 'نص التاجر', 'max_open' => 4], $this->metadata()['tickets']['busy_notice']);
    }

    /** صفحة فُتحت قبل إضافة الخيار: لا ترسله، فلا يُعاد للافتراضي. */
    public function test_a_page_opened_before_the_option_existed_keeps_it(): void
    {
        $this->storeNotice(['active' => true, 'message' => 'نص التاجر', 'max_open' => 2]);

        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm())->assertOk();

        $this->assertSame(['active' => true, 'message' => 'نص التاجر', 'max_open' => 2], $this->metadata()['tickets']['busy_notice']);
    }

    /** النص الفارغ يُحفظ فارغاً، والإرسال يستعمل النص الافتراضي. */
    public function test_an_empty_message_falls_back_to_the_default_text(): void
    {
        $this->storeNotice(['active' => true, 'message' => 'نص قديم', 'max_open' => 1]);

        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['busy_notice_message' => '']))->assertOk();

        $this->assertSame('', $this->metadata()['tickets']['busy_notice']['message']);
        $props = $this->ticketSettingsProps()['busyNotice'];
        $this->assertSame('', $props['message']);
        $this->assertSame(AgentsBusyNotice::DEFAULT_MESSAGE, $props['default_message']);
    }

    /**
     * الصفحة ترسل حقول الخاصية مع أي مفتاح فيها. منشأة لم تفعّلها قطّ لا
     * يُكتب لها شيء: وجود الإعداد يجعل تقرير الأداء يقرأ metadata الرسائل.
     */
    public function test_saving_other_ticket_settings_never_creates_the_option(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm([
            'active' => true,
            'assignment_mode' => 'auto',
            'busy_notice_active' => false,
            'busy_notice_message' => '',
            'busy_notice_max_open' => 1,
        ]))->assertOk();

        $tickets = $this->metadata()['tickets'];
        $this->assertSame('auto', $tickets['assignment_mode']);
        $this->assertArrayNotHasKey('busy_notice', $tickets);
    }

    /** ومنشأة فعّلتها ثم أطفأتها يبقى إعدادها: رسائلها القديمة معلّمة في التقرير. */
    public function test_turning_it_off_after_using_it_keeps_the_setting(): void
    {
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['busy_notice_active' => true]))->assertOk();
        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm(['busy_notice_active' => false]))->assertOk();

        $this->assertFalse($this->metadata()['tickets']['busy_notice']['active']);
    }

    /** @dataProvider invalidValues */
    public function test_invalid_values_are_refused_and_nothing_is_saved(array $values, string $field): void
    {
        $this->storeNotice(['active' => false, 'message' => 'نص التاجر', 'max_open' => 2]);

        $this->asOwner()
            ->postJson('/settings/tickets', $this->ticketForm($values + ['active' => true]))
            ->assertStatus(422)
            ->assertJsonValidationErrors($field);

        $metadata = $this->metadata();
        $this->assertSame(['active' => false, 'message' => 'نص التاجر', 'max_open' => 2], $metadata['tickets']['busy_notice']);
        $this->assertFalse((bool) ($metadata['tickets']['active'] ?? false), 'the rest of the form was saved anyway');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function invalidValues(): array
    {
        return [
            'limit zero' => [['busy_notice_max_open' => 0], 'busy_notice_max_open'],
            'limit above the maximum' => [['busy_notice_max_open' => AgentsBusyNotice::MAX_OPEN_LIMIT + 1], 'busy_notice_max_open'],
            'limit not a number' => [['busy_notice_max_open' => 'many'], 'busy_notice_max_open'],
            'message too long' => [['busy_notice_message' => str_repeat('م', 4097)], 'busy_notice_message'],
            'switch not a boolean' => [['busy_notice_active' => 'maybe'], 'busy_notice_active'],
        ];
    }

    /** نموذج عادي (لا JSON) يرسل "1" و"0" نصّاً: تُحفظ قيمة منطقية. */
    public function test_string_switch_values_are_saved_as_booleans(): void
    {
        $this->asOwner()->post('/settings/tickets', $this->ticketForm(['busy_notice_active' => '1', 'busy_notice_max_open' => '3']));
        $this->assertSame(true, $this->metadata()['tickets']['busy_notice']['active']);
        $this->assertSame(3, $this->metadata()['tickets']['busy_notice']['max_open']);

        $this->asOwner()->post('/settings/tickets', $this->ticketForm(['busy_notice_active' => '0']));
        $this->assertSame(false, $this->metadata()['tickets']['busy_notice']['active']);
    }

    /** قيمٌ محفوظة خارج الحدود (يدوياً أو من نسخة قديمة) تُقرأ بحدود سليمة. */
    public function test_out_of_range_saved_values_are_read_safely(): void
    {
        $read = fn (array $saved) => AgentsBusyNotice::settings(['tickets' => ['busy_notice' => $saved]]);

        $this->assertSame(['active' => false, 'message' => '', 'max_open' => 1], AgentsBusyNotice::settings([]));
        $this->assertSame(['active' => false, 'message' => '', 'max_open' => 1], AgentsBusyNotice::settings(['tickets' => ['busy_notice' => 'on']]));
        $this->assertSame(1, $read(['max_open' => 0])['max_open']);
        $this->assertSame(1, $read(['max_open' => -3])['max_open']);
        $this->assertSame(1, $read(['max_open' => 'many'])['max_open']);
        $this->assertSame(AgentsBusyNotice::MAX_OPEN_LIMIT, $read(['max_open' => 999])['max_open']);
        $this->assertSame(4, $read(['max_open' => '4'])['max_open']);
        $this->assertSame('', $read(['message' => ['not', 'text']])['message']);
        $this->assertSame('نص', $read(['message' => '  نص  '])['message']);
        $this->assertSame(true, $read(['active' => '1'])['active']);
    }

    /** أرقام قرّرها صاحب المنشأة (25 نوفمبر): تغييرها قرارٌ لا تعديلٌ عابر. */
    public function test_the_agreed_numbers(): void
    {
        $this->assertSame(60, AgentsBusyNotice::ACTIVE_WINDOW_MINUTES, 'active conversation = customer wrote in the last 60 minutes');
        $this->assertSame(60, AgentsBusyNotice::THROTTLE_MINUTES, 'once per customer per hour');
        $this->assertSame(60, AgentsBusyNotice::SILENCE_MINUTES, 'a customer silent for more than an hour starts a new conversation');
        $this->assertSame(1, AgentsBusyNotice::DEFAULT_MAX_OPEN);
        $this->assertSame(50, AgentsBusyNotice::MAX_OPEN_LIMIT);
        $this->assertSame(4096, AgentsBusyNotice::MESSAGE_MAX_LENGTH);
    }

    public function test_the_largest_allowed_limit_is_accepted(): void
    {
        $this->asOwner()
            // خانة الحدّ تظهر والخاصية مفعّلة فقط، فتُرسل معها.
            ->postJson('/settings/tickets', $this->ticketForm(['busy_notice_active' => true, 'busy_notice_max_open' => AgentsBusyNotice::MAX_OPEN_LIMIT]))
            ->assertOk();

        $this->assertSame(AgentsBusyNotice::MAX_OPEN_LIMIT, $this->metadata()['tickets']['busy_notice']['max_open']);
    }

    /** حفظ بقية إعدادات التذاكر لا يمسّ الإعداد. */
    public function test_saving_other_ticket_settings_keeps_the_option(): void
    {
        $this->storeNotice(['active' => true, 'message' => 'نص التاجر', 'max_open' => 2]);

        $this->asOwner()->postJson('/settings/tickets', $this->ticketForm([
            'active' => true,
            'assignment_mode' => 'auto',
            'always_wide_composer' => true,
        ]))->assertOk();

        $metadata = $this->metadata();
        $this->assertSame(['active' => true, 'message' => 'نص التاجر', 'max_open' => 2], $metadata['tickets']['busy_notice']);
        $this->assertSame('auto', $metadata['tickets']['assignment_mode']);
    }

    public function test_an_agent_cannot_change_it(): void
    {
        $agent = User::factory()->create(['role' => 'user']);
        Team::factory()->create([
            'user_id' => $agent->id,
            'organization_id' => $this->organization->id,
            'role' => OrganizationRole::AGENT,
            'created_by' => $this->owner->id,
        ]);

        $this->actingAs($agent, 'user')
            ->withSession(['current_organization' => $this->organization->id])
            ->postJson('/settings/tickets', $this->ticketForm(['busy_notice_active' => true]))
            ->assertForbidden();

        $this->assertArrayNotHasKey('tickets', $this->metadata());
    }

    // ───────────────────── مساعدات ─────────────────────

    /** @param array<string, mixed> $notice */
    private function storeNotice(array $notice): void
    {
        $metadata = $this->metadata();
        $metadata['tickets']['busy_notice'] = $notice;
        $this->organization->update(['metadata' => json_encode($metadata)]);
    }

    /** @return array<string, mixed> */
    private function metadata(): array
    {
        return json_decode((string) $this->organization->fresh()->metadata, true) ?: [];
    }

    /** نموذج الصفحة كما ترسله Ticket.vue — بلا الخيار، كصفحة فُتحت قبل إضافته. */
    private function ticketForm(array $overrides = []): array
    {
        return array_merge([
            'active' => false,
            'assignment_mode' => 'manual',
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

    /** @return array<string, mixed> */
    private function ticketSettingsProps(): array
    {
        return $this->asOwner()->get('/settings/tickets')->assertOk()->viewData('page')['props'];
    }

    private function asOwner(): static
    {
        return $this->actingAs($this->owner, 'user')
            ->withSession(['current_organization' => $this->organization->id]);
    }
}

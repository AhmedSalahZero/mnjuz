<?php

namespace Tests\Feature\MobileApi;

use App\Services\Chat\AgentsBusyNotice;

/**
 * GET/POST /api/v1/settings/busy-notice: نفس إعداد «كل الموظفين مشغولون»
 * الذي في إعدادات التذاكر على الويب. القراءة للجميع، والحفظ للمالك والمدير.
 */
class MobileBusyNoticeSettingsTest extends MobileApiTestCase
{
    private const URL = '/api/v1/settings/busy-notice';

    public function test_it_returns_the_defaults_when_nothing_is_saved(): void
    {
        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertExactJson([
                'statusCode' => 200,
                'success' => true,
                'message' => null,
                'data' => [
                    'active' => false,
                    'message' => '',
                    'default_message' => AgentsBusyNotice::DEFAULT_MESSAGE,
                    'max_open' => 1,
                    'max_open_limit' => AgentsBusyNotice::MAX_OPEN_LIMIT,
                    'window_minutes' => AgentsBusyNotice::ACTIVE_WINDOW_MINUTES,
                    'ticketing_active' => false,
                ],
            ]);
    }

    public function test_it_returns_what_was_saved_on_the_web(): void
    {
        $this->setMetadata(['tickets' => [
            'active' => true,
            'busy_notice' => ['active' => true, 'message' => 'موظفونا مشغولون', 'max_open' => 3],
        ]]);

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.message', 'موظفونا مشغولون')
            ->assertJsonPath('data.max_open', 3)
            ->assertJsonPath('data.ticketing_active', true);
    }

    /** @dataProvider roles */
    public function test_every_role_can_read_it(string $role): void
    {
        $this->actAs($this->member($role));

        $this->getJson(self::URL)->assertOk();
    }

    /** @return array<string, array{0: string}> */
    public static function roles(): array
    {
        return ['manager' => ['manager'], 'agent' => ['agent']];
    }

    public function test_the_owner_saves_it(): void
    {
        $this->postJson(self::URL, [
            'active' => true,
            'message' => '  نعود إليك قريباً  ',
            'max_open' => 4,
        ])
            ->assertOk()
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.message', 'نعود إليك قريباً')
            ->assertJsonPath('data.max_open', 4);

        $this->assertSame(
            ['active' => true, 'message' => 'نعود إليك قريباً', 'max_open' => 4],
            $this->metadata()['tickets']['busy_notice']
        );
    }

    public function test_a_manager_saves_it(): void
    {
        $this->actAs($this->member('manager'));

        $this->postJson(self::URL, ['active' => true])->assertOk();

        $this->assertTrue($this->metadata()['tickets']['busy_notice']['active']);
    }

    public function test_an_agent_cannot_save_it(): void
    {
        $this->actAs($this->member('agent'));

        $this->postJson(self::URL, ['active' => true])->assertStatus(403)->assertJsonPath('success', false);

        $this->assertArrayNotHasKey('tickets', $this->metadata());
    }

    /** يُكتب ما أُرسل وحده: الحقول الغائبة تبقى كما هي. */
    public function test_a_partial_save_keeps_the_other_fields(): void
    {
        $this->setMetadata(['tickets' => [
            'active' => true,
            'assignment_mode' => 'auto',
            'busy_notice' => ['active' => true, 'message' => 'نص التاجر', 'max_open' => 3],
        ]]);

        $this->postJson(self::URL, ['max_open' => 5])->assertOk();

        $tickets = $this->metadata()['tickets'];
        $this->assertSame(['active' => true, 'message' => 'نص التاجر', 'max_open' => 5], $tickets['busy_notice']);
        $this->assertSame('auto', $tickets['assignment_mode'], 'other ticket settings were touched');
        $this->assertTrue($tickets['active']);
    }

    /** multipart يرسل القيم نصوصاً. */
    public function test_string_booleans_from_multipart_are_understood(): void
    {
        $this->post(self::URL, ['active' => 'true', 'max_open' => '2'], ['Accept' => 'application/json'])->assertOk();
        $this->assertTrue($this->metadata()['tickets']['busy_notice']['active']);
        $this->assertSame(2, $this->metadata()['tickets']['busy_notice']['max_open']);

        $this->post(self::URL, ['active' => 'false'], ['Accept' => 'application/json'])->assertOk();
        $this->assertFalse($this->metadata()['tickets']['busy_notice']['active']);
    }

    /** @dataProvider invalidValues */
    public function test_invalid_values_are_refused(array $body, string $field): void
    {
        $this->postJson(self::URL, $body)
            ->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => [$field]]);

        $this->assertArrayNotHasKey('tickets', $this->metadata());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function invalidValues(): array
    {
        return [
            'limit zero' => [['max_open' => 0], 'max_open'],
            'limit above the maximum' => [['max_open' => AgentsBusyNotice::MAX_OPEN_LIMIT + 1], 'max_open'],
            'message too long' => [['message' => str_repeat('م', 4097)], 'message'],
            'switch not a boolean' => [['active' => 'maybe'], 'active'],
            // كان null يُحفظ «مطفأ» (filter_var يُرجع false لا null)، والويب يرفضه.
            'switch null' => [['active' => null], 'active'],
        ];
    }

    public function test_an_empty_message_is_saved_empty_and_the_default_is_returned_beside_it(): void
    {
        $this->setMetadata(['tickets' => ['busy_notice' => ['active' => true, 'message' => 'قديم', 'max_open' => 1]]]);

        $this->postJson(self::URL, ['message' => null])
            ->assertOk()
            ->assertJsonPath('data.message', '')
            ->assertJsonPath('data.default_message', AgentsBusyNotice::DEFAULT_MESSAGE);
    }

    public function test_saving_keeps_unrelated_settings(): void
    {
        $this->setMetadata(['working_hours_outside_message' => 'نعتذر', 'tickets' => ['active' => true]]);

        $this->postJson(self::URL, ['active' => true])->assertOk();

        $metadata = $this->metadata();
        $this->assertSame('نعتذر', $metadata['working_hours_outside_message']);
        $this->assertTrue($metadata['tickets']['active']);
    }

    // ------------------------------------------------- مساعدات

    /** @param array<string, mixed> $merge */
    private function setMetadata(array $merge): void
    {
        $metadata = $this->metadata();
        $this->organization->forceFill(['metadata' => json_encode(array_replace_recursive($metadata, $merge))])->save();
    }

    /** @return array<string, mixed> */
    private function metadata(): array
    {
        return json_decode((string) $this->organization->fresh()->metadata, true) ?: [];
    }
}

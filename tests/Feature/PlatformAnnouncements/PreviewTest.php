<?php

namespace Tests\Feature\PlatformAnnouncements;

/**
 * العدد قبل الإرسال: لكل قناة من تصله ومن يُتخطّى ولماذا.
 *
 * المالك لعدّة منشآت يُعدّ مرّة في «الملّاك» (تصله رسالة واحدة)، وكل منشأة
 * صفّ في «المنشآت» (يراها الأدمن في السجلّ واحدة واحدة).
 */
class PreviewTest extends PlatformAnnouncementTestCase
{
    private function preview(array $body)
    {
        return $this->asAdmin()->postJson('/admin/announcements/preview', $body + ['audience' => 'all']);
    }

    private function audienceWithEveryCase(): void
    {
        $shared = \App\Models\User::factory()->create(['role' => 'user', 'email' => 'shared@test.sa']);
        $this->deviceToken($shared);
        [$sharedFirst] = $this->organization(['owner' => $shared]);
        $this->organization(['owner' => $shared]);
        $this->signInToApp($shared, $sharedFirst);

        $this->organization(['email' => '']);              // مالك بلا بريد ولا جهاز
        [$withDeviceOrganization, $withDevice] = $this->organization();
        $this->deviceToken($withDevice);
        $this->deviceToken($withDevice);                   // جهازان لمالك واحد
        $this->signInToApp($withDevice, $withDeviceOrganization);
        [, $signedOut] = $this->organization();            // رمزه باقٍ وقد خرج من التطبيق
        $this->deviceToken($signedOut);
        $this->organization(['owner' => false]);           // بلا مالك
    }

    public function test_in_app_reaches_every_owner(): void
    {
        $this->audienceWithEveryCase();

        $this->preview(['channel' => 'in_app'])->assertOk()->assertExactJson([
            'channel' => 'in_app',
            'channel_ready' => true,
            'organizations' => 6,
            'reachable_organizations' => 5,
            'reachable_owners' => 4,
            'skipped' => ['no_owner' => 1],
        ]);
    }

    public function test_email_skips_owners_without_an_address(): void
    {
        $this->enableSmtp();
        $this->audienceWithEveryCase();

        $this->preview(['channel' => 'email'])->assertOk()->assertExactJson([
            'channel' => 'email',
            'channel_ready' => true,
            'organizations' => 6,
            'reachable_organizations' => 4,
            'reachable_owners' => 3,
            'skipped' => ['no_owner' => 1, 'no_email' => 1],
        ]);
    }

    /** جهاز مسجّل ومالكه داخلٌ التطبيق؛ من خرج منه لا يُعدّ وإن بقي رمزه. */
    public function test_push_reaches_only_owners_with_a_device(): void
    {
        $this->enablePush();
        $this->audienceWithEveryCase();

        $this->preview(['channel' => 'push'])->assertOk()->assertExactJson([
            'channel' => 'push',
            'channel_ready' => true,
            'organizations' => 6,
            'reachable_organizations' => 3,
            'reachable_owners' => 2,
            'skipped' => ['no_owner' => 1, 'no_device' => 2],
        ]);
    }

    public function test_a_channel_that_is_not_configured_says_so(): void
    {
        $this->enableSmtp(false);
        $this->enablePush(false);
        $this->organization();

        $this->preview(['channel' => 'email'])->assertOk()->assertJsonPath('channel_ready', false);
        $this->preview(['channel' => 'push'])->assertOk()->assertJsonPath('channel_ready', false);
    }

    public function test_the_audience_filter_applies_to_the_count(): void
    {
        $pro = $this->plan('Pro');
        $this->organization(['subscription' => ['plan' => $pro, 'valid_until' => now()->addDay()]]);
        $this->organization(['subscription' => ['plan' => $this->plan('Basic'), 'valid_until' => now()->addDay()]]);
        [$picked] = $this->organization(['subscription' => false]);

        $this->preview(['channel' => 'in_app', 'audience' => 'plans', 'plan_uuids' => [$pro->uuid]])
            ->assertOk()->assertJsonPath('organizations', 1);
        $this->preview(['channel' => 'in_app', 'audience' => 'expired'])
            ->assertOk()->assertJsonPath('organizations', 1);
        $this->preview(['channel' => 'in_app', 'audience' => 'custom', 'organization_uuids' => json_encode([$picked->uuid])])
            ->assertOk()->assertJsonPath('organizations', 1);
    }

    public function test_the_preview_is_one_query_for_the_counts(): void
    {
        $this->audienceWithEveryCase();
        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'from `organizations`')) {
                $queries[] = $query->sql;
            }
        });

        $this->preview(['channel' => 'push'])->assertOk();

        $this->assertCount(1, $queries, implode("\n", $queries));
    }

    public function test_invalid_input_is_rejected(): void
    {
        $this->preview(['channel' => 'whatsapp'])->assertStatus(422)->assertJsonValidationErrors('channel');
        $this->preview(['channel' => 'in_app', 'audience' => 'everyone'])->assertStatus(422)->assertJsonValidationErrors('audience');
        $this->preview(['channel' => 'in_app', 'audience' => 'plans', 'plan_uuids' => []])->assertStatus(422)->assertJsonValidationErrors('plan_uuids');
        $this->preview(['channel' => 'in_app', 'audience' => 'custom', 'organization_uuids' => []])->assertStatus(422)->assertJsonValidationErrors('organization_uuids');
        $this->preview(['channel' => 'in_app', 'audience' => 'custom', 'organization_uuids' => ['not-a-real-uuid']])->assertStatus(422)->assertJsonValidationErrors('organization_uuids');
    }
}

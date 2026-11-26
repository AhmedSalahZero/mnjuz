<?php

namespace Tests\Feature\Campaigns;

use App\Models\Organization;
use Inertia\Testing\AssertableInertia;

/**
 * إعداد «المدة بين كل 10 جهات اتصال» من صفحة الإعدادات العامّة في الويب.
 *
 * يُحفظ في organizations.metadata.campaigns.send_pause_minutes بجوار
 * إعدادات إعادة المحاولة، والصفحة تقرؤه من الخادم بقيمته الافتراضية.
 */
class CampaignSendPaceSettingsTest extends CampaignTestCase
{
    public function test_the_settings_page_offers_the_wait_with_its_default(): void
    {
        $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->get('/settings')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('User/Settings/General')
                ->where('campaignSendPace.minutes', 0)
                ->where('campaignSendPace.group_size', 10)
                ->where('campaignSendPace.max_minutes', 60));
    }

    public function test_the_settings_page_shows_the_saved_wait(): void
    {
        $this->setMetadata(['campaigns' => ['send_pause_minutes' => 4]]);

        $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->get('/settings')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('campaignSendPace.minutes', 4));
    }

    public function test_saving_the_settings_stores_the_wait_beside_the_retry_settings(): void
    {
        $this->saveSettings(['campaign_send_pause_minutes' => 3, 'enable_campaign_resend' => true, 'resend_intervals' => [2, 6]])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $campaigns = $this->metadata()['campaigns'];
        $this->assertSame(3, $campaigns['send_pause_minutes']);
        $this->assertSame([2, 6], $campaigns['resend_intervals']);
    }

    public function test_zero_turns_the_wait_off(): void
    {
        $this->setMetadata(['campaigns' => ['send_pause_minutes' => 5]]);

        $this->saveSettings(['campaign_send_pause_minutes' => 0])->assertSessionHasNoErrors();

        $this->assertSame(0, $this->metadata()['campaigns']['send_pause_minutes']);
    }

    /** صفحة مفتوحة من قبل النشر لا ترسل الحقل: لا يُمحى ما حفظه التاجر. */
    public function test_a_save_without_the_field_keeps_the_saved_wait(): void
    {
        $this->setMetadata(['campaigns' => ['send_pause_minutes' => 5]]);

        $this->saveSettings([])->assertSessionHasNoErrors();

        $this->assertSame(5, $this->metadata()['campaigns']['send_pause_minutes']);
    }

    public function test_a_value_outside_zero_to_sixty_minutes_is_rejected(): void
    {
        foreach ([-1, 61, 'abc', 2.5] as $invalid) {
            $this->saveSettings(['campaign_send_pause_minutes' => $invalid])
                ->assertSessionHasErrors('campaign_send_pause_minutes');
        }

        $this->assertArrayNotHasKey('send_pause_minutes', $this->metadata()['campaigns'] ?? []);
    }

    // ─────────────────────────────────────────────

    private function saveSettings(array $fields)
    {
        return $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->from('/settings')
            ->put('/profile/organization', array_merge([
                'organization_name' => 'متجر منجز',
                'address' => 'الروضة',
                'city' => 'جدة',
                'state' => 'Makkah',
                'zip' => '23444',
                'country' => 'Saudi Arabia',
                'timezone' => 'Asia/Riyadh',
                'enable_campaign_resend' => false,
                'move_failed_contacts_to_group' => false,
                'resend_intervals' => [1, 3, 6],
            ], $fields));
    }

    private function metadata(): array
    {
        return json_decode(Organization::find($this->organization->id)->metadata, true) ?: [];
    }

    private function setMetadata(array $metadata): void
    {
        Organization::where('id', $this->organization->id)
            ->update(['metadata' => json_encode(array_merge($this->metadata(), $metadata))]);
    }
}

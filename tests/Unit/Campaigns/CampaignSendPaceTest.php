<?php

namespace Tests\Unit\Campaigns;

use App\Services\CampaignSendPace;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * إيقاع الإرسال لكل (منشأة، قناة): كم رسالة تخرج في هذه الدورة.
 *
 * المجموعة عشر رسائل، تُعدّ عبر الدورات؛ إذا اكتملت انتظرت القناة مدة
 * الإعداد. والمدة تُقرأ من الإعداد في كل نداء لا من الحالة المحفوظة.
 */
class CampaignSendPaceTest extends TestCase
{
    private CampaignSendPace $pace;

    protected function setUp(): void
    {
        parent::setUp();

        config(['campaigns.send_pause_group_size' => 10]);
        Cache::flush();
        $this->freezeTime();
        $this->pace = new CampaignSendPace();
    }

    // ───────────────────── قراءة الإعداد ─────────────────────

    public function test_a_missing_setting_means_no_wait(): void
    {
        $this->assertSame(0, CampaignSendPace::pauseMinutes([]));
        $this->assertSame(0, CampaignSendPace::pauseMinutes(['campaigns' => ['enable_resend' => true]]));
        $this->assertSame(0, CampaignSendPace::pauseMinutes(['campaigns' => ['send_pause_minutes' => null]]));
    }

    public function test_the_minutes_are_read_as_an_integer(): void
    {
        $this->assertSame(3, CampaignSendPace::pauseMinutes(['campaigns' => ['send_pause_minutes' => 3]]));
        $this->assertSame(7, CampaignSendPace::pauseMinutes(['campaigns' => ['send_pause_minutes' => '7']]));
    }

    public function test_a_value_outside_the_range_is_held_inside_it(): void
    {
        $this->assertSame(0, CampaignSendPace::pauseMinutes(['campaigns' => ['send_pause_minutes' => -5]]));
        $this->assertSame(CampaignSendPace::MAX_PAUSE_MINUTES, CampaignSendPace::pauseMinutes(['campaigns' => ['send_pause_minutes' => 500]]));
        $this->assertSame(0, CampaignSendPace::pauseMinutes(['campaigns' => ['send_pause_minutes' => 'abc']]));
        $this->assertSame(0, CampaignSendPace::pauseMinutes(['campaigns' => ['send_pause_minutes' => ['x']]]));
    }

    public function test_the_settings_shape_shared_by_web_and_mobile(): void
    {
        $this->assertSame(
            ['minutes' => 4, 'group_size' => 10, 'max_minutes' => 60],
            CampaignSendPace::settings(['campaigns' => ['send_pause_minutes' => 4]])
        );
        $this->assertSame(0, CampaignSendPace::settings([])['minutes']);
    }

    // ───────────────────── الحصّة ─────────────────────

    public function test_without_a_wait_the_whole_batch_goes_and_nothing_is_stored(): void
    {
        $this->assertSame(10, $this->pace->allowance(1, 'whatsapp', 10, 0));
        $this->pace->record(1, 'whatsapp', 10, 0);

        $this->assertSame(10, $this->pace->allowance(1, 'whatsapp', 10, 0));
        $this->assertNull(Cache::get('campaigns:send_pace:1:whatsapp'));
    }

    public function test_a_full_group_waits_then_a_new_group_starts(): void
    {
        $this->assertSame(10, $this->pace->allowance(1, 'whatsapp', 10, 2));
        $this->pace->record(1, 'whatsapp', 10, 2);

        $this->assertSame(0, $this->pace->allowance(1, 'whatsapp', 10, 2));

        $this->travel(119)->seconds();
        $this->assertSame(0, $this->pace->allowance(1, 'whatsapp', 10, 2));

        $this->travel(1)->seconds();
        $this->assertSame(10, $this->pace->allowance(1, 'whatsapp', 10, 2));
    }

    public function test_small_batches_add_up_to_the_group(): void
    {
        foreach (range(1, 5) as $tick) {
            $this->assertSame(2, $this->pace->allowance(1, 'email', 2, 2), "tick {$tick}");
            $this->pace->record(1, 'email', 2, 2);
        }

        $this->assertSame(0, $this->pace->allowance(1, 'email', 2, 2));
    }

    public function test_the_batch_is_cut_to_what_is_left_of_the_group(): void
    {
        $this->pace->record(1, 'whatsapp', 7, 2);

        $this->assertSame(3, $this->pace->allowance(1, 'whatsapp', 10, 2));
    }

    /** خمسٌ ثم سكتت القناة مدة الانتظار: الحملة التالية تبدأ عشرةً جديدة لا تُكمل الخمس. */
    public function test_a_partial_group_left_idle_for_the_wait_starts_fresh(): void
    {
        $this->pace->record(1, 'whatsapp', 5, 2);

        $this->travel(119)->seconds();
        $this->assertSame(5, $this->pace->allowance(1, 'whatsapp', 10, 2));

        $this->travel(1)->seconds();
        $this->assertSame(10, $this->pace->allowance(1, 'whatsapp', 10, 2));

        $this->pace->record(1, 'whatsapp', 10, 2);
        $this->assertSame(0, $this->pace->allowance(1, 'whatsapp', 10, 2), 'the fresh group of ten did not start a wait');
    }

    public function test_each_organization_and_channel_has_its_own_group(): void
    {
        $this->pace->record(1, 'whatsapp', 10, 2);

        $this->assertSame(0, $this->pace->allowance(1, 'whatsapp', 10, 2));
        $this->assertSame(10, $this->pace->allowance(1, 'telegram', 10, 2));
        $this->assertSame(10, $this->pace->allowance(2, 'whatsapp', 10, 2));
    }

    public function test_the_wait_follows_the_current_setting(): void
    {
        $this->pace->record(1, 'whatsapp', 10, 30);
        $this->travel(1)->minutes();

        $this->assertSame(0, $this->pace->allowance(1, 'whatsapp', 10, 30));
        $this->assertSame(10, $this->pace->allowance(1, 'whatsapp', 10, 1), 'a shorter setting did not shorten the wait');
        $this->assertSame(10, $this->pace->allowance(1, 'whatsapp', 10, 0), 'turning the setting off did not end the wait');
    }

    public function test_sending_after_the_wait_starts_a_fresh_count(): void
    {
        $this->pace->record(1, 'whatsapp', 10, 2);
        $this->travel(2)->minutes();

        $this->pace->record(1, 'whatsapp', 4, 2);

        $this->assertSame(6, $this->pace->allowance(1, 'whatsapp', 10, 2));
    }
}

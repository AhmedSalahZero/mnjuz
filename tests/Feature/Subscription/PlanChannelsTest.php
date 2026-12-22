<?php

namespace Tests\Feature\Subscription;

use App\Models\Addon;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\Messaging\Channel;
use App\Services\Subscription\PlanChannels;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;
use Tests\Support\ClosesPlanChannels;

/** قنوات الباقة: متى تكون القناة مفتوحة للمنشأة ومتى تكون مقفولة. */
class PlanChannelsTest extends FlowBuilderTestCase
{
    use ClosesPlanChannels;

    protected function setUp(): void
    {
        parent::setUp();

        Addon::factory()->create(['name' => 'Web Chat', 'status' => 1, 'is_active' => 1]);
    }

    private function subscription(array $changes): void
    {
        Subscription::where('organization_id', $this->organization->id)->update($changes);
    }

    public function test_the_plan_controls_seven_channels(): void
    {
        $this->assertSame(
            ['whatsapp', 'telegram', 'messenger', 'instagram', 'tiktok', 'webchat', 'email'],
            PlanChannels::all()
        );
    }

    /** باقة محفوظة قبل الميزة بلا مفتاح channels: كل القنوات مفتوحة. */
    public function test_a_plan_saved_before_the_feature_leaves_the_channels_open(): void
    {
        foreach (array_diff(PlanChannels::all(), [Channel::WEBCHAT]) as $channel) {
            $this->assertTrue(PlanChannels::allows($this->organization->id, $channel), $channel);
        }

        // المحادثة المباشرة إضافة قديمة: مفتاحها الناقص يعني مقفولة.
        $this->assertFalse(PlanChannels::allows($this->organization->id, Channel::WEBCHAT));
        $this->assertSame([Channel::WEBCHAT], PlanChannels::closedFor($this->organization->id));
    }

    public function test_a_closed_channel_is_the_only_one_refused(): void
    {
        $this->openChannels(Channel::WEBCHAT);
        $this->closeChannels(Channel::TELEGRAM);

        $this->assertFalse(PlanChannels::allows($this->organization->id, Channel::TELEGRAM));
        $this->assertSame([Channel::TELEGRAM], PlanChannels::closedFor($this->organization->id));
    }

    /** جهات الاتصال القديمة بلا قناة هي واتساب. */
    public function test_an_empty_channel_means_whatsapp(): void
    {
        $this->assertTrue(PlanChannels::allows($this->organization->id, null));
        $this->closeChannels(Channel::WHATSAPP);
        $this->assertFalse(PlanChannels::allows($this->organization->id, null));
        $this->assertFalse(PlanChannels::allows($this->organization->id, ''));
    }

    public function test_a_running_trial_opens_every_channel(): void
    {
        $this->closeChannels(...PlanChannels::all());
        $this->subscription(['status' => 'trial', 'valid_until' => now()->addDay()]);

        $this->assertSame([], PlanChannels::closedFor($this->organization->id));
    }

    /** الاشتراك المنتهي له رسالته (التجديد)، فلا تسبقها رسالة القناة. */
    public function test_an_ended_subscription_is_left_to_its_own_checks(): void
    {
        $this->closeChannels(...PlanChannels::all());

        foreach (['trial', 'active'] as $status) {
            $this->subscription(['status' => $status, 'valid_until' => now()->subDay()]);
            $this->assertSame([], PlanChannels::closedFor($this->organization->id), $status);
        }
    }

    public function test_without_a_plan_or_a_subscription_nothing_is_closed_by_the_plan(): void
    {
        $this->subscription(['plan_id' => null]);
        $this->assertTrue(PlanChannels::allows($this->organization->id, Channel::TELEGRAM));

        Subscription::where('organization_id', $this->organization->id)->delete();
        $this->assertSame([], PlanChannels::closedFor($this->organization->id));
    }

    /** إضافة Web Chat موقوفة من المنصة كلها: مقفولة ولو فتحتها الباقة أو التجربة. */
    public function test_web_chat_follows_the_platform_switch(): void
    {
        $this->openChannels(Channel::WEBCHAT);
        $this->assertTrue(PlanChannels::allows($this->organization->id, Channel::WEBCHAT));

        Addon::where('name', 'Web Chat')->update(['is_active' => 0]);
        $this->assertFalse(PlanChannels::allows($this->organization->id, Channel::WEBCHAT));

        $this->subscription(['status' => 'trial', 'valid_until' => now()->addDay()]);
        $this->assertFalse(PlanChannels::allows($this->organization->id, Channel::WEBCHAT));
    }

    public function test_the_pricing_list_follows_the_plan(): void
    {
        $this->openChannels(Channel::WEBCHAT);
        $this->closeChannels(Channel::TIKTOK);
        $plan = SubscriptionPlan::firstOrFail();

        $list = collect(PlanChannels::pricing($plan))->pluck('available', 'channel')->all();

        $this->assertSame([
            'whatsapp' => true, 'telegram' => true, 'messenger' => true, 'instagram' => true,
            'tiktok' => false, 'webchat' => true, 'email' => true,
        ], $list);

        // الإضافة موقوفة من المنصة: لا يُذكر سطرها أصلاً.
        Addon::where('name', 'Web Chat')->update(['status' => 0]);
        $this->assertNotContains('webchat', array_column(PlanChannels::pricing($plan), 'channel'));
    }

    public function test_a_broken_metadata_leaves_the_channels_open(): void
    {
        SubscriptionPlan::query()->update(['metadata' => json_encode(['channels' => 'x'])]);
        $this->assertTrue(PlanChannels::allows($this->organization->id, Channel::TELEGRAM));

        SubscriptionPlan::query()->update(['metadata' => '']);
        $this->assertTrue(PlanChannels::allows($this->organization->id, Channel::TELEGRAM));
    }
}

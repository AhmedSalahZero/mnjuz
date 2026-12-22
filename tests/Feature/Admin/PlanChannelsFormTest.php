<?php

namespace Tests\Feature\Admin;

use App\Models\Addon;
use App\Models\ChannelAccount;
use App\Models\Organization;
use App\Models\PaymentGateway;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\Messaging\Channel;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\PlatformAnnouncements\PlatformAnnouncementTestCase;

/** لوحة الأدمن > الباقات > تعديل الباقة: زر لكل قناة. */
class PlanChannelsFormTest extends PlatformAnnouncementTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Addon::factory()->create(['name' => 'Web Chat', 'status' => 1, 'is_active' => 1, 'is_plan_restricted' => 1]);
        Addon::factory()->create(['name' => 'Flow builder', 'status' => 1, 'is_active' => 1, 'is_plan_restricted' => 1]);
        PaymentGateway::firstOrCreate(['name' => 'Stripe'], ['is_active' => '0', 'metadata' => '{}']);
    }

    private function form(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Pro', 'price' => 100, 'period' => 'monthly', 'status' => 'active',
            'campaign_limit' => -1, 'message_limit' => -1, 'contacts_limit' => -1, 'canned_replies_limit' => -1, 'team_limit' => -1,
            'addons' => ['Flow builder' => true, 'Web Chat' => true],
            'channels' => array_fill_keys(['whatsapp', 'telegram', 'messenger', 'instagram', 'tiktok', 'webchat', 'email'], true),
        ], $overrides);
    }

    private function metadata(SubscriptionPlan $plan): array
    {
        return json_decode($plan->fresh()->metadata, true);
    }

    private function channels(array $closed): array
    {
        return array_merge($this->form()['channels'], array_fill_keys($closed, false));
    }

    public function test_the_admin_closes_and_opens_one_channel(): void
    {
        $plan = $this->plan();

        $this->asAdmin()->put('/admin/plans/' . $plan->uuid, $this->form(['channels' => $this->channels(['telegram'])]))
            ->assertRedirect('/admin/plans')->assertSessionHasNoErrors();

        $this->assertSame([
            'whatsapp' => true, 'telegram' => false, 'messenger' => true, 'instagram' => true, 'tiktok' => true, 'email' => true,
        ], $this->metadata($plan)['channels']);
        $this->assertSame(['Flow builder' => true, 'Web Chat' => true], $this->metadata($plan)['addons']);

        $this->asAdmin()->put('/admin/plans/' . $plan->uuid, $this->form())->assertSessionHasNoErrors();
        $this->assertTrue($this->metadata($plan)['channels']['telegram']);
    }

    /** زر المحادثة المباشرة في قسم القنوات، وقيمته تبقى في addons كما كانت. */
    public function test_the_web_chat_button_is_saved_with_the_addons(): void
    {
        $plan = $this->plan();

        $this->asAdmin()->put('/admin/plans/' . $plan->uuid, $this->form(['channels' => $this->channels(['webchat'])]))->assertSessionHasNoErrors();

        $this->assertSame(['Flow builder' => true, 'Web Chat' => false], $this->metadata($plan)['addons']);
        $this->assertArrayNotHasKey('webchat', $this->metadata($plan)['channels']);
    }

    public function test_a_new_plan_is_created_with_its_channels(): void
    {
        $this->asAdmin()->post('/admin/plans', $this->form(['name' => 'New', 'channels' => $this->channels(['tiktok'])]))
            ->assertRedirect('/admin/plans')->assertSessionHasNoErrors();

        $metadata = $this->metadata(SubscriptionPlan::where('name', 'New')->firstOrFail());
        $this->assertFalse($metadata['channels']['tiktok']);
        $this->assertTrue($metadata['channels']['whatsapp']);
        $this->assertTrue($metadata['addons']['Web Chat']);
    }

    /** تاب أدمن مفتوح من قبل التحديث يحفظ بلا channels: ما قُفل يبقى مقفولاً. */
    public function test_an_old_form_keeps_the_saved_channels(): void
    {
        $plan = $this->plan();
        $this->asAdmin()->put('/admin/plans/' . $plan->uuid, $this->form(['channels' => $this->channels(['telegram', 'webchat'])]));

        $old = $this->form(['addons' => ['Flow builder' => true]]);
        unset($old['channels']);
        $this->asAdmin()->put('/admin/plans/' . $plan->uuid, $old)->assertSessionHasNoErrors();

        $this->assertFalse($this->metadata($plan)['channels']['telegram']);
        $this->assertFalse($this->metadata($plan)['addons']['Web Chat']);
        $this->assertTrue($this->metadata($plan)['addons']['Flow builder']);
    }

    /** طلب فيه قناة واحدة لا يغيّر غيرها. */
    public function test_a_partial_request_changes_only_what_it_sends(): void
    {
        $plan = $this->plan();
        $this->asAdmin()->put('/admin/plans/' . $plan->uuid, $this->form(['channels' => $this->channels(['telegram'])]));
        $this->asAdmin()->put('/admin/plans/' . $plan->uuid, $this->form(['channels' => ['tiktok' => false]]))->assertSessionHasNoErrors();

        $this->assertFalse($this->metadata($plan)['channels']['telegram']);
        $this->assertFalse($this->metadata($plan)['channels']['tiktok']);
        $this->assertTrue($this->metadata($plan)['channels']['whatsapp']);
    }

    public function test_unknown_channels_and_wrong_values_are_refused(): void
    {
        $plan = $this->plan();

        $this->asAdmin()->put('/admin/plans/' . $plan->uuid, $this->form(['channels' => ['fax' => true]]))->assertSessionHasErrors('channels');
        $this->asAdmin()->put('/admin/plans/' . $plan->uuid, $this->form(['channels' => ['telegram' => 'maybe']]))->assertSessionHasErrors('channels.telegram');
        $this->asAdmin()->put('/admin/plans/' . $plan->uuid, $this->form(['channels' => 'telegram']))->assertSessionHasErrors('channels');

        $this->assertArrayNotHasKey('channels', $this->metadata($plan));
    }

    public function test_the_form_shows_a_button_for_each_channel(): void
    {
        $plan = $this->plan();

        $this->asAdmin()->get('/admin/plans/' . $plan->uuid)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('channels', 7)
            ->where('channels.0', ['channel' => 'whatsapp', 'label' => __('WhatsApp'), 'open' => true, 'connected' => 0])
            ->where('channels.5.channel', 'webchat')
            ->where('channels.5.open', false) // لا مفتاح في addons
            ->where('addons', fn ($addons) => collect($addons)->contains('Flow builder') && !collect($addons)->contains('Web Chat')));

        $this->asAdmin()->get('/admin/plans/create')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('channels', 7)
            ->where('channels.5.open', true)
            ->where('channels.1.open', true));
    }

    /** إضافة Web Chat موقوفة من المنصة: لا زر لها، وحفظ الباقة لا يغيّر قيمتها. */
    public function test_web_chat_has_no_button_when_the_addon_is_off(): void
    {
        $plan = $this->plan();
        $this->asAdmin()->put('/admin/plans/' . $plan->uuid, $this->form());
        Addon::where('name', 'Web Chat')->update(['status' => 0]);

        $this->asAdmin()->get('/admin/plans/' . $plan->uuid)->assertInertia(fn (Assert $page) => $page->has('channels', 6));

        $form = $this->form(['addons' => ['Flow builder' => true]]);
        unset($form['channels']['webchat']);
        $this->asAdmin()->put('/admin/plans/' . $plan->uuid, $form)->assertSessionHasNoErrors();
        $this->assertTrue($this->metadata($plan)['addons']['Web Chat']);
    }

    /** العدد في التنبيه: منشآت الباقة ذات الاشتراك الساري التي ربطت القناة فعلاً. */
    public function test_the_connected_count_covers_running_subscriptions_only(): void
    {
        $plan = $this->plan();
        $running = ['plan' => $plan, 'status' => 'active', 'valid_until' => now()->addMonth()];
        [$a] = $this->organization(['subscription' => $running]);
        [$b] = $this->organization(['subscription' => $running]);
        [$ended] = $this->organization(['subscription' => ['valid_until' => now()->subDay()] + $running]);
        [$trial] = $this->organization(['subscription' => ['status' => 'trial'] + $running]);
        [$other] = $this->organization(['subscription' => ['plan' => $this->plan('Other')] + $running]);

        foreach ([$a, $ended, $trial, $other] as $organization) {
            $this->account($organization, Channel::TELEGRAM);
            $this->whatsapp($organization, ['access_token' => 't', 'phone_number_id' => '1']);
        }
        $this->account($a, Channel::TELEGRAM); // حسابان لمنشأة واحدة = منشأة واحدة
        $this->account($a, Channel::EMAIL);
        $this->account($a, Channel::WEBCHAT, ['settings' => ['enabled' => true]]);
        $this->account($b, Channel::WEBCHAT, ['settings' => ['enabled' => false]]);
        $this->account($b, Channel::MESSENGER, ['status' => ChannelAccount::STATUS_REAUTHORIZATION_REQUIRED]);
        $this->account($b, Channel::INSTAGRAM)->delete();
        $this->whatsapp($b, ['quality_rating' => 'GREEN']); // مفتاح بلا ربط

        $this->asAdmin()->get('/admin/plans/' . $plan->uuid)->assertInertia(fn (Assert $page) => $page
            ->where('channels', fn ($channels) => collect($channels)->pluck('connected', 'channel')->all() === [
                'whatsapp' => 1, 'telegram' => 1, 'messenger' => 0, 'instagram' => 0, 'tiktok' => 0, 'webchat' => 1, 'email' => 1,
            ]));
    }

    public function test_only_the_admin_reaches_the_plan_form(): void
    {
        $plan = $this->plan();
        [, $owner] = $this->organization();

        $this->actingAs($owner, 'user')->put('/admin/plans/' . $plan->uuid, $this->form(['channels' => $this->channels(['telegram'])]))->assertRedirect();

        $this->assertArrayNotHasKey('channels', $this->metadata($plan));
    }

    private function account(Organization $organization, string $channel, array $attributes = []): ChannelAccount
    {
        return ChannelAccount::create(array_merge([
            'organization_id' => $organization->id, 'channel' => $channel, 'external_id' => uniqid('acc', true),
            'credentials' => [], 'status' => ChannelAccount::STATUS_ACTIVE, 'created_by' => 0,
        ], $attributes));
    }

    private function whatsapp(Organization $organization, array $whatsapp): void
    {
        $organization->update(['metadata' => json_encode(['whatsapp' => $whatsapp])]);
    }
}

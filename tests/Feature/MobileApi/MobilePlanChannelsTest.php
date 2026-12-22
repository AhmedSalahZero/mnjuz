<?php

namespace Tests\Feature\MobileApi;

use App\Models\Addon;
use App\Models\ChannelAccount;
use App\Models\Subscription;
use App\Services\Messaging\Channel;
use App\Services\Subscription\PlanChannels;
use App\Services\WebChat\WebChatSettings;
use App\Services\WebChat\WebChatWidgetService;
use Illuminate\Support\Facades\Http;
use Tests\Support\ClosesPlanChannels;

/** قنوات الباقة كما يراها التطبيق. */
class MobilePlanChannelsTest extends MobileChannelsTestCase
{
    use ClosesPlanChannels;

    protected function setUp(): void
    {
        parent::setUp();

        Addon::factory()->create(['name' => 'Web Chat', 'status' => 1, 'is_active' => 1]);
        $this->openChannels(Channel::WEBCHAT);
    }

    private function refused($response, string $channel): void
    {
        $response->assertForbidden()->assertJson(['statusCode' => 403, 'success' => false, 'code' => 'channel_not_in_plan', 'message' => PlanChannels::message($channel)]);
    }

    public function test_the_lists_say_which_channels_the_plan_includes(): void
    {
        $this->closeChannels(Channel::TELEGRAM, Channel::EMAIL);

        $available = collect($this->getJson('/api/v1/channels')->assertOk()->json('data.channels'))->pluck('available', 'channel')->all();
        $this->assertSame(['whatsapp' => true, 'telegram' => false, 'messenger' => true, 'instagram' => true, 'tiktok' => true, 'webchat' => true], $available);

        $settings = $this->getJson('/api/v1/settings/channels')->assertOk()->json('data');
        $this->assertTrue($settings['whatsapp']['available']);
        $this->assertFalse($settings['email']['available']);
        $this->assertTrue($settings['webchat']['available']);
        $this->assertFalse(collect($settings['channels'])->firstWhere('channel', 'telegram')['available']);
        $this->assertTrue(collect($settings['channels'])->firstWhere('channel', 'tiktok')['available']);
    }

    public function test_connecting_a_closed_channel_is_refused_with_the_code(): void
    {
        $this->closeChannels(Channel::TELEGRAM, Channel::EMAIL);
        Http::fake();

        $this->refused($this->postJson('/api/v1/settings/channels', ['channel' => 'telegram', 'credentials' => ['bot_token' => '1:A']]), Channel::TELEGRAM);
        $this->refused($this->postJson('/api/v1/settings/channels/email', [
            'host' => 'smtp.office365.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'a@b.co', 'password' => 'x', 'from_address' => 'a@b.co', 'from_name' => 'x',
        ]), Channel::EMAIL);
        $this->refused($this->postJson('/api/v1/settings/channels/email/test'), Channel::EMAIL);

        Http::assertNothingSent();
        $this->assertSame(0, ChannelAccount::count());
    }

    public function test_disconnecting_a_closed_channel_works(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => true])]);
        $account = $this->telegramAccount();
        $this->closeChannels(Channel::TELEGRAM, Channel::WHATSAPP);
        $this->connectWhatsapp();

        $this->deleteJson('/api/v1/settings/channels/' . $account->uuid)->assertOk();
        $this->deleteJson('/api/v1/settings/channels/whatsapp')->assertOk();

        $this->assertSoftDeleted($account);
        $this->assertNull(app(\App\Services\Messaging\ChannelManager::class)->whatsappPseudoAccount($this->organization->id));
    }

    public function test_the_window_is_stopped_from_the_app(): void
    {
        $widget = app(WebChatWidgetService::class)->ensureForOrganization($this->organization->id);
        $this->closeChannels(Channel::WEBCHAT);

        // إعداداتها تبقى مقفولة، ومعها الكود الجديد.
        $this->getJson('/api/v1/settings/webchat')->assertForbidden();

        $this->actAs($this->agent());
        $this->postJson('/api/v1/settings/webchat/stop')->assertForbidden();
        $this->assertTrue(WebChatSettings::for($widget->fresh())['enabled']);

        $this->actAs($this->owner);
        $this->postJson('/api/v1/settings/webchat/stop')->assertOk();
        $this->assertFalse(WebChatSettings::for($widget->fresh())['enabled']);
    }

    public function test_stopping_without_a_window_is_not_found(): void
    {
        $this->postJson('/api/v1/settings/webchat/stop')->assertNotFound();
        $this->assertSame(0, ChannelAccount::count());
    }

    public function test_the_campaign_picker_and_creation(): void
    {
        $this->telegramAccount();
        $this->channelContact(Channel::TELEGRAM);
        $this->closeChannels(Channel::TELEGRAM);

        $response = $this->postJson('/api/v1/campaigns', ['name' => 'عرض', 'channel' => 'telegram', 'message_text' => 'أهلاً', 'contacts' => 'all', 'skip_schedule' => true])
            ->assertStatus(400);
        $this->assertSame([PlanChannels::message(Channel::TELEGRAM)], $response->json('errors.channel'));
        $this->assertSame(1, Subscription::count());
    }
}

<?php

namespace Tests\Feature\Campaigns;

use App\Models\Addon;
use App\Models\Campaign;
use App\Models\ChannelAccount;
use App\Services\Email\MerchantSmtpTransportFactory;
use App\Services\Messaging\Channel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeSmtpTransportFactory;

/**
 * حملة تيليجرام وحملة البريد من التطبيق = الحملة نفسها من الويب: الطلب نفسه
 * يُحفظ بالقيم نفسها، ويصل العميلَ الشيءُ نفسه حرفاً بحرف. نظير
 * CampaignDeliveryCycleTest::test_the_mobile_app_sends_exactly_what_the_web_sends لواتساب.
 */
class MobileChannelCampaignParityTest extends CampaignTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Addon::factory()->create(['name' => 'Mobile App', 'status' => 1, 'is_active' => 1]);
        $this->owner->forceFill(['current_mobile_organization_id' => $this->organization->id])->save();
    }

    private function sendAll(): void
    {
        $this->schedulerMinute();
        for ($i = 0; $i < 3; $i++) {
            $this->dispatcherTick();
        }
    }

    private function createFromApp(array $form): void
    {
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/campaigns', $form)
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    /** ما يُحفظ للحملة ويقرؤه المُرسِل، بلا ما يختلف بطبيعته (المعرّفات والاسم والأوقات). */
    private function stored(Campaign $campaign): array
    {
        return [
            'channel' => $campaign->channel,
            'channel_account_id' => (int) $campaign->channel_account_id,
            'template_id' => $campaign->getRawOriginal('template_id'),
            'contact_group_id' => (int) $campaign->contact_group_id,
            'status' => $campaign->fresh()->status,
            'message_payload' => json_decode((string) $campaign->getRawOriginal('message_payload'), true),
        ];
    }

    public function test_a_telegram_campaign_from_the_app_matches_the_web(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]], 200)]);
        $bot = ChannelAccount::create([
            'organization_id' => $this->organization->id, 'channel' => 'telegram', 'external_id' => 'bot-1',
            'credentials' => ['bot_token' => 'tok', 'webhook_updates' => 'callback_query'],
            'status' => ChannelAccount::STATUS_ACTIVE, 'created_by' => 0,
        ]);
        $this->customer('', 'سالم', ['channel' => 'telegram', 'channel_identifier' => '5551', 'channel_account_id' => $bot->id, 'phone' => null]);
        $form = ['channel' => 'telegram', 'message_text' => 'عرض اليوم يا {first_name}', 'contacts' => 'all', 'skip_schedule' => true];

        $this->createFromWeb(['name' => 'من الويب'] + $form)->assertSessionHasNoErrors();
        $this->sendAll();
        $web = Campaign::where('name', 'من الويب')->firstOrFail();

        $this->createFromApp(['name' => 'من التطبيق'] + $form);
        $this->sendAll();
        $app = Campaign::where('name', 'من التطبيق')->firstOrFail();

        $this->assertSame($this->stored($web), $this->stored($app));
        $this->assertSame('completed', $this->stored($app)['status']);

        $sent = collect(Http::recorded())
            ->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $request) => str_contains($request->url(), '/sendMessage'))
            ->map(fn (Request $request) => $request->data())
            ->values();
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0], $sent[1]);
        $this->assertSame('عرض اليوم يا سالم', $sent[0]['text']);
    }

    public function test_an_email_campaign_from_the_app_matches_the_web(): void
    {
        $smtp = new FakeSmtpTransportFactory();
        $this->app->instance(MerchantSmtpTransportFactory::class, $smtp);
        ChannelAccount::create([
            'organization_id' => $this->organization->id, 'channel' => Channel::EMAIL, 'external_id' => 'org:' . $this->organization->id,
            'name' => 'متجر المثال', 'username' => 'sales@shop.example',
            'credentials' => ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'sales@shop.example', 'password' => 'pw'],
            'settings' => ['reply_to' => 'support@shop.example'],
            'status' => ChannelAccount::STATUS_ACTIVE, 'created_by' => $this->owner->id,
        ]);
        $this->customer('+966500000002', 'نورة', ['email' => 'noura@x.com']);
        $form = [
            'channel' => 'email', 'subject' => 'عرض العيد يا {first_name}', 'message_text' => "أهلاً {first_name}\nخصم 20% اليوم.",
            'contacts' => 'all', 'skip_schedule' => true,
        ];

        $this->createFromWeb(['name' => 'من الويب'] + $form)->assertSessionHasNoErrors();
        $this->sendAll();
        $web = Campaign::where('name', 'من الويب')->firstOrFail();

        $this->createFromApp(['name' => 'من التطبيق'] + $form);
        $this->sendAll();
        $app = Campaign::where('name', 'من التطبيق')->firstOrFail();

        $this->assertSame($this->stored($web), $this->stored($app));
        $this->assertSame('completed', $this->stored($app)['status']);

        $emails = $smtp->sent();
        $this->assertCount(2, $emails);
        foreach (['getSubject', 'getTextBody', 'getHtmlBody'] as $part) {
            $this->assertSame($emails[0]->{$part}(), $emails[1]->{$part}(), $part);
        }
        $this->assertSame('noura@x.com', $emails[1]->getTo()[0]->getAddress());
        $this->assertSame('عرض العيد يا نورة', $emails[1]->getSubject());
    }
}

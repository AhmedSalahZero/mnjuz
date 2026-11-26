<?php

namespace Tests\Feature\Campaigns;

use App\Jobs\ProcessSingleCampaignLogJob;
use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Template;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * «مدة الانتظار بين كل 10 جهات اتصال» من إعدادات المنشأة.
 *
 * التاجر يحدّد الدقائق: الحملة تصل عشرةً، ثم تنتظر، ثم العشرة التالية.
 * الانتظار للقناة لا للحملة: حملات واتساب المنشأة كلّها تتقاسم الإيقاع،
 * وقناة أخرى أو منشأة أخرى لا تنتظر. وبلا إعداد (0) الإرسال كما كان.
 */
class CampaignSendPaceTest extends CampaignTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // الانتظار يُقاس بالثواني: الوقت ثابتٌ إلا حين يقدّمه الاختبار.
        $this->freezeTime();
        config(['campaigns.send_batch_size' => 10, 'campaigns.send_pause_group_size' => 10]);
    }

    public function test_without_the_setting_the_campaign_goes_out_at_full_speed(): void
    {
        $campaign = $this->ongoingCampaign($this->template(), $this->customers(25));

        $this->dispatcherTick();
        $this->dispatcherTick();
        $this->dispatcherTick();

        $this->assertCount(25, $this->templatesSent());
        $this->assertSame('completed', $campaign->fresh()->status);
    }

    public function test_after_each_group_of_ten_the_channel_waits_the_set_minutes(): void
    {
        $this->setSendPause(3);
        $campaign = $this->ongoingCampaign($this->template(), $this->customers(25));

        $this->dispatcherTick();
        $this->assertCount(10, $this->templatesSent());

        $this->dispatcherTick();
        $this->assertCount(10, $this->templatesSent(), 'the next ten went out without waiting');

        $this->travel(179)->seconds();
        $this->dispatcherTick();
        $this->assertCount(10, $this->templatesSent(), 'the next ten went out before three minutes');

        $this->travel(1)->seconds();
        $this->dispatcherTick();
        $this->assertCount(20, $this->templatesSent());
        $this->assertSame('ongoing', $campaign->fresh()->status, 'the contacts still waiting keep the campaign ongoing');

        $this->travel(3)->minutes();
        $this->dispatcherTick();
        $this->assertCount(25, $this->templatesSent());
        $this->assertSame(25, CampaignLog::where('status', 'success')->count(), 'a contact got the message twice or not at all');
        $this->assertSame('completed', $campaign->fresh()->status);
    }

    /** حملتان على واتساب في المنشأة نفسها: الثانية تنتظر بعد عشرة الأولى. */
    public function test_campaigns_on_the_same_channel_share_the_wait(): void
    {
        $this->setSendPause(2);
        $older = $this->ongoingCampaign($this->template(), $this->customers(10));
        $newer = $this->ongoingCampaign($this->template('flash_sale'), $this->customers(5, '+96651'));

        $this->dispatcherTick();
        $this->assertCount(10, $this->templatesSent());
        $this->assertSame('completed', $older->fresh()->status);

        $this->dispatcherTick();
        $this->assertCount(10, $this->templatesSent(), 'the second campaign skipped the wait');

        $this->travel(2)->minutes();
        $this->dispatcherTick();
        $this->assertCount(15, $this->templatesSent());
        $this->assertSame('completed', $newer->fresh()->status);
    }

    /** واتساب ينتظر، وتيليجرام المنشأة نفسها ومنشأةٌ أخرى بلا إعداد لا تنتظر. */
    public function test_another_channel_and_another_organization_do_not_wait(): void
    {
        $this->setSendPause(5);
        $this->ongoingCampaign($this->template(), $this->customers(12));

        $other = $this->makeOrganization($this->owner);
        $otherTemplate = Template::create(array_merge($this->template('other_offer')->only(['name', 'language', 'category', 'status', 'metadata', 'created_by']), [
            'uuid' => (string) Str::uuid(), 'organization_id' => $other->id, 'meta_id' => '777',
        ]));
        $this->ongoingCampaign($otherTemplate, $this->customers(15, '+96652', $other), ['organization_id' => $other->id]);

        $this->dispatcherTick();
        $this->assertCount(10, $this->sentTo('+96655'));
        $this->assertCount(10, $this->sentTo('+96652'));

        $bot = $this->telegramBot();
        $telegram = $this->ongoingTelegramCampaign($bot, [
            $this->telegramCustomer($bot, '701', 'د'), $this->telegramCustomer($bot, '702', 'هـ'),
        ]);

        $this->dispatcherTick();

        $this->assertCount(10, $this->sentTo('+96655'), 'WhatsApp did not wait');
        $this->assertSame(['701', '702'], $this->telegramRecipients(), 'Telegram waited for the WhatsApp group');
        $this->assertSame('completed', $telegram->fresh()->status);
        $this->assertCount(15, $this->sentTo('+96652'), "another organization waited for this organization's setting");
    }

    /** حملة من خمس: الحملة التالية تُكمل العشرة ثم تنتظر. */
    public function test_a_partial_group_is_completed_by_the_next_campaign_then_waits(): void
    {
        $this->setSendPause(2);
        $first = $this->ongoingCampaign($this->template(), $this->customers(5));

        $this->dispatcherTick();
        $this->assertCount(5, $this->templatesSent());
        $this->assertSame('completed', $first->fresh()->status);

        $this->ongoingCampaign($this->template('flash_sale'), $this->customers(12, '+96651'));

        $this->dispatcherTick();
        $this->assertCount(10, $this->templatesSent(), 'the group of ten was not completed');

        $this->dispatcherTick();
        $this->assertCount(10, $this->templatesSent(), 'no wait after the group was completed');

        $this->travel(2)->minutes();
        $this->dispatcherTick();
        $this->assertCount(17, $this->templatesSent());
    }

    /** الإعداد يُقرأ في كل دورة: تقصيره أو إلغاؤه يسري على الانتظار الجاري. */
    public function test_changing_the_setting_applies_to_the_current_wait(): void
    {
        $this->setSendPause(30);
        $this->ongoingCampaign($this->template(), $this->customers(25));

        $this->dispatcherTick();
        $this->assertCount(10, $this->templatesSent());

        $this->travel(1)->minutes();
        $this->dispatcherTick();
        $this->assertCount(10, $this->templatesSent(), 'the thirty-minute wait did not hold');

        $this->setSendPause(1);
        $this->travel(1)->minutes();
        $this->dispatcherTick();
        $this->assertCount(20, $this->templatesSent(), 'the shorter wait did not apply');

        $this->setSendPause(0);
        $this->dispatcherTick();
        $this->assertCount(25, $this->templatesSent(), 'turning the wait off did not apply');
    }

    /** البريد يخرج 2 في الدورة: تُعدّ دفعاته الصغيرة حتى العشرة ثم ينتظر. */
    public function test_email_counts_its_smaller_batches_towards_the_group(): void
    {
        config(['campaigns.channel_batch_sizes.email' => 2]);
        $this->setSendPause(2);
        $this->ongoingEmailCampaign(15);
        Queue::fake();

        foreach (range(1, 5) as $tick) {
            $this->dispatcherTick();
            $this->assertCount($tick * 2, Queue::pushed(ProcessSingleCampaignLogJob::class));
        }

        $this->dispatcherTick();
        $this->assertCount(10, Queue::pushed(ProcessSingleCampaignLogJob::class), 'email did not wait after ten');

        $this->travel(2)->minutes();
        $this->dispatcherTick();
        $this->assertCount(12, Queue::pushed(ProcessSingleCampaignLogJob::class));
    }

    // ───────────────────── البيانات ─────────────────────

    private function setSendPause(int $minutes): void
    {
        $metadata = json_decode(Organization::find($this->organization->id)->metadata, true) ?: [];
        $metadata['campaigns']['send_pause_minutes'] = $minutes;
        Organization::where('id', $this->organization->id)->update(['metadata' => json_encode($metadata)]);
    }

    /** @return array<int, Contact> */
    private function customers(int $count, string $prefix = '+96655', ?Organization $organization = null): array
    {
        $customers = [];
        for ($i = 1; $i <= $count; $i++) {
            $customers[] = $this->customer($prefix . str_pad((string) $i, 7, '0', STR_PAD_LEFT), 'عميل ' . $i, [], $organization);
        }

        return $customers;
    }

    /** @return array<int, array> */
    private function sentTo(string $prefix): array
    {
        return array_values(array_filter($this->templatesSent(), fn (array $message) => str_starts_with((string) ($message['to'] ?? ''), $prefix)));
    }

    /** حملة بريد جارية بسجلّاتها: الموزّع لا يرسل بنفسه، فلا يلزم حساب SMTP هنا. */
    private function ongoingEmailCampaign(int $recipients): Campaign
    {
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'بريد',
            'channel' => 'email', 'template_id' => null, 'contact_group_id' => 0, 'metadata' => '{}',
            'created_by' => $this->owner->id, 'status' => 'ongoing', 'scheduled_at' => now(),
        ]);

        for ($i = 1; $i <= $recipients; $i++) {
            $contact = $this->customer('+96653' . str_pad((string) $i, 7, '0', STR_PAD_LEFT), 'ع' . $i, ['email' => "p{$i}@example.com"]);
            CampaignLog::create(['campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => 'pending']);
        }

        return $campaign;
    }

    /** بوت تيليجرام مربوط بالمنشأة، وBot API وهمية تقبل كل رسالة. */
    private function telegramBot(): ChannelAccount
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]], 200),
        ]);

        return ChannelAccount::create([
            'organization_id' => $this->organization->id, 'channel' => 'telegram', 'external_id' => 'bot-1',
            'credentials' => ['bot_token' => 'tok', 'webhook_updates' => 'callback_query'],
            'status' => ChannelAccount::STATUS_ACTIVE, 'created_by' => 0,
        ]);
    }

    private function telegramCustomer(ChannelAccount $bot, string $chatId, string $firstName): Contact
    {
        return $this->customer('', $firstName, [
            'channel' => 'telegram', 'channel_identifier' => $chatId, 'channel_account_id' => $bot->id, 'phone' => null,
        ]);
    }

    private function ongoingTelegramCampaign(ChannelAccount $bot, array $contacts): Campaign
    {
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'تيليجرام',
            'channel' => 'telegram', 'channel_account_id' => $bot->id, 'template_id' => null, 'contact_group_id' => 0,
            'metadata' => '{}', 'message_payload' => json_encode(['text' => 'عرض اليوم يا {first_name}', 'media' => null], JSON_UNESCAPED_UNICODE),
            'created_by' => $this->owner->id, 'status' => 'ongoing', 'scheduled_at' => now(),
        ]);

        foreach ($contacts as $contact) {
            CampaignLog::create(['campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => 'pending']);
        }

        return $campaign;
    }

    /** @return array<int, string> */
    private function telegramRecipients(): array
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), '/sendMessage'))
            ->map(fn (array $pair) => (string) $pair[0]['chat_id'])
            ->values()
            ->all();
    }
}

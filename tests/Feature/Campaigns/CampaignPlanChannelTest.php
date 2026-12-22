<?php

namespace Tests\Feature\Campaigns;

use App\Jobs\ProcessSingleCampaignLogJob;
use App\Jobs\RetryCampaignLogJob;
use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\CampaignMessageAttempt;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Services\CampaignRetryService;
use App\Services\Email\MerchantSmtpTransportFactory;
use App\Services\Messaging\CampaignChannels;
use App\Services\Messaging\Channel;
use App\Services\Subscription\CampaignPlanChannel;
use App\Services\Subscription\PlanChannels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\ClosesPlanChannels;
use Tests\Support\FakeSmtpTransportFactory;

/**
 * الحملة وقناة أقفلتها الباقة: لا تُنشأ ولا تُعاد، والجارية يُغلق باقيها بسبب
 * واضح. وحين تُفتح القناة تعمل «إعادة إرسال الفاشل».
 */
class CampaignPlanChannelTest extends CampaignTestCase
{
    use ClosesPlanChannels;

    private int $nextPhone = 1000;

    private FakeSmtpTransportFactory $smtp;

    private ChannelAccount $bot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->smtp = new FakeSmtpTransportFactory();
        $this->app->instance(MerchantSmtpTransportFactory::class, $this->smtp);
        $sent = 0;
        Http::fake(['api.telegram.org/*' => function () use (&$sent) {
            return Http::response(['ok' => true, 'result' => ['message_id' => ++$sent]], 200);
        }]);
        $this->bot = ChannelAccount::create([
            'organization_id' => $this->organization->id, 'channel' => 'telegram', 'external_id' => 'bot-9',
            'credentials' => ['bot_token' => 'tok', 'webhook_updates' => 'callback_query'],
            'status' => ChannelAccount::STATUS_ACTIVE, 'created_by' => 0,
        ]);
        ChannelAccount::create([
            'organization_id' => $this->organization->id, 'channel' => Channel::EMAIL, 'external_id' => 'org:' . $this->organization->id,
            'name' => 'متجر', 'username' => 'sales@shop.example',
            'credentials' => ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'sales@shop.example', 'password' => 'pw'],
            'status' => ChannelAccount::STATUS_ACTIVE, 'created_by' => $this->owner->id,
        ]);
    }

    /** @return array<int, Contact> */
    private function customers(int $count, array $attributes = []): array
    {
        return array_map(function ($i) use ($attributes) {
            $n = $this->nextPhone++;

            return $this->customer('+96650000' . $n, 'عميل ' . $i, ['email' => "c{$n}@example.com"] + $attributes);
        }, range(1, $count));
    }

    /** @return array<int, Contact> */
    private function telegramCustomers(int $count): array
    {
        return array_map(fn ($i) => $this->customer('', 'سالم ' . $i, [
            'channel' => 'telegram', 'channel_identifier' => '555' . $i, 'channel_account_id' => $this->bot->id, 'phone' => null,
        ]), range(1, $count));
    }

    /** حملة جارية على القناة ومعها سجلاتها. */
    private function running(string $channel, int $count): Campaign
    {
        if ($channel === Channel::WHATSAPP) {
            return $this->ongoingCampaign($this->template(), $this->customers($count));
        }

        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'رسالة', 'channel' => $channel,
            'channel_account_id' => $channel === Channel::TELEGRAM ? $this->bot->id : null, 'template_id' => null, 'contact_group_id' => 0,
            'metadata' => '[]', 'message_payload' => json_encode(['text' => 'عرض', 'media' => null, 'subject' => 'عرض'], JSON_UNESCAPED_UNICODE),
            'created_by' => $this->owner->id, 'status' => 'ongoing', 'scheduled_at' => now(),
        ])->fresh();
        foreach ($channel === Channel::TELEGRAM ? $this->telegramCustomers($count) : $this->customers($count) as $contact) {
            CampaignLog::create(['campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => 'pending']);
        }

        return $campaign;
    }

    private function sentOn(string $channel): int
    {
        return match ($channel) {
            Channel::WHATSAPP => count($this->templatesSent()),
            Channel::TELEGRAM => collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/sendMessage'))->count(),
            Channel::EMAIL => count($this->smtp->sent()),
        };
    }

    private function messageForm(string $channel): array
    {
        return [
            'name' => 'عرض', 'channel' => $channel, 'subject' => 'عرض', 'message_text' => 'أهلاً',
            'contacts' => 'all', 'skip_schedule' => true,
        ];
    }

    private function resend(Campaign $campaign)
    {
        return $this->actingAs($this->owner)->withSession(['current_organization' => $this->organization->id])
            ->post('/campaigns/' . $campaign->uuid . '/resend-failed');
    }

    /** @return array<string, array{0: string}> */
    public static function campaignChannels(): array
    {
        return ['whatsapp' => ['whatsapp'], 'telegram' => ['telegram'], 'email' => ['email']];
    }

    // ───────────────────── الإنشاء ─────────────────────

    public function test_a_campaign_on_a_closed_channel_is_refused(): void
    {
        $this->customers(1);
        $this->telegramCustomers(1);
        $this->closeChannels(Channel::WHATSAPP, Channel::EMAIL);

        foreach ([Channel::WHATSAPP => $this->webForm($this->template(), 'all'), Channel::EMAIL => $this->messageForm(Channel::EMAIL)] as $channel => $form) {
            $this->createFromWeb($form)->assertStatus(422)->assertJsonValidationErrors(['channel' => PlanChannels::message($channel)]);
        }
        $this->assertSame(0, Campaign::count());

        // والقناة المفتوحة تعمل.
        $this->createFromWeb($this->messageForm(Channel::TELEGRAM))->assertRedirect();
        $this->assertSame(Channel::TELEGRAM, Campaign::sole()->channel);
    }

    public function test_selected_contacts_are_refused_too(): void
    {
        $uuids = array_map(fn (Contact $contact) => (string) $contact->uuid, $this->customers(2));
        $this->closeChannels(Channel::WHATSAPP);

        $this->createFromWeb($this->webForm($this->template(), '', ['contacts' => null, 'audience' => 'contacts', 'contact_uuids' => json_encode($uuids)]))
            ->assertStatus(422)->assertJsonValidationErrors(['channel']);
    }

    public function test_the_picker_marks_the_closed_channel(): void
    {
        $this->closeChannels(Channel::TELEGRAM);

        $options = collect(CampaignChannels::options($this->organization->id, true))->keyBy('value');

        $this->assertFalse($options['telegram']['available']);
        $this->assertTrue($options['telegram']['connected']);
        $this->assertTrue($options['whatsapp']['available']);
        $this->assertTrue($options['email']['available']);
    }

    // ───────────────────── حملة جارية ─────────────────────

    /**
     * بعضها أُرسل ثم أُقفلت القناة: الباقي يُغلق مرة واحدة، لا إعادة تلقائية
     * ولا نقل من المجموعات، والحملة تكتمل.
     *
     * @dataProvider campaignChannels
     */
    public function test_the_rest_of_a_running_campaign_is_closed_at_once(string $channel): void
    {
        $failed = $this->group([], 'الفاشلون');
        $this->setRetrySettings(true, [1], (string) $failed->uuid);
        $campaign = $this->running($channel, 25);
        $contacts = CampaignLog::where('campaign_id', $campaign->id)->pluck('contact_id');
        $original = $this->group(Contact::whereIn('id', $contacts)->get()->all(), 'الأصلية');
        Queue::fake([RetryCampaignLogJob::class]);
        $this->dispatcherTick();
        $sent = $this->sentOn($channel);
        $this->assertGreaterThan(0, $sent);
        $this->assertLessThan(25, $sent);

        $this->closeChannels($channel);
        $this->dispatcherTick();

        $this->assertSame($sent, $this->sentOn($channel));
        $logs = CampaignLog::where('campaign_id', $campaign->id)->get()->groupBy('status');
        $this->assertCount($sent, $logs['success']);
        $this->assertCount(25 - $sent, $logs['failed']);
        foreach ($logs['failed'] as $log) {
            $this->assertTrue(CampaignPlanChannel::isPlanFailure($log->getRawOriginal('metadata')));
        }
        Queue::assertNotPushed(RetryCampaignLogJob::class);
        $this->assertSame('completed', $campaign->fresh()->status);
        $this->assertSame(0, DB::table('contact_contact_group')->where('contact_group_id', $failed->id)->count());
        $this->assertSame(25, DB::table('contact_contact_group')->where('contact_group_id', $original->id)->count());
    }

    /** حملات القناة المفتوحة ومنشأة أخرى على باقة أخرى لا تُمس. */
    public function test_other_channels_and_organizations_keep_sending(): void
    {
        $whatsapp = $this->running(Channel::WHATSAPP, 2);
        $telegram = $this->running(Channel::TELEGRAM, 2);
        $other = $this->makeOrganization(\App\Models\User::factory()->create(['role' => 'user']));
        $foreign = $this->ongoingCampaign($this->template('foreign'), [$this->customer('+966500009999', 'غريب', [], $other)], ['organization_id' => $other->id]);
        $this->closeChannels(Channel::TELEGRAM);

        $this->dispatcherTick();

        $this->assertSame(2, CampaignLog::where('campaign_id', $whatsapp->id)->where('status', 'success')->count());
        $this->assertSame(1, CampaignLog::where('campaign_id', $foreign->id)->where('status', 'success')->count());
        $this->assertSame(2, CampaignLog::where('campaign_id', $telegram->id)->where('status', 'failed')->count());
        $this->assertSame(0, $this->sentOn(Channel::TELEGRAM));
    }

    /** اشتراك منتهٍ ليس من شأن قناة الباقة: السجلات لا تُغلق برمزها. */
    public function test_an_ended_subscription_is_not_closed_by_the_channel(): void
    {
        $campaign = $this->running(Channel::WHATSAPP, 1);
        $this->closeChannels(Channel::WHATSAPP);
        \App\Models\Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => now()->subDay()]);

        $this->assertFalse(CampaignPlanChannel::blocks($campaign));
    }

    /**
     * رسالة خرجت من الموزع ثم أُقفلت القناة قبل أن ترسل: تفشل بالرمز نفسه، بلا
     * إعادة ولا نقل، وتبقى جهتها في مجموعاتها.
     *
     * @dataProvider campaignChannels
     */
    public function test_a_message_already_in_the_queue_is_stopped_at_sending(string $channel): void
    {
        $failed = $this->group([], 'الفاشلون');
        $this->setRetrySettings(true, [1], (string) $failed->uuid);
        $campaign = $this->running($channel, 1);
        $log = CampaignLog::where('campaign_id', $campaign->id)->sole();
        $original = $this->group([Contact::find($log->contact_id)], 'الأصلية');
        $this->closeChannels($channel);
        Queue::fake([RetryCampaignLogJob::class]);

        (new ProcessSingleCampaignLogJob($log))->handle();

        $this->assertSame(0, $this->sentOn($channel));
        $this->assertSame('failed', $log->fresh()->status);
        $this->assertTrue(CampaignPlanChannel::isPlanFailure($log->fresh()->getRawOriginal('metadata')));
        Queue::assertNotPushed(RetryCampaignLogJob::class);
        $this->assertSame('completed', $campaign->fresh()->status);
        $this->assertSame([$original->id], DB::table('contact_contact_group')->where('contact_id', $log->contact_id)->pluck('contact_group_id')->all());
    }

    // ───────────────────── الإعادة ─────────────────────

    /** إعادة تلقائية حان موعدها والقناة مقفولة. */
    public function test_a_scheduled_retry_stops(): void
    {
        $this->setRetrySettings(true, [1]);
        $campaign = $this->running(Channel::WHATSAPP, 1);
        $log = CampaignLog::where('campaign_id', $campaign->id)->sole();
        $log->update(['status' => 'failed', 'metadata' => json_encode(['error' => ['message' => 'temporary', 'code' => 131000]])]);
        $this->closeChannels(Channel::WHATSAPP);

        (new RetryCampaignLogJob($this->organization->id, $log->id, 0))->handle();

        $this->assertSame([], $this->templatesSent());
        $this->assertTrue(CampaignPlanChannel::isPlanFailure($log->fresh()->getRawOriginal('metadata')));
        $this->assertSame(CampaignPlanChannel::ATTEMPT_REASON, CampaignMessageAttempt::where('campaign_log_id', $log->id)->sole()->failure_reason);
        $this->assertSame('completed', $campaign->fresh()->status);
        $this->assertFalse(app(CampaignRetryService::class)->scheduleNextRetry($log->fresh()));
    }

    /** @dataProvider campaignChannels */
    public function test_the_failed_messages_are_resent_after_the_channel_opens(string $channel): void
    {
        $campaign = $this->running($channel, 2);
        $this->closeChannels($channel);
        $this->dispatcherTick();
        $this->assertSame('completed', $campaign->fresh()->status);

        $this->resend($campaign)->assertSessionHas('status', ['type' => 'error', 'message' => PlanChannels::message($channel)]);
        $this->assertSame(2, CampaignLog::where('campaign_id', $campaign->id)->where('status', 'failed')->count());

        $this->openChannels($channel);
        $this->resend($campaign)->assertSessionHas('status.type', 'success');
        $this->dispatcherTick();

        $this->assertSame(2, $this->sentOn($channel));
        $this->assertSame(2, CampaignLog::where('campaign_id', $campaign->id)->where('status', 'success')->count());
    }

    /** حملة مجدولة، وفي موعدها القناة مقفولة: تكتمل بلا إرسال بدل أن تبقى جارية. */
    public function test_a_scheduled_campaign_reaching_its_time_is_closed(): void
    {
        $this->customers(3);
        $this->createFromWeb($this->webForm($this->template(), 'all'))->assertRedirect();
        $this->closeChannels(Channel::WHATSAPP);

        $this->schedulerMinute();
        $this->dispatcherTick();

        $this->assertSame([], $this->templatesSent());
        $this->assertSame('completed', Campaign::sole()->status);
    }

    /** ما يقرؤه التاجر في سجل الحملة. */
    public function test_the_log_explains_the_reason(): void
    {
        $this->assertSame(CampaignPlanChannel::EXPLANATION, \App\Support\WhatsappErrorExplainer::SKIP_EXPLANATIONS[PlanChannels::CODE]);
        $this->assertStringContainsString("channel_not_in_plan: '" . CampaignPlanChannel::EXPLANATION . "'", file_get_contents(collect(glob(resource_path('js/*/whatsappErrors.js')))->first()));
    }
}

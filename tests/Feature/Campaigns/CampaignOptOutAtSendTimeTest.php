<?php

namespace Tests\Feature\Campaigns;

use App\Jobs\ProcessSingleCampaignLogJob;
use App\Jobs\RetryCampaignLogJob;
use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\CampaignLogRetry;
use App\Models\CampaignMessageAttempt;
use App\Models\Contact;
use App\Services\CampaignResendService;
use App\Services\CampaignRetryService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Modules\FlowBuilder\Services\ActionExecutionService;

/**
 * الانسحاب يُحترم لحظة الإرسال، لا لحظة إنشاء السجلّات وحدها.
 *
 * الحملة تكتب سجلّات جمهورها مرّة واحدة ثم تُرسلها على دفعات — ساعاتٍ لحملة
 * كبيرة، وأياماً مع «الانتظار بين كل 10». فالعميل الذي يضغط «إيقاف» على
 * الحملة الأولى كان يصله ما بقي من سجلّاته: الحملة الثانية المجدولة، وإعادة
 * المحاولة التلقائية، وزرّ «إعادة إرسال الفاشل». وهذا ما وصفه التاجر: أزال
 * العميل نفسه ثم وصلته حملة «الكل».
 */
class CampaignOptOutAtSendTimeTest extends CampaignTestCase
{
    /** العميل يمرّ بعقدة «Remove from Group» في مسار الإيقاف. */
    private function optOut(Contact $contact): void
    {
        (new ActionExecutionService($this->organization->id))->executeAction('remove_from_group', [], $contact->fresh());
        $this->assertNotNull($contact->fresh()->marketing_opted_out_at);
    }

    private function processEveryLog(Campaign $campaign): void
    {
        foreach (CampaignLog::where('campaign_id', $campaign->id)->orderBy('id')->get() as $log) {
            (new ProcessSingleCampaignLogJob($log))->handle();
        }
    }

    private function logOf(Campaign $campaign, Contact $contact): CampaignLog
    {
        return CampaignLog::where('campaign_id', $campaign->id)->where('contact_id', $contact->id)->sole();
    }

    /** @return array<int, string> أرقام من وصلهم قالب */
    private function templateRecipients(): array
    {
        return array_map(fn (array $message) => $message['to'], $this->templatesSent());
    }

    // ───────────────────── الإرسال الأول ─────────────────────

    public function test_a_contact_who_opts_out_after_logs_exist_is_not_sent(): void
    {
        $sara = $this->customer('+966500000011', 'سارة');
        $noura = $this->customer('+966500000012', 'نورة');
        $campaign = $this->ongoingCampaign($this->template(), [$sara, $noura]);

        $this->optOut($noura);
        $this->processEveryLog($campaign);

        $this->assertSame(['966500000011'], array_map(fn ($to) => ltrim($to, '+'), $this->templateRecipients()));
        $this->assertSame('success', $this->logOf($campaign, $sara)->status);
    }

    /** السجلّ يُغلق بسببٍ يقرؤه التاجر، ومحاولةٌ تشرح ما جرى للدعم. */
    public function test_the_skipped_log_carries_the_reason_and_an_attempt(): void
    {
        $noura = $this->customer('+966500000012', 'نورة');
        $campaign = $this->ongoingCampaign($this->template(), [$noura]);

        $this->optOut($noura);
        $this->processEveryLog($campaign);

        $log = $this->logOf($campaign, $noura);
        $this->assertSame('failed', $log->status);
        $this->assertNull($log->chat_id);
        $this->assertStringContainsString('"code":"marketing_opted_out"', (string) $log->getRawOriginal('metadata'));
        $this->assertSame(
            'Contact opted out of marketing',
            CampaignMessageAttempt::where('campaign_log_id', $log->id)->value('failure_reason')
        );
    }

    /** إغلاقٌ بلا إرسال لا يُبقي الحملة «جارية» تنتظر إعادة لن تأتي. */
    public function test_the_campaign_completes_with_retries_enabled(): void
    {
        Bus::fake([RetryCampaignLogJob::class]);
        $this->setRetrySettings(true, [1]);
        $sara = $this->customer('+966500000011', 'سارة');
        $noura = $this->customer('+966500000012', 'نورة');
        $campaign = $this->ongoingCampaign($this->template(), [$sara, $noura]);

        $this->optOut($noura);
        $this->processEveryLog($campaign);

        $this->assertSame('completed', $campaign->fresh()->status);
        Bus::assertNotDispatched(RetryCampaignLogJob::class);
    }

    public function test_all_recipients_opted_out_completes_without_sending(): void
    {
        $noura = $this->customer('+966500000012', 'نورة');
        $salem = $this->customer('+966500000013', 'سالم');
        $campaign = $this->ongoingCampaign($this->template(), [$noura, $salem]);

        $this->optOut($noura);
        $this->optOut($salem);
        $this->processEveryLog($campaign);

        $this->assertSame([], $this->templatesSent());
        $this->assertSame('completed', $campaign->fresh()->status);
        $this->assertSame(2, (int) $campaign->fresh()->getCounts()->total_failed_count);
    }

    /** حملة تيليجرام تمرّ بالمهمّة نفسها: الانسحاب يوقفها أيضاً. */
    public function test_a_telegram_campaign_is_not_sent_to_a_contact_who_opted_out_after_logging(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            'api.telegram.org/*' => \Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => ['message_id' => 901]], 200),
        ]);
        $bot = \App\Models\ChannelAccount::create([
            'organization_id' => $this->organization->id, 'channel' => 'telegram', 'external_id' => 'bot-1',
            'credentials' => ['bot_token' => 'tok', 'webhook_updates' => 'callback_query'],
            'status' => \App\Models\ChannelAccount::STATUS_ACTIVE, 'created_by' => 0,
        ]);
        $ahmed = $this->customer('', 'أحمد', ['channel' => 'telegram', 'channel_identifier' => '777', 'channel_account_id' => $bot->id, 'phone' => null]);
        $campaign = new Campaign;
        $campaign->forceFill([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'تيليجرام',
            'channel' => 'telegram', 'channel_account_id' => $bot->id, 'template_id' => null, 'contact_group_id' => 0,
            'metadata' => '{}', 'message_payload' => json_encode(['text' => 'عرض اليوم', 'media' => null], JSON_UNESCAPED_UNICODE),
            'created_by' => $this->owner->id, 'status' => 'ongoing', 'scheduled_at' => now(),
        ])->save();
        CampaignLog::create(['campaign_id' => $campaign->id, 'contact_id' => $ahmed->id, 'status' => 'pending']);

        $this->optOut($ahmed);
        $this->processEveryLog($campaign);

        \Illuminate\Support\Facades\Http::assertNotSent(fn ($request) => str_contains($request->url(), '/sendMessage'));
        $this->assertSame('failed', $this->logOf($campaign, $ahmed)->status);
        $this->assertSame('completed', $campaign->fresh()->status);
    }

    // ───────────────────── إعادة المحاولة التلقائية ─────────────────────

    public function test_a_scheduled_retry_is_dropped_after_opt_out(): void
    {
        Bus::fake([RetryCampaignLogJob::class]);
        $failedGroup = $this->group([], 'الفاشلون');
        $this->setRetrySettings(true, [1], (string) $failedGroup->uuid);
        $this->fakeGraphSequence([131049]);
        $noura = $this->customer('+966500000012', 'نورة');
        $campaign = $this->ongoingCampaign($this->template(), [$noura]);
        $this->processEveryLog($campaign);
        $log = $this->logOf($campaign, $noura);
        $this->assertSame('failed', $log->status);
        Bus::assertDispatched(RetryCampaignLogJob::class);

        $this->optOut($noura);
        (new RetryCampaignLogJob($this->organization->id, $log->id, 0))->handle();

        $this->assertCount(1, $this->templatesSent(), 'the retry reached a customer who opted out');
        $this->assertSame(0, CampaignLogRetry::where('campaign_log_id', $log->id)->count());
        $this->assertFalse(DB::table('contact_contact_group')->where('contact_id', $noura->id)->where('contact_group_id', $failedGroup->id)->exists());
        $this->assertStringContainsString('"code":"marketing_opted_out"', (string) $log->fresh()->getRawOriginal('metadata'));
        $this->assertSame('completed', $campaign->fresh()->status);
    }

    /** فشلٌ قديم لمن انسحب بعده: لا يُعدّ «ينتظر إعادة»، ولا تُجدول له. */
    public function test_a_failed_log_of_an_opted_out_contact_is_not_retryable(): void
    {
        Bus::fake([RetryCampaignLogJob::class]);
        $this->setRetrySettings(true, [1]);
        $this->fakeGraphSequence([131049]);
        $noura = $this->customer('+966500000012', 'نورة');
        $campaign = $this->ongoingCampaign($this->template(), [$noura]);
        $this->processEveryLog($campaign);
        $log = $this->logOf($campaign, $noura);
        $retries = app(CampaignRetryService::class);
        $this->assertTrue($retries->hasRetryableFailures($campaign->fresh()));

        $this->optOut($noura);

        $this->assertFalse($retries->hasRetryableFailures($campaign->fresh()));
        $this->assertFalse($retries->scheduleNextRetry($log->fresh()));
        $this->assertTrue($retries->completeIfDone($campaign->id));
    }

    /** بلاغ فشل متأخّر لمن انسحب: لا يُعيد فتح الحملة ولا يُجدول إعادة. */
    public function test_a_late_failure_webhook_does_not_reopen_the_campaign(): void
    {
        Bus::fake([RetryCampaignLogJob::class]);
        $this->setRetrySettings(true, [1]);
        $noura = $this->customer('+966500000012', 'نورة');
        $campaign = $this->ongoingCampaign($this->template(), [$noura]);
        $this->processEveryLog($campaign);
        $log = $this->logOf($campaign, $noura);
        $this->assertSame('completed', $campaign->fresh()->status);

        $this->optOut($noura);
        $this->whatsappStatus($this->chatOf($log)->wam_id, 'failed', ['errors' => [['code' => 131049, 'title' => 'Per-user marketing limit']]]);

        $this->assertSame('completed', $campaign->fresh()->status);
        Bus::assertNotDispatched(RetryCampaignLogJob::class);
    }

    // ───────────────────── إعادة إرسال الفاشل ─────────────────────

    public function test_resend_and_its_count_skip_opted_out_contacts(): void
    {
        $this->fakeGraphSequence([131049, 131049]);
        $sara = $this->customer('+966500000011', 'سارة');
        $noura = $this->customer('+966500000012', 'نورة');
        $campaign = $this->ongoingCampaign($this->template(), [$sara, $noura]);
        $this->processEveryLog($campaign);
        $resend = app(CampaignResendService::class);
        $this->assertCount(2, $resend->resendableLogIds($campaign->id));

        $this->optOut($noura);

        $this->assertSame([$this->logOf($campaign, $sara)->id], $resend->resendableLogIds($campaign->id)->values()->all());

        Bus::fake([\App\Jobs\ProcessCampaignMessagesJob::class]);
        $this->assertSame(1, $resend->resend($campaign->fresh()));
        $this->assertSame('pending', $this->logOf($campaign, $sara)->status);
        $this->assertSame('failed', $this->logOf($campaign, $noura)->status);
    }
}

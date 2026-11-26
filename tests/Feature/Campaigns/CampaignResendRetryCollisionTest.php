<?php

namespace Tests\Feature\Campaigns;

use App\Jobs\RetryCampaignLogJob;
use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\CampaignLogRetry;
use App\Models\CampaignMessageAttempt;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * «إعادة إرسال الفاشل» اليدوية والإعادة التلقائية على سجلّ واحد.
 *
 * كانت الإعادة التلقائية تحجز رقم المحاولة retryIndex + 2، والإعادة اليدوية
 * تأخذ الرقم التالي من السلسلة نفسها. فإن سبقت اليدوية وفشلت، وجدت التلقائية
 * رقمها محجوزاً فتوقّفت بلا إرسال ولا جدولة، وبقي السجلّ «فاشلاً ينتظر
 * إعادة» والحملة «جارية» إلى الأبد.
 */
class CampaignResendRetryCollisionTest extends CampaignTestCase
{
    private function resendFromWeb(Campaign $campaign): void
    {
        $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->post('/campaigns/' . $campaign->uuid . '/resend-failed')
            ->assertSessionHas('status.type', 'success');
        $this->dispatcherTick();
    }

    /** @return list<int> */
    private function attemptNumbers(CampaignLog $log): array
    {
        return CampaignMessageAttempt::where('campaign_log_id', $log->id)->orderBy('attempt_number')->pluck('attempt_number')->map(fn ($n) => (int) $n)->all();
    }

    public function test_an_automatic_retry_after_a_failed_manual_resend_still_goes_out(): void
    {
        Bus::fake([RetryCampaignLogJob::class]);
        $this->setRetrySettings(true, [2, 6]);
        // الأولى تفشل، واليدوية تفشل، والتلقائية تنجح.
        $this->fakeGraphSequence([131049, 131049]);
        $campaign = $this->ongoingCampaign($this->template(), [$this->customer('+966500000011', 'سارة')]);
        $log = CampaignLog::where('campaign_id', $campaign->id)->sole();

        $this->dispatcherTick();
        $this->assertSame('failed', $log->fresh()->status);

        $this->resendFromWeb($campaign);
        $this->assertSame('failed', $log->fresh()->status);
        $this->assertSame([1, 2], $this->attemptNumbers($log));

        // الإعادة التلقائية الأولى (المجدولة بعد الفشل الأول) يحين موعدها.
        (new RetryCampaignLogJob($this->organization->id, $log->id, 0))->handle();

        $this->assertCount(3, $this->templatesSent());
        $this->assertSame('success', $log->fresh()->status);
        $this->assertSame([1, 2, 3], $this->attemptNumbers($log));
        $this->assertSame(1, CampaignLogRetry::where('campaign_log_id', $log->id)->count());
        $this->assertSame('completed', $campaign->fresh()->status);
    }

    /**
     * Laravel يُعيد المهمّة نفسها بعد سقوط العامل: لا تُرسل مرّتين. فحص عدد
     * الإعادات يمنعها، لا رقم المحاولة.
     */
    public function test_the_same_retry_run_twice_sends_once(): void
    {
        Bus::fake([RetryCampaignLogJob::class]);
        $this->setRetrySettings(true, [2, 6]);
        $this->fakeGraphSequence([131049, 131049]);
        $campaign = $this->ongoingCampaign($this->template(), [$this->customer('+966500000011', 'سارة')]);
        $log = CampaignLog::where('campaign_id', $campaign->id)->sole();
        $this->dispatcherTick();

        (new RetryCampaignLogJob($this->organization->id, $log->id, 0))->handle();
        (new RetryCampaignLogJob($this->organization->id, $log->id, 0))->handle();

        $this->assertCount(2, $this->templatesSent());
        $this->assertSame([1, 2], $this->attemptNumbers($log));
    }

    /**
     * failed() لا يبلغه Laravel إلّا بعد ثلاث رميات قبل الحجز (إعادة المهمّة
     * بعد الحجز تقف عند فحص existingRetries بلا رمي). فمحاولةٌ «جارية» على
     * السجلّ ليست لها: إعادةٌ يدوية تُرسل الآن. تبقى كما هي، وتُسجَّل محاولة
     * جديدة بالرقم الحرّ التالي.
     */
    public function test_a_failed_retry_job_leaves_another_jobs_attempt_alone(): void
    {
        Bus::fake([RetryCampaignLogJob::class]);
        $this->setRetrySettings(true, [2, 6]);
        $campaign = $this->ongoingCampaign($this->template(), [$this->customer('+966500000011', 'سارة')]);
        $log = CampaignLog::where('campaign_id', $campaign->id)->sole();
        foreach ([1 => 'failed', 2 => 'failed', 3 => 'ongoing'] as $number => $status) {
            CampaignMessageAttempt::create([
                'campaign_id' => $campaign->id, 'campaign_log_id' => $log->id, 'contact_id' => $log->contact_id,
                'channel' => 'whatsapp', 'attempt_number' => $number, 'is_retry' => $number > 1,
                'status' => $status, 'failure_reason' => $status === 'failed' ? 'manual #' . $number : null, 'executed_at' => now(),
            ]);
        }

        (new RetryCampaignLogJob($this->organization->id, $log->id, 0))->failed(new \RuntimeException('database gone'));

        $attempts = CampaignMessageAttempt::where('campaign_log_id', $log->id)->orderBy('attempt_number')->get()->keyBy('attempt_number');
        $this->assertCount(4, $attempts);
        $this->assertSame('manual #2', $attempts[2]->failure_reason);
        $this->assertSame('ongoing', $attempts[3]->status);
        $this->assertNull($attempts[3]->failure_reason);
        $this->assertSame('Queue job failed: database gone', $attempts[4]->failure_reason);
    }

    /** فشلت قبل أن تحجز: محاولة جديدة بالرقم الحرّ التالي، لا فوق اليدوية. */
    public function test_a_retry_job_that_failed_before_claiming_records_a_new_attempt(): void
    {
        Bus::fake([RetryCampaignLogJob::class]);
        $this->setRetrySettings(true, [2, 6]);
        $campaign = $this->ongoingCampaign($this->template(), [$this->customer('+966500000011', 'سارة')]);
        $log = CampaignLog::where('campaign_id', $campaign->id)->sole();
        $log->update(['status' => 'failed']);
        foreach ([1, 2] as $number) {
            CampaignMessageAttempt::create([
                'campaign_id' => $campaign->id, 'campaign_log_id' => $log->id, 'contact_id' => $log->contact_id,
                'channel' => 'whatsapp', 'attempt_number' => $number, 'is_retry' => $number > 1,
                'status' => 'failed', 'failure_reason' => 'manual #' . $number, 'executed_at' => now(),
            ]);
        }

        (new RetryCampaignLogJob($this->organization->id, $log->id, 0))->failed(new \RuntimeException('redis down'));

        $attempts = CampaignMessageAttempt::where('campaign_log_id', $log->id)->orderBy('attempt_number')->get()->keyBy('attempt_number');
        $this->assertSame('manual #2', $attempts[2]->failure_reason);
        $this->assertSame('Queue job failed: redis down', $attempts[3]->failure_reason);
    }

    /** كاتبٌ آخر يأخذ رقم المحاولة لحظة الحجز (مرّةً واحدة). */
    private function takeTheNextAttemptNumberOnce(): void
    {
        $taken = false;
        CampaignMessageAttempt::creating(function (CampaignMessageAttempt $attempt) use (&$taken) {
            if ($taken) {
                return;
            }
            $taken = true;
            DB::table('campaign_message_attempts')->insert([
                'campaign_id' => $attempt->campaign_id, 'campaign_log_id' => $attempt->campaign_log_id,
                'contact_id' => $attempt->contact_id, 'channel' => $attempt->channel,
                'attempt_number' => $attempt->attempt_number, 'is_retry' => 1,
                'status' => 'ongoing', 'executed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /** failed(): رقمٌ سُبق إليه لحظة الحجز يُجرَّب بعده التالي. */
    public function test_a_failed_retry_job_takes_the_next_number_when_its_number_is_taken(): void
    {
        Bus::fake([RetryCampaignLogJob::class]);
        $this->setRetrySettings(true, [2, 6]);
        $campaign = $this->ongoingCampaign($this->template(), [$this->customer('+966500000011', 'سارة')]);
        $log = CampaignLog::where('campaign_id', $campaign->id)->sole();
        $log->update(['status' => 'failed']);
        CampaignMessageAttempt::create([
            'campaign_id' => $campaign->id, 'campaign_log_id' => $log->id, 'contact_id' => $log->contact_id,
            'channel' => 'whatsapp', 'attempt_number' => 1, 'is_retry' => false, 'status' => 'failed', 'executed_at' => now(),
        ]);
        $this->takeTheNextAttemptNumberOnce();

        (new RetryCampaignLogJob($this->organization->id, $log->id, 0))->failed(new \RuntimeException('database gone'));

        $attempts = CampaignMessageAttempt::where('campaign_log_id', $log->id)->orderBy('attempt_number')->get()->keyBy('attempt_number');
        $this->assertSame('ongoing', $attempts[2]->status);
        $this->assertSame('Queue job failed: database gone', $attempts[3]->failure_reason);
    }

    /** الإعادة التلقائية: رقمها أُخذ لحظة الحجز، فتأخذ التالي وتُرسل ولا تقف. */
    public function test_an_automatic_retry_whose_number_is_taken_takes_the_next_one_and_sends(): void
    {
        Bus::fake([RetryCampaignLogJob::class]);
        $this->setRetrySettings(true, [2, 6]);
        $this->fakeGraphSequence([131049]);
        $campaign = $this->ongoingCampaign($this->template(), [$this->customer('+966500000011', 'سارة')]);
        $log = CampaignLog::where('campaign_id', $campaign->id)->sole();
        $this->dispatcherTick();
        $this->takeTheNextAttemptNumberOnce();

        (new RetryCampaignLogJob($this->organization->id, $log->id, 0))->handle();

        $this->assertCount(2, $this->templatesSent());
        $this->assertSame('success', $log->fresh()->status);
        $this->assertSame([1, 2, 3], $this->attemptNumbers($log));
    }

    // ───────────── campaigns:close-stranded-retries ─────────────

    private int $nextPhone = 500001000;

    /** حملة علقت قبل الإصلاح: فاشل «ينتظر إعادة» لن تأتي، وآخر نشاط قبل أيام. */
    private function strandedCampaign(string $lastActivity = '-10 days', array $attributes = []): Campaign
    {
        $campaign = $this->ongoingCampaign($this->template(), [$this->customer('+966' . $this->nextPhone++, 'سارة')], $attributes);
        $log = CampaignLog::where('campaign_id', $campaign->id)->sole();
        $at = now()->modify($lastActivity)->format('Y-m-d H:i:s');
        DB::table('campaign_logs')->where('id', $log->id)->update(['status' => 'failed', 'metadata' => '{"error":"x"}', 'updated_at' => $at]);
        foreach ([1, 2] as $number) {
            CampaignMessageAttempt::create([
                'campaign_id' => $campaign->id, 'campaign_log_id' => $log->id, 'contact_id' => $log->contact_id,
                'channel' => 'whatsapp', 'attempt_number' => $number, 'is_retry' => $number > 1,
                'status' => 'failed', 'executed_at' => $at,
            ]);
        }

        return $campaign;
    }

    public function test_a_stranded_campaign_is_completed_and_its_failures_stay_resendable(): void
    {
        $this->setRetrySettings(true, [2, 6]);
        $campaign = $this->strandedCampaign();
        $this->dispatcherTick();
        $this->assertSame('ongoing', $campaign->fresh()->status, 'the completion sweep alone never closes it');

        $this->artisan('campaigns:close-stranded-retries')->assertSuccessful();

        $this->assertSame('completed', $campaign->fresh()->status);
        $log = CampaignLog::where('campaign_id', $campaign->id)->sole();
        $this->assertSame('failed', $log->status);
        $this->assertSame('{"error":"x"}', $log->getRawOriginal('metadata'));
        $this->assertSame(1, app(\App\Services\CampaignResendService::class)->resendableLogIds($campaign->id)->count());
    }

    /**
     * الـ migration التي تُشغّل الأمر مرّة عند الرفع (deploy.sh يشغّل migrate):
     * العالقة تُكمَل، والتي نشاطها قريب تبقى.
     */
    public function test_the_deploy_migration_closes_stranded_campaigns_once(): void
    {
        $this->setRetrySettings(true, [2, 6]);
        $stranded = $this->strandedCampaign();
        $recent = $this->strandedCampaign('-2 days');

        (require base_path('database/migrations/2026_11_25_000100_close_stranded_campaign_retries.php'))->up();

        $this->assertSame('completed', $stranded->fresh()->status);
        $this->assertSame('ongoing', $recent->fresh()->status);
        $this->assertSame('failed', CampaignLog::where('campaign_id', $stranded->id)->sole()->status);
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $this->setRetrySettings(true, [2, 6]);
        $campaign = $this->strandedCampaign();

        $this->artisan('campaigns:close-stranded-retries', ['--dry-run' => true])
            ->expectsOutputToContain((string) $campaign->id)
            ->assertSuccessful();

        $this->assertSame('ongoing', $campaign->fresh()->status);
    }

    /**
     * آخر نشاط أقرب من أطول فترة يسمح بها الإعداد (168 ساعة) + يوم: قد تكون
     * إعادةٌ في الطابور جُدولت قبل أن يقصّر التاجر فتراته. لا الفترات الحالية.
     */
    public function test_a_campaign_with_activity_inside_the_longest_allowed_interval_is_left_alone(): void
    {
        $this->setRetrySettings(true, [2, 6]);
        $recent = $this->strandedCampaign('-191 hours');
        $old = $this->strandedCampaign('-193 hours');

        $this->artisan('campaigns:close-stranded-retries')->assertSuccessful();

        $this->assertSame('ongoing', $recent->fresh()->status);
        $this->assertSame('completed', $old->fresh()->status);
    }

    /** فترةٌ أطول من 168 (التطبيق لا يحدّها): الهامش منها. */
    public function test_a_longer_interval_widens_the_margin(): void
    {
        $this->setRetrySettings(true, [300]);
        $campaign = $this->strandedCampaign('-13 days');

        $this->artisan('campaigns:close-stranded-retries')->assertSuccessful();

        $this->assertSame('ongoing', $campaign->fresh()->status);
    }

    /** محاولةٌ قريبة وسجلّها قديم (لم يتغيّر بعدها): الحملة لا تُكمَل. */
    public function test_a_recent_attempt_keeps_its_campaign_open(): void
    {
        $this->setRetrySettings(true, [2, 6]);
        $campaign = $this->strandedCampaign();
        CampaignMessageAttempt::where('campaign_id', $campaign->id)->where('attempt_number', 2)->update(['executed_at' => now()->subDay()]);

        $this->artisan('campaigns:close-stranded-retries')->assertSuccessful();

        $this->assertSame('ongoing', $campaign->fresh()->status);
    }

    /** بلاغ فشل وصل قبل ساعة (حدّث السجلّ) ومحاولاته قديمة: قد تكون إعادته في الطابور. */
    public function test_a_log_updated_recently_keeps_its_campaign_open(): void
    {
        $this->setRetrySettings(true, [2, 6]);
        $campaign = $this->strandedCampaign();
        DB::table('campaign_logs')->where('campaign_id', $campaign->id)->update(['updated_at' => now()->subHour()->format('Y-m-d H:i:s')]);

        $this->artisan('campaigns:close-stranded-retries')->assertSuccessful();

        $this->assertSame('ongoing', $campaign->fresh()->status);
    }

    /** لا فشل ينتظر إعادة (الإعادة معطّلة): ليست عالقة هنا، ومسح الإكمال يُكملها. */
    public function test_a_campaign_without_a_pending_retry_is_not_this_commands(): void
    {
        $campaign = $this->strandedCampaign();
        $this->setRetrySettings(false);

        $this->artisan('campaigns:close-stranded-retries')
            ->expectsOutputToContain('لا حملات عالقة.')
            ->assertSuccessful();

        $this->assertSame('ongoing', $campaign->fresh()->status);
    }

    public function test_a_campaign_still_sending_or_deleted_is_left_alone(): void
    {
        $this->setRetrySettings(true, [2, 6]);
        $sending = $this->strandedCampaign();
        $pending = CampaignLog::create(['campaign_id' => $sending->id, 'contact_id' => $this->customer('+966500000099', 'خالد')->id, 'status' => 'pending']);
        // قديمٌ هو أيضاً: الذي يمنع الإكمال أنه لم يُرسل، لا قرب النشاط.
        DB::table('campaign_logs')->where('id', $pending->id)->update(['updated_at' => now()->subDays(10)->format('Y-m-d H:i:s')]);
        $deleted = $this->strandedCampaign('-10 days', ['deleted_at' => now()]);

        $this->artisan('campaigns:close-stranded-retries')->assertSuccessful();

        $this->assertSame('ongoing', $sending->fresh()->status);
        $this->assertSame('ongoing', $deleted->fresh()->status);
    }

    public function test_one_organization_only(): void
    {
        $this->setRetrySettings(true, [2, 6]);
        $campaign = $this->strandedCampaign();

        $this->artisan('campaigns:close-stranded-retries', ['--org' => $this->organization->id + 1000])->assertSuccessful();
        $this->assertSame('ongoing', $campaign->fresh()->status);

        $this->artisan('campaigns:close-stranded-retries', ['--org' => $this->organization->id])->assertSuccessful();
        $this->assertSame('completed', $campaign->fresh()->status);
    }
}

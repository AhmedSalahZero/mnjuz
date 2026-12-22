<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\CampaignLogRetry;
use App\Models\CampaignMessageAttempt;
use App\Models\Organization;
use App\Services\CampaignRetryService;
use App\Services\WhatsappService;
use App\Traits\TemplateTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RetryCampaignLogJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, TemplateTrait;

    public $timeout = 300;
    public $tries = 3;

    /**
     * TTL (seconds) for the ShouldBeUnique lock. Without this, a worker
     * crashing mid-handle could leak the lock forever and silently block
     * any future retry of this attempt.
     */
    public $uniqueFor = 3600;

    private $organizationId;
    private $campaignLogId;
    protected $retryIndex;
    private $whatsappService;

    public function __construct(int $organizationId, int $campaignLogId, int $retryIndex)
    {
        $this->organizationId = $organizationId;
        $this->campaignLogId = $campaignLogId;
        $this->retryIndex = $retryIndex;
    }

    public function uniqueId()
    {
        return $this->campaignLogId . '-' . $this->retryIndex;
    }

    public function handle(): void
    {
        $retryService = app(CampaignRetryService::class);

        // حدّ رسائل الشهر: يُسأل قبل المعاملة كي لا يجري العدّ والسجلّ مقفل.
        // وقناة الحملة في الباقة معه.
        $campaign = \App\Models\Campaign::find(CampaignLog::whereKey($this->campaignLogId)->value('campaign_id'));
        $channelClosed = \App\Services\Subscription\CampaignPlanChannel::blocks($campaign);
        $limitReached = !$channelClosed && \App\Services\Subscription\CampaignMessageLimit::blocks($campaign);

        // Phase 1 (TX): validate state, claim attempt slot, create retry row.
        $claim = DB::transaction(function () use ($retryService, $limitReached, $channelClosed) {
            $log = CampaignLog::with('campaign', 'contact')
                ->where('id', $this->campaignLogId)
                ->lockForUpdate()
                ->first();

            if (!$log || !$log->contact || $log->status !== 'failed') {
                return null;
            }

            // Campaign deleted or completed mid-flight: stop the chain.
            if (!$log->campaign || !empty($log->campaign->deleted_at)) {
                return null;
            }

            // Campaign currently paused (any non-ongoing, non-terminal state).
            // Reschedule rather than dropping the retry.
            if ($log->campaign->status !== 'ongoing') {
                if (in_array($log->campaign->status, ['scheduled', 'paused'], true)) {
                    return ['reschedule' => true];
                }
                return null;
            }

            $settings = $retryService->getCampaignRetrySettings($log->campaign);

            // Feature toggle was turned OFF mid-flight: stop sending retries
            // for this log. Do not advance attempt counters.
            if (!$settings['enabled']) {
                return ['stop' => true, 'campaign_id' => $log->campaign_id];
            }

            $existingRetries = $log->retries()->count();

            // Idempotency: if this exact retry index already executed, skip.
            if ($existingRetries !== $this->retryIndex) {
                return ['stop' => true, 'campaign_id' => $log->campaign_id];
            }

            if ($existingRetries >= $settings['max_retries']) {
                return ['stop' => true, 'campaign_id' => $log->campaign_id];
            }

            // الرقم الحرّ التالي لا retryIndex + 2: «إعادة إرسال الفاشل» اليدوية
            // تأخذ رقماً من السلسلة نفسها (ProcessSingleCampaignLogJob)، فكان
            // الرقم المحسوب محجوزاً فتتوقّف الإعادة بلا إرسال ولا جدولة، ويبقى
            // السجلّ «ينتظر إعادة» والحملة «جارية» إلى الأبد. وتكرار هذه المهمّة
            // نفسها يمنعه فحص existingRetries أعلاه.
            $attemptNumber = $retryService->resolveAttemptNumber($log)['number'];

            // انسحب بين الفشل والإعادة (تُجدول بعد ساعات): لا إعادة. لا صفّ
            // CampaignLogRetry ولا زيادة في العدّاد، فلا شيء أُرسل.
            if (app(\App\Services\MarketingOptOut::class)->blocksCampaignSend($log->contact, $log->campaign)) {
                $retryService->closeOptedOutLog($log, ['number' => $attemptNumber, 'is_retry' => true]);

                return ['stop' => true, 'campaign_id' => $log->campaign_id];
            }

            // أُقفلت القناة قبل موعد الإعادة: يُغلق بسببها ولا يُرسل.
            if ($channelClosed) {
                $retryService->closeChannelNotInPlanLog($log, ['number' => $attemptNumber, 'is_retry' => true]);

                return ['stop' => true, 'campaign_id' => $log->campaign_id];
            }

            // نفد حدّ رسائل الشهر قبل موعد الإعادة: يُغلق بسببه ولا يُرسل.
            if ($limitReached) {
                $retryService->closeLimitReachedLog($log, ['number' => $attemptNumber, 'is_retry' => true]);

                return ['stop' => true, 'campaign_id' => $log->campaign_id];
            }

            // تكرار هذه المهمّة نفسها أوقفه existingRetries أعلاه. فرقمٌ مأخوذ
            // هنا أخذه كاتبٌ لا يقفل السجلّ في اللحظة نفسها (failed() مهمّةٍ
            // أخرى): يُعاد حسابه مرّة، وإلّا وقفت الإعادة بلا إرسال ولا جدولة.
            $attempt = $retryService->claimAttempt($log, $attemptNumber, true)
                ?? $retryService->claimAttempt($log, $retryService->resolveAttemptNumber($log)['number'], true);
            if (!$attempt) {
                return ['stop' => true, 'campaign_id' => $log->campaign_id];
            }

            $retryLog = new CampaignLogRetry();
            $retryLog->campaign_log_id = $this->campaignLogId;
            $retryLog->status = 'ongoing';
            $retryLog->save();

            return [
                'log_id' => $log->id,
                'campaign_id' => $log->campaign_id,
                'organization_id' => $log->campaign->organization_id,
                'contact_uuid' => $log->contact->uuid,
                'created_by' => $log->campaign->created_by,
                'attempt_id' => $attempt->id,
                'retry_log_id' => $retryLog->id,
            ];
        });

        if ($claim === null) {
            return;
        }

        if (!empty($claim['reschedule'])) {
            // Re-queue this exact retry with a small delay so paused campaigns
            // can resume cleanly without losing scheduled retries.
            self::dispatch($this->organizationId, $this->campaignLogId, $this->retryIndex)
                ->onQueue('campaign-messages')
                ->delay(now()->addMinutes(15))
                ->afterCommit();
            return;
        }

        if (!empty($claim['stop'])) {
            $this->markCampaignAsCompletedIfDone($claim['campaign_id'] ?? null, $retryService);
            return;
        }

        // Phase 2 (no TX, no row lock): external WhatsApp call.
        $responseObject = null;
        $sendError = null;

        try {
            $this->organizationId = $claim['organization_id'];

            $log = CampaignLog::with('contact', 'campaign')->find($claim['log_id']);
            $campaign = $log->campaign;

            // نفس تفريع ProcessSingleCampaignLogJob: إعادة المحاولة يجب أن
            // تسلك مسار الإرسال نفسه، وإلّا نجحت المحاولة الأولى على
            // تيليجرام وفشلت إعادتها على قالب لا وجود له.
            if ($campaign && !$campaign->isTemplateCampaign()) {
                $responseObject = app(\App\Services\Messaging\ChannelCampaignSender::class)
                    ->send($campaign, $log->contact, $claim['created_by']);
            } else {
                $this->initializeWhatsappService();

                $template = $this->buildTemplateRequest(
                    $claim['campaign_id'],
                    $log->contact
                );

                $responseObject = $this->whatsappService->sendTemplateMessage(
                    $log->contact->uuid,
                    $template,
                    $claim['created_by'],
                    $claim['campaign_id']
                );
            }
        } catch (Throwable $e) {
            $sendError = $e;
            Log::error('RetryCampaignLogJob: send threw', [
                'campaign_log_id' => $claim['log_id'],
                'retry_index' => $this->retryIndex,
                'error' => $e->getMessage(),
            ]);
        }

        // Phase 3 (TX): persist outcome (success OR failure).
        $finalStatus = DB::transaction(function () use ($claim, $responseObject, $sendError, $retryService) {
            $log = CampaignLog::lockForUpdate()->find($claim['log_id']);
            $attempt = CampaignMessageAttempt::lockForUpdate()->find($claim['attempt_id']);
            $retryLog = CampaignLogRetry::lockForUpdate()->find($claim['retry_log_id']);

            if (!$log || !$attempt || !$retryLog) {
                return null;
            }

            if ($sendError !== null || $responseObject === null) {
                $reason = $sendError
                    ? 'Send threw: ' . $sendError->getMessage()
                    : 'No response from WhatsApp service';

                $retryLog->status = 'failed';
                $retryLog->metadata = json_encode(['error' => $reason]);
                $retryLog->save();

                $log->retry_count = ($log->retry_count ?? 0) + 1;
                $log->status = 'failed';
                $log->save();

                $retryService->finalizeAttempt($attempt, 'failed', $reason, null);

                return 'failed';
            }

            $status = ($responseObject->success === true) ? 'success' : 'failed';
            $retryLog->chat_id = $responseObject->data->chat->id ?? null;
            $retryLog->status = $status;

            unset($responseObject->success);
            if (property_exists($responseObject, 'data') && property_exists($responseObject->data, 'chat')) {
                unset($responseObject->data->chat);
            }

            $retryLog->metadata = json_encode($responseObject);
            $retryLog->save();

            $log->retry_count = ($log->retry_count ?? 0) + 1;
            $log->status = $status;
            $log->chat_id = $retryLog->chat_id;
            $log->metadata = $retryLog->metadata;
            $log->save();

            $failureReason = $status === 'failed'
                ? $retryService->extractFailureReason($responseObject)
                : null;

            $retryService->finalizeAttempt($attempt, $status, $failureReason, $responseObject);

            return $status;
        });

        // Phase 4 (post-commit): schedule next retry or close out the campaign.
        if ($finalStatus === 'failed') {
            $log = CampaignLog::with('campaign')->find($claim['log_id']);
            if ($log && !$retryService->scheduleNextRetry($log)) {
                $retryService->moveContactToFailedGroup($log);
            }
        }

        $this->markCampaignAsCompletedIfDone($claim['campaign_id'], $retryService);
    }

    public function failed(Throwable $exception): void
    {
        // Reached after Laravel's $tries are exhausted. The atomic claim has
        // already prevented duplicate sends; here we ensure:
        //  1. the failure is recorded for the user
        //  2. the next retry is still scheduled (if eligible) so a transient
        //     infrastructure issue doesn't kill the entire retry chain.
        $log = CampaignLog::with('campaign')->find($this->campaignLogId);
        if (!$log) {
            return;
        }

        $retryService = app(CampaignRetryService::class);

        // محاولةٌ جديدة بالرقم الحرّ التالي، تُحجز بإدراجٍ كما تُحجز كل محاولة
        // (claimAttempt: الفهرس الفريد يرفض رقماً سُبق إليه، فيُجرَّب التالي)،
        // لا updateOrCreate يكتب فوق محاولة غيرها: retryIndex + 2 قد يكون رقم
        // إعادةٍ يدوية، والرقم الحرّ قد تأخذه إعادةٌ يدوية في اللحظة نفسها. ولا
        // تُمسّ محاولةٌ «جارية»: إعادة المهمّة بعد الحجز تقف عند existingRetries
        // بلا رمي، فالجارية هنا لغيرها. ويبلغ Laravel هذا غالباً بعد رمياتٍ قبل
        // الحجز، ونادراً بعد نتيجةٍ حُفظت ثم رمت المرحلة الرابعة (جدولة التالية):
        // فتظهر محاولة «Queue job failed» بعد المحاولة الحقيقية، ولا تُمسّ تلك.
        $reason = 'Queue job failed: ' . $exception->getMessage();

        for ($try = 0; $try < 3; $try++) {
            $attempt = $retryService->claimAttempt($log, $retryService->resolveAttemptNumber($log)['number'], true);

            if ($attempt) {
                $retryService->finalizeAttempt($attempt, 'failed', $reason, null);
                break;
            }
        }

        if ($log->status === 'ongoing') {
            $log->status = 'failed';
            $log->save();
        }

        if ($log->status === 'failed') {
            $retryService->scheduleNextRetry($log);
        }
    }

    private function initializeWhatsappService(): void
    {
        $organization = Organization::find($this->organizationId);
        $config = $organization?->metadata
            ? json_decode($organization->metadata, true)
            : [];

        $accessToken = $config['whatsapp']['access_token'] ?? null;
        $apiVersion = config('graph.api_version');
        $appId = $config['whatsapp']['app_id'] ?? null;
        $phoneNumberId = $config['whatsapp']['phone_number_id'] ?? null;
        $wabaId = $config['whatsapp']['waba_id'] ?? null;

        $this->whatsappService = new WhatsappService(
            $accessToken,
            $apiVersion,
            $appId,
            $phoneNumberId,
            $wabaId,
            $this->organizationId
        );
    }

    private function markCampaignAsCompletedIfDone(?int $campaignId, CampaignRetryService $retryService): void
    {
        if (!$campaignId) {
            return;
        }

        $campaign = Campaign::find($campaignId);
        if (!$campaign || $campaign->status !== 'ongoing') {
            return;
        }

        $hasPendingOrOngoing = CampaignLog::where('campaign_id', $campaignId)
            ->whereIn('status', ['pending', 'ongoing'])
            ->exists();

        if ($hasPendingOrOngoing || $retryService->hasRetryableFailures($campaign)) {
            return;
        }

        $campaign->status = 'completed';
        $campaign->save();
    }
}

<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\CampaignMessageAttempt;
use App\Models\Chat;
use App\Models\Organization;
use App\Services\CampaignRetryService;
use App\Services\CampaignSendPace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcessCampaignMessagesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120;
    public $tries = 1;

    /**
     * Logs left in "ongoing" longer than this are considered orphaned by a
     * crashed worker and are reset to "failed" so the retry pipeline can
     * resume them. Must be larger than ProcessSingleCampaignLogJob::$timeout
     * (300s) plus any reasonable slack for queue latency.
     */
    private const STUCK_ONGOING_MINUTES = 15;

    /** فحص المعلّقة مرّة في الدقيقة لا مع كل دورة: العتبة 15 دقيقة فلا يفوت شيء. */
    private const STUCK_CHECK_SECONDS = 60;

    public const STUCK_CHECK_KEY = 'campaign_logs:stuck_ongoing_check';

    /** حدّ السجلّات العالقة التي تُعالج في الدقيقة (إعادة المحاولة لكلٍّ منها). */
    private const STUCK_BATCH = 1000;

    /** الحملات «الجارية» التي يُنظر في إغلاقها كل دقيقة، ومؤشّر الدورة عليها. */
    private const COMPLETION_SWEEP_BATCH = 100;

    public const COMPLETION_CURSOR_KEY = 'campaigns:completion_sweep_after_id';

    public function handle(): void
    {
        try {
            // مرّة في الدقيقة لا مع كل دورة (كل 5 ثوانٍ).
            if (Cache::add(self::STUCK_CHECK_KEY, 1, self::STUCK_CHECK_SECONDS)) {
                $retryService = app(CampaignRetryService::class);
                $this->resetStuckOngoingLogs($retryService);
                $this->completeFinishedCampaigns($retryService);
            }

            $batchSize = max(1, (int) config('campaigns.send_batch_size', 10));
            $organizationChannels = $this->channelsWithPendingLogs();

            if ($organizationChannels->isEmpty()) {
                return;
            }

            $campaignsTouched = [];
            $pace = app(CampaignSendPace::class);
            $pauseMinutes = $this->pauseMinutesByOrganization($organizationChannels);

            // حدّ رسائل الشهر: يُسأل مرّة لكل منشأة في الدورة.
            $limitReached = [];
            $closedChannels = [];

            foreach ($organizationChannels as $organizationChannel) {
                $organizationId = (int) $organizationChannel->organization_id;
                $channel = (string) $organizationChannel->channel;
                $organizationPause = $pauseMinutes[$organizationId] ?? CampaignSendPace::DEFAULT_PAUSE_MINUTES;

                // أقفلت الباقة القناة: ما بقي من حملاتها يفشل الآن بسببه وتكتمل.
                // قبل حد الرسائل وقبل استثناء البريد منه.
                $closedChannels[$organizationId] ??= \App\Services\Subscription\PlanChannels::closedFor($organizationId);
                if (in_array($channel, $closedChannels[$organizationId], true)) {
                    foreach (\App\Services\Subscription\CampaignPlanChannel::closePending($organizationId, $channel) as $campaignId) {
                        $campaignsTouched[$campaignId] = true;
                    }

                    continue;
                }

                // نفد حدّ رسائل الشهر: ما بقي من حملات القناة يفشل الآن بسببه
                // (message_limit_reached) وتكتمل، ويُعاد يدوياً حين يتّسع الحدّ.
                if ($channel !== \App\Services\Messaging\Channel::EMAIL
                    && ($limitReached[$organizationId] ??= \App\Services\SubscriptionService::hasReachedMonthlyMessageLimit($organizationId))) {
                    foreach (\App\Services\Subscription\CampaignMessageLimit::closePending($organizationId, $channel) as $campaignId) {
                        $campaignsTouched[$campaignId] = true;
                    }

                    continue;
                }

                // «المدة بين كل 10 جهات اتصال»: القناة تنتظر فلا يخرج منها شيء.
                $limit = $pace->allowance(
                    $organizationId,
                    $channel,
                    max(1, (int) config("campaigns.channel_batch_sizes.{$channel}", $batchSize)),
                    $organizationPause
                );

                if ($limit <= 0) {
                    continue;
                }

                $logs = $this->pendingLogsForChannel($organizationId, $channel, $limit);

                foreach ($logs as $log) {
                    ProcessSingleCampaignLogJob::dispatch($log)
                        ->onQueue(CampaignRetryService::queueFor($channel));

                    $campaignsTouched[$log->campaign_id] = true;
                }

                $pace->record($organizationId, $channel, $logs->count(), $organizationPause);
            }

            foreach (array_keys($campaignsTouched) as $campaignId) {
                $this->markCampaignAsCompleted($campaignId);
            }
        } catch (\Exception $e) {
            Log::error('Error in ProcessCampaignMessagesJob: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * لا فهرس على status ولا updated_at، فالشرط يمسح الجدول كلّه (945 ألف
     * صفّ، ~0.4s على الإنتاج). وكان UPDATE مباشراً كل 5 ثوانٍ: في REPEATABLE
     * READ يقفل كل صفّ يمرّ عليه حتى ينتهي، فكل إرسال حملة وكل تحديث حالة
     * على campaign_logs ينتظره — ظهر جارياً في خُمس عيّنات الإنتاج.
     *
     * الآن: مرّة في الدقيقة، والبحث قراءة بلا أقفال، والتحديث بالمعرّفات
     * فيقفل الصفوف العالقة وحدها. ويعيد التحقّق من الشرطين فلا يمسّ سجلاً
     * تقدّم بين القراءة والتحديث.
     *
     * ثم ما وعد به التعليق أعلاه ولم يكن يحدث: إعادة المحاولة (إن فعّلها
     * التاجر)، وإغلاق الحملة إن لم يبقَ فيها شيء. كانت السجلّات تُعلَّم فاشلة
     * وتبقى الحملة «جارية» إلى الأبد.
     */
    private function resetStuckOngoingLogs(CampaignRetryService $retryService): void
    {
        $cutoff = now()->subMinutes(self::STUCK_ONGOING_MINUTES);
        $stuckIds = CampaignLog::where('status', 'ongoing')
            ->where('updated_at', '<', $cutoff)
            ->orderBy('id')
            ->limit(self::STUCK_BATCH)
            ->pluck('id');

        if ($stuckIds->isEmpty()) {
            return;
        }

        $resetAt = now();
        $stuckCount = 0;
        foreach ($stuckIds->chunk(1000) as $ids) {
            $stuckCount += CampaignLog::whereIn('id', $ids->all())
                ->where('status', 'ongoing')
                ->where('updated_at', '<', $cutoff)
                ->update([
                    'status' => 'failed',
                    'updated_at' => $resetAt,
                ]);
        }

        if ($stuckCount > 0) {
            Log::warning('ProcessCampaignMessagesJob: reset stuck ongoing logs', [
                'count' => $stuckCount,
            ]);
        }

        $campaignIds = [];
        $reset = CampaignLog::with('campaign:id,channel')
            ->whereIn('id', $stuckIds->all())
            ->where('status', 'failed')
            ->where('updated_at', $resetAt)
            ->get();

        foreach ($reset as $log) {
            $campaignIds[$log->campaign_id] = true;

            // بريدٌ علق: ربما قبله الخادم قبل أن يسقط العامل، ولا رسالة محادثة
            // تشهد بذلك. فشلٌ نهائيّ بلا إعادة — أهون من رسالة تصل مرّتين.
            if (($log->campaign?->channel) === \App\Services\Messaging\Channel::EMAIL) {
                CampaignLog::where('id', $log->id)->where('status', 'failed')->update([
                    'metadata' => json_encode(\App\Services\Messaging\ChannelOutboundSender::failure(
                        __('The send was interrupted and its result is unknown, so it was not repeated.'),
                        \App\Services\Email\EmailCampaignSender::UNKNOWN
                    )),
                ]);
                continue;
            }

            // عاملٌ سقط بعد أن قبل Meta الرسالة وقبل أن يحفظ النتيجة: إعادتها
            // تصل العميلَ مرّتين. sendTemplateMessage ينشئ رسالة المحادثة فور
            // قبول Meta، فرسالةٌ صادرة إليه خلال نافذة المحاولة هي هي: يُربط
            // السجلّ بها ناجحاً — كما كانت المرحلة الثالثة ستفعل — بلا إعادة.
            $sentChatId = $this->chatSentDuringAttempt($log);
            if ($sentChatId !== null) {
                CampaignLog::where('id', $log->id)->where('status', 'failed')
                    ->update(['status' => 'success', 'chat_id' => $sentChatId, 'updated_at' => now()]);
                continue;
            }

            try {
                $retryService->scheduleNextRetry($log);
            } catch (\Throwable $e) {
                Log::error('ProcessCampaignMessagesJob: retry for a stuck log failed', ['log_id' => $log->id, 'error' => $e->getMessage()]);
            }
        }

        foreach (array_keys($campaignIds) as $campaignId) {
            $retryService->completeIfDone((int) $campaignId);
        }
    }

    /**
     * الرسالة الصادرة إلى جهة الاتصال خلال آخر محاولة لهذا السجلّ، إن وُجدت.
     * النافذة عشر دقائق: أطول من مهلة المهمّة (300s)، وأقصر من العتبة (15).
     */
    private function chatSentDuringAttempt(CampaignLog $log): ?int
    {
        $startedAt = CampaignMessageAttempt::where('campaign_log_id', $log->id)
            ->orderByDesc('attempt_number')
            ->value('executed_at');

        if ($startedAt === null) {
            return null;
        }

        $startedAt = \Illuminate\Support\Carbon::parse($startedAt);
        $id = Chat::where('contact_id', $log->contact_id)
            ->where('type', 'outbound')
            ->whereBetween('created_at', [$startedAt, $startedAt->copy()->addMinutes(10)])
            ->orderBy('id')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * الحملات «الجارية» بلا شيء يُرسل ولا إعادة تنتظر تُغلق. هذا ما يُصلح
     * الحملات التي علقت قبل إصلاح المسارات أعلاه (456 في الإنتاج يوم
     * 11/11/2026)، ويلتقط أي مسارٍ لم نعرفه بعد. على دفعات بمؤشّر يدور.
     */
    private function completeFinishedCampaigns(CampaignRetryService $retryService): void
    {
        $after = (int) Cache::get(self::COMPLETION_CURSOR_KEY, 0);

        $ids = Campaign::where('status', 'ongoing')
            ->whereNull('deleted_at')
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit(self::COMPLETION_SWEEP_BATCH)
            ->pluck('id');

        Cache::forever(
            self::COMPLETION_CURSOR_KEY,
            $ids->count() < self::COMPLETION_SWEEP_BATCH ? 0 : (int) $ids->last()
        );

        foreach ($ids as $id) {
            try {
                $retryService->completeIfDone((int) $id);
            } catch (\Throwable $e) {
                Log::error('ProcessCampaignMessagesJob: completion sweep failed', ['campaign_id' => $id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * كل (منشأة، قناة) فيها ما ينتظر الإرسال، ولكلٍّ دفعتها في الدورة.
     *
     * حدود الإرسال عند المنصّة على الحساب المُرسِل (رقم واتساب، بوت تيليجرام،
     * صفحة)، والمنشأة تُرسل حملات كل قناة من حساب واحد
     * (ChannelManager::activeAccount). كانت الدفعة للمنشأة كلّها بالأقدم
     * أولاً، فحملة واتساب كبيرة توقف حملة تيليجرام بعدها حتى تنتهي.
     *
     * @return \Illuminate\Support\Collection<int, object{organization_id: int, channel: string}>
     */
    private function channelsWithPendingLogs()
    {
        return CampaignLog::query()
            ->select('campaigns.organization_id', 'campaigns.channel')
            ->join('campaigns', 'campaign_logs.campaign_id', '=', 'campaigns.id')
            ->where('campaign_logs.status', 'pending')
            ->where('campaigns.status', 'ongoing')
            ->whereNull('campaigns.deleted_at')
            ->distinct()
            ->orderBy('campaigns.organization_id')
            ->orderBy('campaigns.channel')
            ->toBase()
            ->get();
    }

    /**
     * مدة الانتظار لكل منشأة في الدورة، باستعلام واحد لها كلّها.
     *
     * @param  \Illuminate\Support\Collection<int, object{organization_id: int, channel: string}>  $organizationChannels
     * @return array<int, int>
     */
    private function pauseMinutesByOrganization($organizationChannels): array
    {
        $organizationIds = $organizationChannels->pluck('organization_id')->map(fn ($id) => (int) $id)->unique()->values();

        return Organization::whereIn('id', $organizationIds)
            ->pluck('metadata', 'id')
            ->map(fn ($metadata) => CampaignSendPace::pauseMinutes(
                is_array($metadata) ? $metadata : (json_decode((string) $metadata, true) ?: [])
            ))
            ->all();
    }

    private function pendingLogsForChannel(int $organizationId, string $channel, int $batchSize)
    {
        return CampaignLog::with(['campaign.organization', 'contact'])
            ->where('status', 'pending')
            ->whereHas('campaign', function ($query) use ($organizationId, $channel) {
                $query->where('status', 'ongoing')
                    ->where('organization_id', $organizationId)
                    ->where('channel', $channel)
                    ->whereNull('deleted_at');
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($batchSize)
            ->get();
    }

    private function markCampaignAsCompleted(int $campaignId): void
    {
        $campaign = Campaign::with('organization')->find($campaignId);
        if (!$campaign || $campaign->status !== 'ongoing') {
            return;
        }

        $hasPendingOrOngoing = CampaignLog::where('campaign_id', $campaignId)
            ->whereIn('status', ['pending', 'ongoing'])
            ->exists();

        if ($hasPendingOrOngoing) {
            return;
        }

        $retryService = app(CampaignRetryService::class);
        if ($retryService->hasRetryableFailures($campaign)) {
            return;
        }

        $campaign->status = 'completed';
        $campaign->save();
    }
}

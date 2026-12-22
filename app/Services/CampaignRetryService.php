<?php

namespace App\Services;

use App\Jobs\RetryCampaignLogJob;
use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\CampaignMessageAttempt;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CampaignRetryService
{
    /**
     * أكواد فشل واتساب النهائية على مستوى المستلم: إعادة إرسال نفس القالب لنفس
     * الرقم لن تنجح أبداً، فإعادة المحاولة تهدر رصيد الإرسال وتضرّ تقييم الجودة.
     * أكواد الحساب المؤقتة (131042 مشكلة الدفع، 131048، 131049، 131053) تبقى
     * قابلة لإعادة المحاولة لأنها تُحل مع الوقت — وهي سبب وجود الميزة أصلاً.
     */
    private const NON_RETRYABLE_ERROR_CODES = [
        131026, // Message undeliverable — الرقم ليس على واتساب
        131050, // المستلم اختار عدم استقبال الرسائل من هذا الحساب
        131047, // Re-engagement message — خارج نافذة الـ24 ساعة
        130472, // User's number is part of an experiment
    ];

    /** نافذة نشر إعادة المحاولات (ثوانٍ) لتفادي انطلاقها كلها في نفس اللحظة. */
    private const RETRY_SPREAD_SECONDS = 900;

    public function getCampaignRetrySettings(Campaign $campaign): array
    {
        $campaign = Campaign::with('organization')->find($campaign->id);
        $metadata = json_decode($campaign?->organization?->metadata ?? '{}', true);
        $campaignSettings = $metadata['campaigns'] ?? [];

        $intervals = collect($campaignSettings['resend_intervals'] ?? [])
            ->map(fn ($value) => (int) $value)
            ->filter(fn ($value) => $value > 0)
            ->values()
            ->all();

        return [
            'enabled' => (bool) ($campaignSettings['enable_resend'] ?? false),
            'intervals' => $intervals,
            'max_retries' => count($intervals),
            'move_failed_contacts_to_group' => (bool) ($campaignSettings['move_failed_contacts_to_group'] ?? false),
            'failed_campaign_group' => $campaignSettings['failed_campaign_group'] ?? null,
        ];
    }

    /**
     * A campaign is "live" only when it exists, is not soft-deleted, and is ongoing.
     * Used as a guard before sending any message (initial or retry).
     */
    public function isCampaignLive(?Campaign $campaign): bool
    {
        if (!$campaign) {
            return false;
        }

        if ($campaign->getRawOriginal('deleted_at') !== null) {
            return false;
        }

        return $campaign->status === 'ongoing';
    }

    /**
     * طابور إرسال القناة: البريد على طابور يأتي بعد الجميع في ترتيب العامل
     * (خادم SMTP بطيء لا يؤخّر واتساب ولا الوارد)، والباقي كما كان.
     */
    public static function queueFor(?string $channel): string
    {
        return $channel === \App\Services\Messaging\Channel::EMAIL
            ? (string) config('messaging.email.queue', 'low')
            : 'campaign-messages';
    }

    public function hasRetryableFailures(Campaign $campaign): bool
    {
        $settings = $this->getCampaignRetrySettings($campaign);
        if (!$settings['enabled'] || $settings['max_retries'] <= 0) {
            return false;
        }

        $failed = CampaignLog::where('campaign_id', $campaign->id)
            ->where('status', 'failed')
            ->whereRaw(
                '(SELECT COUNT(*) FROM campaign_log_retries WHERE campaign_log_retries.campaign_log_id = campaign_logs.id) < ?',
                [$settings['max_retries']]
            );

        // فشلٌ حسمه الانسحاب من التسويق أو نفاد حدّ رسائل الشهر لا يُعاد
        // تلقائياً: لو عُدّ «ينتظر إعادة» بقيت الحملة جارية إلى الأبد.
        $failed = \App\Services\Subscription\CampaignMessageLimit::whereNotClosedByLimit($failed);
        // وكذلك قناة أقفلتها الباقة.
        $failed = \App\Services\Subscription\CampaignPlanChannel::whereNotClosedByPlan($failed);

        return MarketingOptOut::whereNotClosedByOptOut($failed)
            // فشل البريد النهائي (عنوان مرفوض، ملغى الاشتراك…) لا يُعاد، فلا
            // يُبقي الحملة «جارية» إلى الأبد. الرمز يكتبه json_encode عندنا.
            ->when($campaign->channel === \App\Services\Messaging\Channel::EMAIL, function ($query) {
                foreach (\App\Services\Email\EmailCampaignSender::PERMANENT_FAILURES as $code) {
                    $query->where(fn ($q) => $q->whereNull('metadata')
                        ->orWhere('metadata', 'not like', '%"code":"' . $code . '"%'));
                }
            })
            ->exists();
    }

    /**
     * تُغلق الحملة الجارية حين لا يبقى فيها ما يُرسل: لا سجلّ pending/ongoing،
     * ولا فشلٌ ينتظر إعادة محاولة. الشرط نفسه في نهاية كل إرسال
     * (ProcessSingleCampaignLogJob::checkAndUpdateCampaignStatus)، لكن مسارات
     * تخرج قبل بلوغه — إرسالٌ رمى استثناءً، جهة اتصال محذوفة، سجلٌّ عالق صُفِّر —
     * وكانت تُبقي الحملة «جارية» إلى الأبد.
     */
    public function completeIfDone(int $campaignId): bool
    {
        $campaign = Campaign::find($campaignId);
        if (!$campaign || $campaign->status !== 'ongoing' || $campaign->getRawOriginal('deleted_at') !== null) {
            return false;
        }

        $sending = CampaignLog::where('campaign_id', $campaignId)
            ->whereIn('status', ['pending', 'ongoing'])
            ->exists();

        if ($sending || $this->hasRetryableFailures($campaign)) {
            return false;
        }

        $campaign->status = 'completed';
        $campaign->save();

        return true;
    }

    /**
     * هل هذا الفشل مؤقت ويستحق إعادة المحاولة؟
     *
     * @param  array<int, array<string, mixed>>  $errors  مصفوفة errors كما تصل من webhook واتساب
     */
    public function isRetryableFailure(array $errors): bool
    {
        foreach ($errors as $error) {
            $code = (int) ($error['code'] ?? 0);
            if (in_array($code, self::NON_RETRYABLE_ERROR_CODES, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * يعالج بلاغ الفشل الذي يصل من webhook واتساب بعد قبول الطلب بنجاح.
     *
     * هذا هو المسار الذي يمثّل ٩٩٪ من فشل الحملات فعلياً: الطلب يُقبل فيُسجَّل
     * campaign_logs.status = success، ثم يصل بلاغ الفشل لاحقاً فيُحدَّث chats.status
     * وحده. بدون هذه الدالة يبقى السجل "success" فلا يراه زر إعادة الإرسال ولا
     * تُجدوَل له إعادة محاولة تلقائية.
     *
     * الفشل النهائي (رقم غير مسجّل، مستلم رافض) لا يُعلَّم كـ failed: يبقى ظاهراً
     * للعميل ضمن عدّاد الفاشل عبر chats.status، لكنه لا يدخل دورة إعادة الإرسال.
     *
     * @param  array<int, array<string, mixed>>  $errors
     */
    public function handleWebhookFailure(int $chatId, array $errors = []): void
    {
        if (!$this->isRetryableFailure($errors)) {
            return;
        }

        $log = CampaignLog::with('campaign.organization')
            ->where('chat_id', $chatId)
            ->first();

        // ليست رسالة حملة، أو عولجت بالفعل، أو الحملة محذوفة.
        // Campaign لا يستخدم SoftDeletes فلا يوجد scope يحجب المحذوفة تلقائياً.
        if (!$log || !$log->campaign || $log->status === 'failed') {
            return;
        }

        if ($log->campaign->getRawOriginal('deleted_at') !== null) {
            return;
        }

        // انسحب بعد أن وصلته: لا إعادة، فلا تُفتح الحملة المكتملة لأجلها. يبقى
        // السجلّ كما هو، كالفشل النهائي أعلاه، والفشل ظاهرٌ في chats.status.
        if (app(MarketingOptOut::class)->blocksCampaignSend($log->contact, $log->campaign)) {
            return;
        }

        $log->status = 'failed';
        $log->save();

        $settings = $this->getCampaignRetrySettings($log->campaign);
        if (!$settings['enabled'] || $settings['max_retries'] <= 0) {
            return;
        }

        // بلاغ الفشل يصل غالباً بعد أن تُغلق الحملة، و scheduleNextRetry يشترط
        // أن تكون الحملة ongoing — فنعيد فتحها كما يفعل زر إعادة الإرسال اليدوي.
        if ($log->campaign->status === 'completed') {
            $log->campaign->status = 'ongoing';
            $log->campaign->save();
            $log->setRelation('campaign', $log->campaign->fresh());
        }

        if (!$this->scheduleNextRetry($log)) {
            $this->moveContactToFailedGroup($log);
            // فُتحت الحملة أعلاه لإعادةٍ لن تُجدول: تُغلق ثانيةً بدل أن تبقى «جارية».
            $this->completeIfDone((int) $log->campaign_id);
        }
    }

    /**
     * Schedule the next retry attempt for a failed campaign log.
     *
     * Uses ->afterCommit() because the queue connection is non-transactional
     * (e.g. redis/sqs); without this guard the job could execute before the
     * caller's DB transaction commits and read stale state.
     */
    public function scheduleNextRetry(CampaignLog $log): bool
    {
        $log = CampaignLog::with('campaign.organization', 'retries', 'contact')->find($log->id);
        if (!$log || !$log->campaign || $log->status !== 'failed') {
            return false;
        }

        if (!$this->isCampaignLive($log->campaign)) {
            return false;
        }

        // انسحب صاحبه من التسويق: لا تُرسل إليه إعادةٌ بعد ساعات. يغطّي كل من
        // يجدول من هنا — مهمّة الإرسال، وبلاغ الـ webhook، والسجلّات العالقة.
        if (MarketingOptOut::closedByOptOut($log)) {
            return false;
        }

        // أغلقه نفاد حدّ رسائل الشهر: إعادته بعد ساعات تصطدم بالحدّ نفسه. يُعاد
        // يدوياً («إعادة إرسال الفاشل») حين يتّسع الحدّ.
        if (\App\Services\Subscription\CampaignMessageLimit::isLimitFailure($log->getRawOriginal('metadata'))) {
            return false;
        }

        // قناة أقفلتها الباقة: إعادته بعد ساعات تجدها مقفولة. يُعاد يدوياً حين تُفتح.
        if (\App\Services\Subscription\CampaignPlanChannel::isPlanFailure($log->getRawOriginal('metadata'))) {
            return false;
        }

        $settings = $this->getCampaignRetrySettings($log->campaign);
        if (!$settings['enabled'] || $settings['max_retries'] <= 0) {
            return false;
        }

        // فشل بريد نهائي: إعادته لن تنجح.
        if ($log->campaign->channel === \App\Services\Messaging\Channel::EMAIL
            && \App\Services\Email\EmailCampaignSender::isPermanentFailure($log->getRawOriginal('metadata'))) {
            return false;
        }

        $retryCount = $log->retries->count();
        if ($retryCount >= $settings['max_retries']) {
            return false;
        }

        $delayHours = $settings['intervals'][$retryCount] ?? null;
        if (!$delayHours) {
            return false;
        }

        // حملة فيها آلاف الرسائل الفاشلة تُجدول آلاف الإعادات على نفس اللحظة،
        // فتنطلق دفعة واحدة وتضرّ تقييم جودة الرقم. ننشرها على نافذة قصيرة
        // بمعرّف السجل (موزّع بالتساوي وثابت، فلا يتغيّر عند إعادة الجدولة).
        $spreadSeconds = $log->id % self::RETRY_SPREAD_SECONDS;

        RetryCampaignLogJob::dispatch($log->campaign->organization_id, $log->id, $retryCount)
            ->onQueue(self::queueFor($log->campaign->channel))
            ->delay(now()->addHours($delayHours)->addSeconds($spreadSeconds))
            ->afterCommit();

        return true;
    }

    /**
     * Determine the next attempt slot for a campaign log send.
     * First send uses attempt #1; manual resends and re-queued failures use #2+.
     *
     * @return array{number: int, is_retry: bool}
     */
    public function resolveAttemptNumber(CampaignLog $log, string $channel = 'whatsapp'): array
    {
        $max = CampaignMessageAttempt::where('campaign_log_id', $log->id)
            ->where('channel', $channel)
            ->max('attempt_number');

        $number = ((int) $max) + 1;

        return [
            'number' => $number,
            'is_retry' => $number > 1,
        ];
    }

    /**
     * Atomically reserve an attempt slot before performing the external send.
     *
     * Relies on the unique index on (campaign_log_id, channel, attempt_number)
     * in the campaign_message_attempts table. Returns the freshly created row,
     * or null when another worker already claimed this attempt (i.e. a Laravel
     * job retry of an already-sent message). Callers MUST treat null as
     * "do NOT send again".
     */
    public function claimAttempt(
        CampaignLog $log,
        int $attemptNumber,
        bool $isRetry,
        string $channel = 'whatsapp'
    ): ?CampaignMessageAttempt {
        try {
            return CampaignMessageAttempt::create([
                'campaign_id' => $log->campaign_id,
                'campaign_log_id' => $log->id,
                'contact_id' => $log->contact_id,
                'channel' => $channel,
                'attempt_number' => $attemptNumber,
                'is_retry' => $isRetry,
                'status' => 'ongoing',
                'executed_at' => now(),
            ]);
        } catch (QueryException $e) {
            // 23000 / 1062 == unique constraint violation -> already claimed
            if ($this->isUniqueViolation($e)) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Persist the final outcome of a previously claimed attempt row.
     */
    public function finalizeAttempt(
        CampaignMessageAttempt $attempt,
        string $status,
        ?string $failureReason,
        $responseObject
    ): void {
        $attempt->status = $status;
        $attempt->failure_reason = $failureReason;
        $attempt->response_metadata = $responseObject ? json_encode($responseObject) : null;
        $attempt->executed_at = now();
        $attempt->save();
    }

    /**
     * Backwards-compatible upsert. Used as a fallback when no claim row exists
     * (e.g. inside the failed() handler after the queue has exhausted retries).
     */
    public function recordAttempt(
        CampaignLog $log,
        int $attemptNumber,
        string $status,
        ?string $failureReason,
        $responseObject,
        bool $isRetry,
        string $channel = 'whatsapp'
    ): void {
        CampaignMessageAttempt::updateOrCreate(
            [
                'campaign_log_id' => $log->id,
                'channel' => $channel,
                'attempt_number' => $attemptNumber,
            ],
            [
                'campaign_id' => $log->campaign_id,
                'contact_id' => $log->contact_id,
                'is_retry' => $isRetry,
                'status' => $status,
                'failure_reason' => $failureReason,
                'response_metadata' => $responseObject ? json_encode($responseObject) : null,
                'executed_at' => now(),
            ]
        );
    }

    /**
     * يُغلق سجلّاً بلا إرسال لأن جهة اتصاله انسحبت من التسويق بعد إنشائه.
     *
     * failed كسجلّ جهة الاتصال المحذوفة (لا حالة جديدة في المخطّط)، ومعه رمزٌ
     * يجعله نهائياً: لا إعادة محاولة ولا «إعادة إرسال الفاشل»، ويقرأ التاجر
     * سببه في سجلّ الحملة.
     *
     * @param  array{number: int, is_retry: bool}  $attemptInfo
     */
    public function closeOptedOutLog(CampaignLog $log, array $attemptInfo): void
    {
        $log->status = 'failed';
        $log->metadata = MarketingOptOut::failureMetadata();
        $log->save();

        $this->recordAttempt(
            $log,
            $attemptInfo['number'],
            'failed',
            MarketingOptOut::ATTEMPT_REASON,
            null,
            $attemptInfo['is_retry']
        );
    }

    /**
     * يُغلق سجلّاً بلا إرسال لأن حدّ رسائل الشهر نفد أثناء الحملة.
     *
     * failed كالمنسحب، ورمزه message_limit_reached: لا إعادة تلقائية ولا
     * نقل لمجموعة الفاشلين، ويدخل «إعادة إرسال الفاشل» حين يتّسع الحدّ.
     *
     * @param  array{number: int, is_retry: bool}  $attemptInfo
     */
    public function closeLimitReachedLog(CampaignLog $log, array $attemptInfo): void
    {
        $this->closeUnsentLog(
            $log,
            $attemptInfo,
            \App\Services\Subscription\CampaignMessageLimit::failureMetadata(),
            \App\Services\Subscription\CampaignMessageLimit::ATTEMPT_REASON
        );
    }

    /**
     * يُغلق سجلاً بلا إرسال لأن باقة المنشأة أقفلت قناة الحملة.
     *
     * @param  array{number: int, is_retry: bool}  $attemptInfo
     */
    public function closeChannelNotInPlanLog(CampaignLog $log, array $attemptInfo): void
    {
        $this->closeUnsentLog(
            $log,
            $attemptInfo,
            \App\Services\Subscription\CampaignPlanChannel::failureMetadata(),
            \App\Services\Subscription\CampaignPlanChannel::ATTEMPT_REASON
        );
    }

    /** @param  array{number: int, is_retry: bool}  $attemptInfo */
    private function closeUnsentLog(CampaignLog $log, array $attemptInfo, string $metadata, string $reason): void
    {
        $log->status = 'failed';
        $log->metadata = $metadata;
        $log->save();

        $this->recordAttempt($log, $attemptInfo['number'], 'failed', $reason, null, $attemptInfo['is_retry']);
    }

    public function extractFailureReason($responseObject): string
    {
        if (!$responseObject) {
            return 'Unknown API error';
        }

        $error = $responseObject->data->error ?? $responseObject->error ?? null;
        if (!$error) {
            return 'Unknown API error';
        }

        return $error->error_user_msg
            ?? $error->message
            ?? $error->error_user_title
            ?? 'Unknown API error';
    }

    public function moveContactToFailedGroup(CampaignLog $log): void
    {
        $log = CampaignLog::with('campaign.organization')->find($log->id);
        if (!$log || !$log->campaign) {
            return;
        }

        // صفّ البريد قد يكون جهة واتساب أو تيليجرام: فشل SMTP لا يقول شيئاً
        // عن قنواته، ونقله يُخرجه من مجموعاته الأخرى.
        if ($log->campaign->channel === \App\Services\Messaging\Channel::EMAIL) {
            return;
        }

        // الباقة أقفلت القناة: لا عيب في رقم العميل، ونقله يُخرجه من مجموعاته.
        if (\App\Services\Subscription\CampaignPlanChannel::isPlanFailure($log->getRawOriginal('metadata'))) {
            return;
        }

        // المنسحب خرج من كل مجموعاته بطلبه: نقله إلى مجموعة الفاشلين يبدو
        // للتاجر تراجعاً عن الإزالة.
        if ($log->contact?->marketing_opted_out_at !== null) {
            return;
        }

        $settings = $this->getCampaignRetrySettings($log->campaign);
        if (!$settings['move_failed_contacts_to_group'] || empty($settings['failed_campaign_group'])) {
            return;
        }

        $failedGroupId = DB::table('contact_groups')
            ->where('uuid', $settings['failed_campaign_group'])
            ->value('id');

        if (!$failedGroupId) {
            Log::warning('Failed to move contact after campaign retries: group not found.', [
                'campaign_log_id' => $log->id,
                'group_uuid' => $settings['failed_campaign_group'],
            ]);
            return;
        }

        // حذفٌ للمجموعات الأخرى فقط، وإدراجٌ إن لم يكن عضواً بعد.
        //
        // كانت المعاملة تحذف عضويات العميل كلّها ثم تُدرج صفّ مجموعة
        // الفاشلين — ولو كان فيها أصلاً. وحملةٌ تفشل لألف رقم تُشغّل ألف
        // معاملة متوازية، كلّها تحذف وتُدرج في نطاق المفتاح نفسه من فهرس
        // contact_group_id (مجموعة الفاشلين واحدة للحملة). فتتقاطع أقفالها
        // ويقع Deadlock 1213 — رُصد في الإنتاج على المجموعة 10049.
        //
        // بهذا الشكل: العضوية القائمة لا تُمسّ، فيصير التكرار بلا كتابة
        // أصلاً، ويضيق نطاق القفل إلى صفوف العميل وحده.
        DB::transaction(function () use ($log, $failedGroupId) {
            DB::table('contact_contact_group')
                ->where('contact_id', $log->contact_id)
                ->where('contact_group_id', '!=', $failedGroupId)
                ->delete();

            $alreadyMember = DB::table('contact_contact_group')
                ->where('contact_id', $log->contact_id)
                ->where('contact_group_id', $failedGroupId)
                ->exists();

            if ($alreadyMember) {
                return;
            }

            DB::table('contact_contact_group')->insert([
                'contact_id' => $log->contact_id,
                'contact_group_id' => $failedGroupId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        // والتضييق يُقلّل التقاطع ولا يُلغيه: جدول الوصل تحته مفاتيح أجنبية
        // تأخذ أقفالاً على صفوف contacts، وهي صفوف يُحدّثها كل رسالة واردة.
        // فالإعادة عند التقاطع هي ما توصي به MySQL نفسها في نصّ الخطأ.
        }, 5);
    }

    private function isUniqueViolation(Throwable $e): bool
    {
        $sqlState = $e->getCode();
        if ($sqlState === '23000' || $sqlState === 23000) {
            return true;
        }

        $driverCode = $e instanceof QueryException
            ? ($e->errorInfo[1] ?? null)
            : null;

        return in_array($driverCode, [1062, 19], true);
    }
}

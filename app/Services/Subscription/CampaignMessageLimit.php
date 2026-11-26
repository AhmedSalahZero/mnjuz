<?php

namespace App\Services\Subscription;

use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\Subscription;
use App\Services\CampaignAudienceService;
use App\Services\Email\EmailCampaignSender;
use App\Services\Messaging\Channel;
use App\Services\Messaging\ChannelOutboundSender;
use App\Services\SubscriptionService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * الحملة وحدّ رسائل الشهر (message_limit).
 *
 * - عند الإنشاء وعند «إعادة إرسال الفاشل»: حملةٌ أكبر من المتبقّي تُرفض
 *   برسالة تقول العدد. وموعدٌ في شهر قادم يُقاس بحدّ الشهر كاملاً.
 * - أثناء الإرسال: إن نفد الحدّ (رسائل أخرى استهلكته) يُغلق السجلّ بلا إرسال
 *   برمز message_limit_reached — نمط MarketingOptOut نفسه — فلا يُعاد
 *   تلقائياً ولا يُبقي الحملة جارية ولا يُنقل صاحبه لمجموعة الفاشلين، لكنه
 *   يدخل «إعادة إرسال الفاشل» يدوياً حين يتّسع الحدّ.
 *
 * البريد خارج هذا كلّه: يُرسل من SMTP التاجر ولا يُكتب في المحادثات.
 * والمنشأة بلا اشتراك فعّال لا تُمسّ هنا: لفحوص الاشتراك رسائلها.
 */
final class CampaignMessageLimit
{
    /** نصّ لا رقم: لا يُخلط بأكواد Meta. */
    public const FAILURE_CODE = 'message_limit_reached';

    public const FAILURE_MESSAGE = "This month's message limit was reached, so this message was not sent.";

    /** سبب المحاولة في campaign_message_attempts. */
    public const ATTEMPT_REASON = 'Monthly message limit reached';

    /** ما يقرؤه التاجر في سجلّ الحملة (WhatsappErrorExplainer / whatsappErrors.js). */
    public const EXPLANATION = "This month's message limit was reached before this message was sent. Resend the failed messages after the limit resets or after upgrading the plan.";

    /** هل يُغلق سجلّ هذه الحملة الآن بلا إرسال؟ */
    public static function blocks(?Campaign $campaign): bool
    {
        return $campaign !== null
            && $campaign->channel !== Channel::EMAIL
            && SubscriptionService::hasReachedMonthlyMessageLimit((int) $campaign->organization_id);
    }

    /**
     * يُغلق ما بقي معلّقاً من حملات القناة الجارية دفعةً واحدة حين ينفد الحدّ.
     *
     * يُسأل مرّة في دورة الموزِّع لكل منشأة وقناة (ProcessCampaignMessagesJob)
     * لا مع كل رسالة: لو أُغلقت رسالةً رسالة بإيقاع الدفعات (وانتظار «المدة
     * بين كل 10») لبقيت الحملة جارية ساعات، ولأُرسل باقيها في الشهر التالي إن
     * تصفّر الحدّ قبلها. البريد خارج هذا.
     *
     * @return list<int> الحملات التي مسّها الإغلاق (ليُكملها المتّصل)
     */
    public static function closePending(int $organizationId, string $channel): array
    {
        if ($channel === Channel::EMAIL) {
            return [];
        }

        $campaignIds = Campaign::where('organization_id', $organizationId)
            ->where('channel', $channel)
            ->where('status', 'ongoing')
            ->whereNull('deleted_at')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($campaignIds === []) {
            return [];
        }

        // بالمعرّفات دفعةً دفعة كـ resetStuckOngoingLogs: UPDATE واحد على حملة
        // بعشرات الآلاف يقفل كل صفّ يمرّ عليه حتى ينتهي، فينتظره كل بلاغ حالة
        // وكل إرسال على campaign_logs.
        $metadata = self::failureMetadata();

        \App\Models\CampaignLog::whereIn('campaign_id', $campaignIds)
            ->where('status', 'pending')
            ->select('id')
            ->chunkById(self::CLOSE_CHUNK, function ($logs) use ($metadata) {
                \App\Models\CampaignLog::whereIn('id', $logs->pluck('id'))
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'failed',
                        'metadata' => $metadata,
                        'updated_at' => now(),
                    ]);
            });

        return $campaignIds;
    }

    private const CLOSE_CHUNK = 500;

    /** metadata السجلّ المُغلق: شكل ردّ ChannelOutboundSender::failure بلا success. */
    public static function failureMetadata(): string
    {
        $response = ChannelOutboundSender::failure(self::FAILURE_MESSAGE, self::FAILURE_CODE);
        unset($response->success);

        return json_encode($response);
    }

    public static function isLimitFailure(?string $metadata): bool
    {
        return EmailCampaignSender::failureCode($metadata) === self::FAILURE_CODE;
    }

    /** الرمز يكتبه json_encode عندنا، فالبحث عنه بنصّه آمن. */
    public static function whereNotClosedByLimit(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('metadata')
            ->orWhere('metadata', 'not like', '%"code":"' . self::FAILURE_CODE . '"%'));
    }

    /**
     * سبب رفض حملة جديدة، أو null إن اتّسع الحدّ.
     *
     * @param  \Closure(): int  $recipients  عدد المستلمين — يُعدّ فقط حين يُحتاج
     *                                       (لا بريد، ولا باقة بلا حدّ)
     * @param  CarbonInterface|null  $scheduledAt  موعد الإرسال (null = الآن)
     */
    public static function creationRefusal(int $organizationId, string $channel, \Closure $recipients, ?CarbonInterface $scheduledAt = null): ?string
    {
        if ($channel === Channel::EMAIL) {
            return null;
        }

        $room = self::room($organizationId, $scheduledAt);

        if ($room === null) {
            return null;
        }

        $recipients = $recipients();

        if ($recipients <= $room['messages']) {
            return null;
        }

        $values = ['count' => number_format($recipients), 'remaining' => number_format($room['messages'])];

        if ($room['later']) {
            return $room['queued'] > 0
                ? __('This campaign goes to :count contacts, but only :remaining messages are left in the month it is scheduled for, after the campaigns already scheduled in it.', $values)
                : __('This campaign goes to :count contacts, but the plan allows :limit messages a month.', [
                    'count' => number_format($recipients),
                    'limit' => number_format($room['messages']),
                ]);
        }

        return $room['queued'] > 0
            ? __('This campaign goes to :count contacts, but only :remaining messages are left this month after the campaigns already waiting to be sent.', $values)
            : __('This campaign goes to :count contacts, but only :remaining messages are left this month.', $values);
    }

    /** سبب رفض «إعادة إرسال الفاشل» لـ $recipients مستلماً، أو null. */
    public static function resendRefusal(Campaign $campaign, int $recipients): ?string
    {
        if ($campaign->channel === Channel::EMAIL || $recipients <= 0) {
            return null;
        }

        $room = self::room((int) $campaign->organization_id, null);

        if ($room === null || $recipients <= $room['messages']) {
            return null;
        }

        $values = ['count' => number_format($recipients), 'remaining' => number_format($room['messages'])];

        return $room['queued'] > 0
            ? __('Resending goes to :count contacts, but only :remaining messages are left this month after the campaigns already waiting to be sent.', $values)
            : __('Resending goes to :count contacts, but only :remaining messages are left this month.', $values);
    }

    /**
     * ما يتّسع له الشهر بعد الحملات التي قُبلت ولم تُرسل بعد (queued): المتبقّي
     * منه الآن، أو حدّ الشهر القادم الذي يقع فيه الموعد.
     *
     * @return array{messages: int, later: bool, queued: int}|null null = بلا حدّ أو بلا اشتراك فعّال
     */
    private static function room(int $organizationId, ?CarbonInterface $scheduledAt): ?array
    {
        if (!SubscriptionService::isSubscriptionActive((string) $organizationId)) {
            return null;
        }

        $limit = SubscriptionService::featureLimit($organizationId, 'message_limit');

        if ($limit === null) {
            return null;
        }

        $subscription = Subscription::where('organization_id', $organizationId)->first();
        $cycle = PlanUsage::cycle($subscription);

        if ($scheduledAt !== null && $scheduledAt->greaterThanOrEqualTo($cycle['end'])) {
            $queued = self::queued($organizationId, PlanUsage::cycle($subscription, $scheduledAt), false);

            return ['messages' => max(0, $limit - $queued), 'later' => true, 'queued' => $queued];
        }

        $queued = self::queued($organizationId, $cycle, true);

        return [
            // من الجدول لا من العدّ المخزَّن: ما خرج في الدقيقة الأخيرة ترك
            // «الانتظار» ولم يبلغ العدّ المخزَّن بعد.
            'messages' => max(0, $limit - PlanUsage::used($organizationId, 'message_limit', $subscription, fresh: true) - $queued),
            'later' => false,
            'queued' => $queued,
        ];
    }

    /**
     * رسائل حملاتٍ قُبلت ولم تُرسل بعد في الدورة $cycle.
     *
     * الجارية: سجلّاتها المعلّقة (pending/ongoing)، وما أُرسل منها صار صفاً في
     * المحادثات فيعدّه used. والمجدولة: جمهورها، فلا سجلّات لها قبل موعدها
     * (CreateCampaignLogsJob)، ولا «أرسل الآن» قبل دقيقة المُجدول التالية.
     * البريد خارج الحدّ. والفشل الذي ينتظر إعادة تلقائية لا يُعدّ: قد لا يُعاد.
     *
     * @param  array{start: \Carbon\CarbonImmutable, end: \Carbon\CarbonImmutable}  $cycle
     * @param  bool  $current  الدورة الجارية: الجارية كلّها، والمجدولة قبل نهايتها
     *                         (ولو فات موعدها ولم يلتقطها المُجدول بعد). دورة قادمة:
     *                         المجدولة داخلها وحدها.
     */
    private static function queued(int $organizationId, array $cycle, bool $current): int
    {
        $campaigns = Campaign::where('organization_id', $organizationId)
            ->where('channel', '!=', Channel::EMAIL)
            ->whereNull('deleted_at')
            ->where(function (Builder $query) use ($cycle, $current) {
                $query->where(function (Builder $scheduled) use ($cycle, $current) {
                    $scheduled->where('status', 'scheduled')
                        ->where('scheduled_at', '<', $cycle['end']->format('Y-m-d H:i:s'));

                    // الجارية: ما فات موعده بأكثر من ساعة عالقٌ لا ينتظر (المُجدول
                    // يلتقط كل دقيقة ومهلة مهمّته ساعة)، فلا يأكل من كل شهر.
                    $scheduled->where('scheduled_at', '>=', $current
                        ? now()->subHour()->format('Y-m-d H:i:s')
                        : $cycle['start']->format('Y-m-d H:i:s'));
                });

                if ($current) {
                    $query->orWhere('status', 'ongoing');
                }
            })
            ->get(['id', 'organization_id', 'contact_group_id', 'channel', 'status', 'audience']);

        $ongoing = $campaigns->where('status', 'ongoing')->pluck('id');
        $pending = $ongoing->isEmpty() ? 0 : CampaignLog::whereIn('campaign_id', $ongoing)
            ->whereIn('status', ['pending', 'ongoing'])
            ->count();

        return $pending + (int) $campaigns->where('status', 'scheduled')->sum(
            fn (Campaign $campaign) => CampaignAudienceService::count(
                $organizationId,
                $campaign->contact_group_id,
                $campaign->channel,
                $campaign->recipientContactIds()
            )
        );
    }
}

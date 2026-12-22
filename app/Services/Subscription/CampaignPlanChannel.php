<?php

namespace App\Services\Subscription;

use App\Models\Campaign;
use App\Services\Email\EmailCampaignSender;
use App\Services\Messaging\ChannelOutboundSender;
use Illuminate\Database\Eloquent\Builder;

/**
 * الحملة وقناة أقفلتها الباقة (PlanChannels). البريد داخل هنا، بعكس حد الرسائل.
 *
 * - الإنشاء و«إعادة إرسال الفاشل» يُرفضان برسالة.
 * - حملة جارية: ما بقي منها يُغلق مرة واحدة برمز channel_not_in_plan وتكتمل.
 *   لا إعادة تلقائية، ولا نقل لمجموعة الفاشلين.
 * - حين تُفتح القناة تعمل «إعادة إرسال الفاشل».
 */
final class CampaignPlanChannel
{
    public const FAILURE_MESSAGE = 'The channel of this campaign is not available in your plan, so this message was not sent.';

    /** سبب المحاولة في campaign_message_attempts. */
    public const ATTEMPT_REASON = 'Channel not available in the plan';

    /** ما يقرؤه التاجر في سجل الحملة (WhatsappErrorExplainer / whatsappErrors.js). */
    public const EXPLANATION = 'The channel of this campaign is not available in your plan, so this message was not sent. Upgrade your plan, then resend the failed messages.';

    public static function blocks(?Campaign $campaign): bool
    {
        return $campaign !== null && !PlanChannels::allows((int) $campaign->organization_id, $campaign->channel);
    }

    /** سبب رفض حملة جديدة أو إعادة إرسال، أو null. */
    public static function refusal(int $organizationId, ?string $channel): ?string
    {
        return PlanChannels::allows($organizationId, $channel) ? null : PlanChannels::message($channel);
    }

    /** @return list<int> الحملات التي مسها الإغلاق */
    public static function closePending(int $organizationId, string $channel): array
    {
        return PendingCampaignLogs::close($organizationId, $channel, self::failureMetadata());
    }

    public static function failureMetadata(): string
    {
        $response = ChannelOutboundSender::failure(self::FAILURE_MESSAGE, PlanChannels::CODE);
        unset($response->success);

        return json_encode($response);
    }

    public static function isPlanFailure(?string $metadata): bool
    {
        return EmailCampaignSender::failureCode($metadata) === PlanChannels::CODE;
    }

    /** الرمز يكتبه json_encode عندنا، فالبحث عنه بنصه آمن. */
    public static function whereNotClosedByPlan(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('metadata')
            ->orWhere('metadata', 'not like', '%"code":"' . PlanChannels::CODE . '"%'));
    }
}

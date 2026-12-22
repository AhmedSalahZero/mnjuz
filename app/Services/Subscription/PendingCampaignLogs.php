<?php

namespace App\Services\Subscription;

use App\Models\Campaign;
use App\Models\CampaignLog;

/**
 * إغلاق ما بقي معلقاً من حملات قناة جارية دفعة واحدة بلا إرسال: نفد حد الشهر
 * (CampaignMessageLimit)، أو أقفلت الباقة القناة (CampaignPlanChannel).
 */
final class PendingCampaignLogs
{
    private const CHUNK = 500;

    /**
     * @param  string  $metadata  سبب الفشل كما يُحفظ في السجل
     * @return list<int> الحملات التي مسها الإغلاق (ليُكملها المتصل)
     */
    public static function close(int $organizationId, string $channel, string $metadata): array
    {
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
        CampaignLog::whereIn('campaign_id', $campaignIds)
            ->where('status', 'pending')
            ->select('id')
            ->chunkById(self::CHUNK, function ($logs) use ($metadata) {
                CampaignLog::whereIn('id', $logs->pluck('id'))
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'failed',
                        'metadata' => $metadata,
                        'updated_at' => now(),
                    ]);
            });

        return $campaignIds;
    }
}

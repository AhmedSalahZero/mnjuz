<?php

namespace App\Console\Commands;

use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\CampaignMessageAttempt;
use App\Services\CampaignRetryService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * يُكمل حملاتٍ «جارية» تنتظر إعادة تلقائية لن تأتي.
 *
 * علقت قبل إصلاح RetryCampaignLogJob: «إعادة إرسال الفاشل» اليدوية أخذت رقم
 * المحاولة الذي حجزته الإعادة التلقائية، فتوقّفت هذه بلا إرسال ولا جدولة.
 * فبقي السجلّ «فاشلاً ينتظر إعادة» (hasRetryableFailures)، فلا يُكملها مسح
 * الإكمال في ProcessCampaignMessagesJob أبداً.
 *
 * تُكمَل بلا إعادة: رسالة تسويق تصل بعد أسابيع أسوأ من غيابها. السجلّات
 * الفاشلة لا تُمسّ، فتبقى في «إعادة إرسال الفاشل» اليدوية.
 */
class CloseStrandedCampaignRetries extends Command
{
    protected $signature = 'campaigns:close-stranded-retries
        {--org= : منشأة واحدة بمعرّفها}
        {--dry-run : عرض ما سيُكمَل دون تنفيذ}';

    protected $description = 'Complete ongoing campaigns whose automatic retries can no longer arrive';

    /**
     * أطول فترة إعادة يسمح بها إعداد الويب (StoreProfileAddress: max:168).
     * الفترات الحالية وحدها لا تكفي: تاجرٌ قصّر فتراته (72 ← 2) بعد أن جُدولت
     * إعادةٌ بالقديمة، فتبقى في الطابور أطول مما تقوله فتراته الآن.
     */
    private const LONGEST_ALLOWED_INTERVAL_HOURS = 168;

    /** هامش بعد الفترة: نشر الإعادات (حتى 15 دقيقة) وتأخّر الطابور. */
    private const GRACE_HOURS = 24;

    public function handle(CampaignRetryService $retryService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $rows = [];

        Campaign::query()
            ->where('status', 'ongoing')
            ->whereNull('deleted_at')
            ->when($this->option('org'), fn ($query, $org) => $query->where('organization_id', (int) $org))
            ->chunkById(200, function ($campaigns) use ($retryService, $dryRun, &$rows) {
                foreach ($campaigns as $campaign) {
                    $lastActivity = $this->strandedSince($campaign, $retryService);

                    if ($lastActivity === false) {
                        continue;
                    }

                    $rows[] = [$campaign->id, $campaign->organization_id, $lastActivity ?? '-'];

                    if (!$dryRun) {
                        $campaign->status = 'completed';
                        $campaign->save();
                    }
                }
            });

        if ($rows === []) {
            $this->info('لا حملات عالقة.');

            return self::SUCCESS;
        }

        $this->table(['campaign', 'organization', 'last activity (UTC)'], $rows);

        if ($dryRun) {
            $this->warn(sprintf('تشغيل تجريبي: %d حملة ستُكمَل، ولم يتغيّر شيء.', count($rows)));

            return self::SUCCESS;
        }

        Log::info('Stranded campaign retries closed', ['campaign_ids' => array_column($rows, 0)]);
        $this->info(sprintf('✓ أُكملت %d حملة.', count($rows)));

        return self::SUCCESS;
    }

    /**
     * آخر نشاطٍ في حملةٍ عالقة (null إن لم يُسجَّل نشاط)، أو false إن لم تكن عالقة:
     * فيها ما يُرسل، أو لا فشل ينتظر إعادة (فيُكملها المسح وحده)، أو نشاطٌ
     * قريب قد تكون إعادته في الطابور.
     */
    private function strandedSince(Campaign $campaign, CampaignRetryService $retryService): string|false|null
    {
        $sending = CampaignLog::where('campaign_id', $campaign->id)
            ->whereIn('status', ['pending', 'ongoing'])
            ->exists();

        if ($sending || !$retryService->hasRetryableFailures($campaign)) {
            return false;
        }

        $lastActivity = collect([
            CampaignMessageAttempt::where('campaign_id', $campaign->id)->max('executed_at'),
            CampaignLog::where('campaign_id', $campaign->id)->max('updated_at'),
        ])->filter()->max();

        // والتطبيق لا يحدّ الفترة، فالأطول منها إن زادت.
        $intervals = $retryService->getCampaignRetrySettings($campaign)['intervals'];
        $longest = max(self::LONGEST_ALLOWED_INTERVAL_HOURS, (int) max($intervals ?: [0]));
        $cutoff = now()->subHours($longest + self::GRACE_HOURS);

        if ($lastActivity !== null && Carbon::parse($lastActivity, 'UTC')->greaterThan($cutoff)) {
            return false;
        }

        return $lastActivity;
    }
}

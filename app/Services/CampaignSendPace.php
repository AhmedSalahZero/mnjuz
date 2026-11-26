<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * «المدة بين كل 10 جهات اتصال» — إعداد المنشأة لإيقاع حملاتها.
 *
 * التاجر يحدّد الدقائق (metadata.campaigns.send_pause_minutes): تخرج عشر
 * رسائل، ثم تنتظر القناة المدة، ثم العشر التالية. 0 — الافتراضي — يعني
 * الإرسال بلا انتظار كما كان قبل الإعداد.
 *
 * الانتظار للقناة لا للحملة، كحصّة الموزّع (ProcessCampaignMessagesJob):
 * حدود المنصّة على الحساب المُرسِل، فحملتا واتساب معاً تتقاسمان الإيقاع.
 * والمجموعة تُعدّ عبر الدورات: البريد يخرج 2 في الدورة فتكتمل عشرته في
 * خمس، وحملة من خمس تُكمل الحملةُ بعدها عشرتها.
 *
 * والمجموعة تنتهي بأحد أمرين: أن تكتمل عشرتها فتنتظر القناة، أو أن تسكت
 * القناة مدة الانتظار نفسها فلا معنى لانتظارٍ آخر — الحملة التالية تبدأ
 * عشرةً جديدة.
 *
 * الحالة في الـ cache لا في جدول: ضياعها (cache:clear) يُخرج مجموعة واحدة
 * قبل وقتها، لا أكثر. والمدة لا تُحفظ معها بل تُقرأ من الإعداد في كل دورة،
 * فتقصيرها أو إلغاؤها يسري على الانتظار الجاري.
 */
final class CampaignSendPace
{
    public const DEFAULT_PAUSE_MINUTES = 0;

    /** ساعة: أطول منها تجعل حملة من ألف جهة تمتدّ أياماً. */
    public const MAX_PAUSE_MINUTES = 60;

    /** أطول من أقصى مدة، فلا تنتهي الحالة والقناة تنتظر. */
    private const STATE_TTL_SECONDS = 7200;

    /** المدة من metadata المنشأة، محصورة بين 0 والحدّ الأقصى. */
    public static function pauseMinutes(array $organizationMetadata): int
    {
        $minutes = $organizationMetadata['campaigns']['send_pause_minutes'] ?? null;

        if (!is_numeric($minutes)) {
            return self::DEFAULT_PAUSE_MINUTES;
        }

        return max(0, min(self::MAX_PAUSE_MINUTES, (int) $minutes));
    }

    public static function groupSize(): int
    {
        return max(1, (int) config('campaigns.send_pause_group_size', 10));
    }

    /**
     * ما تعرضه شاشة الإعدادات في الويب والتطبيق.
     *
     * @return array{minutes: int, group_size: int, max_minutes: int}
     */
    public static function settings(array $organizationMetadata): array
    {
        return [
            'minutes' => self::pauseMinutes($organizationMetadata),
            'group_size' => self::groupSize(),
            'max_minutes' => self::MAX_PAUSE_MINUTES,
        ];
    }

    /** كم رسالة تخرج لهذه القناة في هذه الدورة: 0 إن كانت تنتظر. */
    public function allowance(int $organizationId, string $channel, int $channelBatch, int $pauseMinutes): int
    {
        if ($pauseMinutes <= 0) {
            return $channelBatch;
        }

        $sent = $this->sentInCurrentGroup($organizationId, $channel, $pauseMinutes);

        if ($sent === null) {
            return 0;
        }

        return max(0, min($channelBatch, self::groupSize() - $sent));
    }

    /** يُعدّ ما خرج؛ واكتمال العشرة يبدأ الانتظار. */
    public function record(int $organizationId, string $channel, int $dispatched, int $pauseMinutes): void
    {
        if ($pauseMinutes <= 0 || $dispatched <= 0) {
            return;
        }

        $sent = ($this->sentInCurrentGroup($organizationId, $channel, $pauseMinutes) ?? 0) + $dispatched;

        Cache::put($this->key($organizationId, $channel), [
            'sent' => $sent,
            'last_at' => now()->getTimestamp(),
        ], self::STATE_TTL_SECONDS);
    }

    /**
     * ما خرج من المجموعة الجارية، أو null إن كانت مكتملة والقناة تنتظر.
     *
     * مرور المدة منذ آخر إرسال ينهي المجموعة أيّاً كان عددها: المكتملة
     * انتهى انتظارها، والناقصة سكتت القناة بعدها مدةً تكفي.
     */
    private function sentInCurrentGroup(int $organizationId, string $channel, int $pauseMinutes): ?int
    {
        $state = Cache::get($this->key($organizationId, $channel));

        if (!is_array($state) || now()->getTimestamp() >= (int) ($state['last_at'] ?? 0) + $pauseMinutes * 60) {
            return 0;
        }

        $sent = (int) ($state['sent'] ?? 0);

        return $sent >= self::groupSize() ? null : $sent;
    }

    private function key(int $organizationId, string $channel): string
    {
        return "campaigns:send_pace:{$organizationId}:{$channel}";
    }
}

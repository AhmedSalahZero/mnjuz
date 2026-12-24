<?php

namespace App\Services\Salla;

use App\Models\SallaAutomation;
use App\Models\SallaAutomationRun;
use App\Models\SallaConnection;
use App\Models\SallaWebhookEvent;
use Illuminate\Support\Facades\DB;

/** سلات تحولت لطلب بعد رسالتها. لا يثبت أن الرسالة هي السبب. */
final class SallaReport
{
    private const WINDOW_DAYS = 3;
    public const SHOWN_DAYS = 30;

    /** حدث «السلة اتشرت»: يُحسب على آخر رسالة وصلت قبله، ومرة واحدة للسلة. */
    public static function purchased(SallaConnection $connection, array $cart, SallaWebhookEvent $event): void
    {
        $boughtAt = $event->occurred_at;
        $messages = fn () => SallaAutomationRun::where('organization_id', $connection->organization_id)
            ->where('kind', SallaAutomation::CART)->where('object_id', (int) ($cart['id'] ?? 0));

        if ($messages()->whereNotNull('purchased_at')->exists()) {
            return;
        }

        $last = $messages()->where('status', SallaAutomationRun::SENT)
            ->where('sent_at', '<=', $boughtAt)
            ->where('sent_at', '>=', $boughtAt->copy()->subDays(self::WINDOW_DAYS))
            ->orderByDesc('sent_at')->orderByDesc('id')->first();

        $total = $cart['total'] ?? null;
        $amount = is_array($total) ? ($total['amount'] ?? null) : $total;
        $last?->update([
            'purchased_at' => $boughtAt,
            'purchased_amount' => is_numeric($amount) ? $amount : null,
            'purchased_currency' => mb_substr((string) ($cart['currency'] ?? $total['currency'] ?? ''), 0, 3) ?: null,
        ]);
    }

    /**
     * سلات لا رسائل: قاعدتان قد تراسلان السلة نفسها.
     *
     * @return array{days: int, sent: int, purchased: int, totals: list<array{currency: string, amount: float}>}
     */
    public static function summary(int $organizationId): array
    {
        $rows = fn () => SallaAutomationRun::where('organization_id', $organizationId)
            ->where('kind', SallaAutomation::CART)->where('status', SallaAutomationRun::SENT)
            ->where('sent_at', '>=', now()->subDays(self::SHOWN_DAYS));

        return [
            'days' => self::SHOWN_DAYS,
            'sent' => $rows()->distinct()->count('object_id'),
            'purchased' => $rows()->whereNotNull('purchased_at')->count(),
            'totals' => $rows()->whereNotNull('purchased_at')->whereNotNull('purchased_amount')
                ->groupBy('purchased_currency')->orderBy('purchased_currency')
                ->get(['purchased_currency', DB::raw('SUM(purchased_amount) as amount')])
                ->map(fn ($row) => ['currency' => (string) $row->purchased_currency, 'amount' => (float) $row->amount])->all(),
        ];
    }
}

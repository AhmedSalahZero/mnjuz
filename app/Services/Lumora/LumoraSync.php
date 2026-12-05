<?php

namespace App\Services\Lumora;

use App\Jobs\ProcessLumoraEvent;
use App\Models\LumoraConnection;
use Illuminate\Support\Facades\DB;
use App\Models\LumoraSyncState;
use App\Models\LumoraWebhookEvent;
use Carbon\CarbonImmutable;

/**
 * مزامنة updated_since للنسخة المحلية.
 *
 * - أول مرة: كل العملاء، والحجوزات من 180 يوماً.
 * - بعدها: ما تغيّر منذ بداية الجولة السابقة، ناقص 5 دقائق احتياطاً.
 * - صفحة صفحة، ومكان التوقف يُحفظ بعد كل صفحة: الجولة التالية تكمل منه.
 * - لا ترسل رسائل ولا تكتب سطوراً: الأحداث وحدها تفعل ذلك.
 */
class LumoraSync
{
    public const KINDS = ['clients', 'bookings'];
    private const FIRST_DAYS = 180;
    private const OVERLAP_MINUTES = 5;
    /** في الجولة الواحدة لكل نوع في فرع: 50 صفحة (5000 سجل)، والباقي في الجولة التالية. */
    private const PAGES_PER_RUN = 50;

    public function __construct(private LumoraMirror $mirror)
    {
    }

    /** @throws LumoraException يوقف هذا الربط، والحالة محفوظة. */
    public function run(LumoraConnection $connection): void
    {
        $client = LumoraClient::background($connection);

        foreach ($connection->branches as $branch) {
            foreach (self::KINDS as $kind) {
                $this->kind($client, $connection, (string) $branch['id'], $kind);
            }
        }
    }

    private function kind(LumoraClient $client, LumoraConnection $connection, string $branchId, string $kind): void
    {
        $state = LumoraSyncState::firstOrCreate(['connection_id' => $connection->id, 'branch_id' => $branchId, 'kind' => $kind]);

        // جولة جديدة: نبدأ من الصفحة الأولى ونحفظ وقت البداية.
        if ($state->cursor === null) {
            $state->update(['run_started_at' => now()]);
        }

        // الجولة تكمل بالمرشّحات نفسها التي بدأت بها، فالـ cursor لا يتبدّل معناه.
        $query = ['branch_id' => $branchId, 'per_page' => 100];
        if ($state->since !== null) {
            $query['updated_since'] = CarbonImmutable::parse($state->since)->subMinutes(self::OVERLAP_MINUTES)->utc()->format('Y-m-d\TH:i:s\Z');
        } elseif ($kind === 'bookings') {
            $query['from'] = CarbonImmutable::parse($state->run_started_at)->subDays(self::FIRST_DAYS)->toDateString();
        }

        for ($page = 0; $page < self::PAGES_PER_RUN; $page++) {
            try {
                $json = $client->get("/{$kind}", $query + ($state->cursor ? ['cursor' => $state->cursor] : []));
            } catch (LumoraException $e) {
                // حالة الاتصال (down، busy، reconnect) أوضح من رمز لامورا الخام.
                $known = in_array($e->state, [LumoraException::DOWN, LumoraException::BUSY, LumoraException::RECONNECT, LumoraException::PLAN], true);
                $state->update(['last_error' => mb_substr($known ? $e->state : ($e->apiCode ?? $e->state), 0, 64)]);
                throw $e;
            }

            foreach ($json['data'] ?? [] as $row) {
                $kind === 'clients'
                    ? $this->mirror->client($connection, $branchId, LumoraEvents::withoutHealth($row))
                    : $this->mirror->booking($connection, $branchId, $row);
            }

            $next = $json['meta']['next_cursor'] ?? null;
            if (!$next) {
                $state->update(['since' => $state->run_started_at, 'cursor' => null, 'completed_at' => now(), 'last_error' => null]);

                return;
            }

            $state->update(['cursor' => (string) $next, 'last_error' => null]);
        }
    }

    /**
     * أحداث لم تُعالج: عامل توقف أثناءها، أو تأخر عن موعد إعادتها، أو لم
     * تُرسل مهمتها أصلاً.
     */
    public static function resendStuckEvents(): int
    {
        $limit = now()->subMinutes(10);

        // توقف العامل وسط المعالجة يُحتسب محاولة: حدث يوقفه في كل مرة ينتهي «فاشلاً».
        $stuck = LumoraWebhookEvent::where('status', LumoraWebhookEvent::PROCESSING)->where('updated_at', '<', $limit);
        (clone $stuck)->where('attempts', '>=', count(ProcessLumoraEvent::BACKOFF))
            ->update(['status' => LumoraWebhookEvent::FAILED, 'error_code' => 'stopped', 'updated_at' => now()]);
        $stuck->update(['status' => LumoraWebhookEvent::PENDING, 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);

        $ids = LumoraWebhookEvent::where('status', LumoraWebhookEvent::PENDING)
            ->where(fn ($q) => $q->where('next_attempt_at', '<', $limit)
                ->orWhere(fn ($q) => $q->whereNull('next_attempt_at')->where('created_at', '<', $limit)))
            ->orderBy('id')->limit(500)->pluck('id');

        foreach ($ids as $id) {
            ProcessLumoraEvent::dispatch((int) $id)->onQueue('default');
        }

        return $ids->count();
    }

    /** محتوى الحدث بعد 7 أيام، والصف بعد 30 يوماً، كما تفعل لامورا. */
    public static function clean(): void
    {
        LumoraWebhookEvent::where('created_at', '<', now()->subDays(30))->delete();
        LumoraWebhookEvent::whereNotNull('payload')->where('created_at', '<', now()->subDays(7))->update(['payload' => null]);
    }
}

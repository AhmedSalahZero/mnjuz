<?php

namespace App\Console\Commands;

use App\Jobs\ProcessSallaEvent;
use App\Models\SallaWebhookEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** أحداث سلة: يعيد المعلق (عامل توقف مثلاً)، ويمسح القديم. */
class ResendSallaEvents extends Command
{
    protected $signature = 'salla:events';

    protected $description = 'Resend stuck Salla events and clear the old ones';

    public function handle(): int
    {
        $limit = now()->subMinutes(10);

        // توقف العامل وسط المعالجة يُحتسب محاولة: حدث يوقفه في كل مرة ينتهي «فاشلاً».
        $stuck = SallaWebhookEvent::where('status', SallaWebhookEvent::PROCESSING)->where('updated_at', '<', $limit);
        (clone $stuck)->where('attempts', '>=', count(ProcessSallaEvent::BACKOFF))
            ->update(['status' => SallaWebhookEvent::FAILED, 'error_code' => 'stopped', 'updated_at' => now()]);
        $stuck->update(['status' => SallaWebhookEvent::PENDING, 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);

        SallaWebhookEvent::where('status', SallaWebhookEvent::PENDING)
            ->whereNotNull('payload')
            ->where(fn ($q) => $q->where('next_attempt_at', '<', $limit)
                ->orWhere(fn ($q) => $q->whereNull('next_attempt_at')->where('created_at', '<', $limit)))
            ->orderBy('id')->limit(500)->pluck('id')
            ->each(fn ($id) => ProcessSallaEvent::dispatch((int) $id)->onQueue('default'));

        SallaWebhookEvent::where('created_at', '<', now()->subDays(30))->delete();
        SallaWebhookEvent::whereNotNull('payload')->where('created_at', '<', now()->subDays(7))->update(['payload' => null]);

        return self::SUCCESS;
    }
}

<?php

namespace App\Jobs;

use App\Models\SallaWebhookEvent;
use App\Services\Salla\SallaEvents;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * يعالج حدثاً من سلة. رددنا على سلة بالقبول، فالفشل هنا يُعاد من عندنا
 * بانتظار يزيد، ثم «فشل». salla:events يعيد ما بقي معلقاً.
 */
class ProcessSallaEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** الانتظار قبل كل إعادة، بالثواني: دقيقة، 5، 15، ساعة، 3 ساعات. */
    public const BACKOFF = [60, 300, 900, 3600, 10800];

    /** نحسب المحاولات بأنفسنا في attempts؛ هذا سقف للطابور فقط. */
    public $tries = 10;
    public $timeout = 90;

    public function __construct(public int $eventId)
    {
    }

    public function handle(): void
    {
        // عامل واحد يعالج الحدث: من يحجزه أولاً.
        $claimed = SallaWebhookEvent::whereKey($this->eventId)
            ->where('status', SallaWebhookEvent::PENDING)
            ->update(['status' => SallaWebhookEvent::PROCESSING, 'updated_at' => now()]);
        $event = $claimed ? SallaWebhookEvent::find($this->eventId) : null;
        if ($event === null) {
            return;
        }

        try {
            app(SallaEvents::class)->process($event);
        } catch (\Throwable $e) {
            Log::error('Salla event failed', ['event_id' => $event->id, 'event' => $event->event, 'error' => class_basename($e) . ': ' . $e->getMessage()]);
            $this->retryOrFail($event, class_basename($e));

            return;
        }

        $event->update([
            'status' => SallaWebhookEvent::DONE,
            'attempts' => $event->attempts + 1,
            'processed_at' => now(),
            'next_attempt_at' => null,
            'error_code' => null,
            // أحداث التطبيق فيها الرموز وكود الربط، ولا حاجة لها بعد تنفيذها.
        ] + (str_starts_with($event->event, 'app.') ? ['payload' => null] : []));
    }

    private function retryOrFail(SallaWebhookEvent $event, string $code): void
    {
        $attempts = $event->attempts + 1;
        $retry = $attempts <= count(self::BACKOFF);

        $event->update([
            'attempts' => $attempts,
            'error_code' => mb_substr($code, 0, 64),
            'status' => $retry ? SallaWebhookEvent::PENDING : SallaWebhookEvent::FAILED,
            'next_attempt_at' => $retry ? now()->addSeconds(self::BACKOFF[$attempts - 1]) : null,
        ]);

        if ($retry && $this->job !== null) {
            $this->release(self::BACKOFF[$attempts - 1]);
        }
    }
}

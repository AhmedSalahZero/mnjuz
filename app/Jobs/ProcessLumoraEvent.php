<?php

namespace App\Jobs;

use App\Models\LumoraWebhookEvent;
use App\Services\Lumora\LumoraEvents;
use App\Services\Lumora\LumoraException;
use App\Services\Lumora\LumoraStaffLine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * يعالج حدثاً من لامورا: النسخة المحلية، ثم سطر الموظف والقواعد.
 *
 * لامورا لا تعيد الحدث بعد أن قبلناه، فالفشل هنا يُعاد من عندنا: بانتظار
 * يزيد، ثم «فشل» يظهر في صفحة لامورا. lumora:sync يعيد إرسال ما بقي معلقاً.
 */
class ProcessLumoraEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** الانتظار قبل كل إعادة، بالثواني: دقيقة، 5، 15، ساعة، 3 ساعات. */
    public const BACKOFF = [60, 300, 900, 3600, 10800];

    /** نحسب المحاولات بأنفسنا في attempts؛ هذا سقف للطابور فقط. */
    public $tries = 10;
    public $timeout = 60;

    /** المؤقت والتوقّف يُعادان. الباقي لا تفيد إعادته. */
    private const RETRY_STATES = [LumoraException::DOWN, LumoraException::BUSY, LumoraException::RECONNECT, LumoraException::PLAN];

    private const LOCK_SECONDS = 90;
    private const WAIT_SECONDS = 15;

    public function __construct(public int $eventId)
    {
    }

    public function handle(): void
    {
        $events = app(LumoraEvents::class);

        // عامل واحد يعالج الحدث: من يحجزه أولاً. الإرسال المكرر للمهمة
        // (lumora:sync يعيد المتأخر) لا يكتب سطرين ولا يشغّل القاعدة مرتين.
        $claimed = LumoraWebhookEvent::whereKey($this->eventId)
            ->where('status', LumoraWebhookEvent::PENDING)
            ->update(['status' => LumoraWebhookEvent::PROCESSING, 'updated_at' => now()]);
        $event = $claimed ? LumoraWebhookEvent::find($this->eventId) : null;
        if ($event === null) {
            return;
        }
        if ($event->connection === null) {
            $event->update(['status' => LumoraWebhookEvent::FAILED, 'error_code' => 'not_connected']);

            return;
        }

        // أحداث الربط الواحد واحداً بعد آخر: حدثان لحجز واحد على عاملين
        // يقرآن النسخة قبل أن يكتبها أحدهما، فيُبلَّغ «تغيّر الموعد» مرتين.
        $lock = Cache::lock("lumora_events_{$event->connection_id}", self::LOCK_SECONDS);
        if (!$lock->get()) {
            // مهمة جديدة لا release: إعادة المهمة نفسها تستهلك محاولاتها، وعشرون
            // حدثاً معاً تنتهي بها قبل دورها. الترتيب بين حدثين ينتظران غير مضمون
            // (كما مع release)، والأقدم منهما لحجز واحد يُسجَّل ولا يشغّل قواعد.
            $event->update(['status' => LumoraWebhookEvent::PENDING, 'next_attempt_at' => now()->addSeconds(self::WAIT_SECONDS)]);
            // طابور sync ينفّذ فوراً بلا تأخير، فتعود المهمة إلى نفسها بلا نهاية.
            // يبقى الحدث معلقاً، وlumora:sync يعيده.
            if (!$this->job instanceof \Illuminate\Queue\Jobs\SyncJob) {
                self::dispatch($event->id)->onQueue('default')->delay(now()->addSeconds(self::WAIT_SECONDS));
            }

            return;
        }

        try {
            $this->work($events, $event);
        } finally {
            $lock->release();
        }
    }

    private function work(LumoraEvents $events, LumoraWebhookEvent $event): void
    {
        try {
            $result = $events->process($event);
        } catch (LumoraException $e) {
            $this->retryOrFail($event, $e->state, $e->apiCode ?? $e->state);

            return;
        } catch (\Throwable $e) {
            // خطأ غير متوقع (قاعدة البيانات مثلاً): يُعاد كالانقطاع، ثم «فشل».
            Log::error('Lumora event failed', ['event_id' => $event->id, 'error' => $e->getMessage()]);
            $this->retryOrFail($event, LumoraException::DOWN, 'error');

            return;
        }

        if ($result['stale']) {
            $event->update(['status' => LumoraWebhookEvent::STALE, 'processed_at' => now(), 'attempts' => $event->attempts + 1]);

            return;
        }

        $event->update(['status' => LumoraWebhookEvent::DONE, 'processed_at' => now(), 'attempts' => $event->attempts + 1, 'error_code' => null, 'next_attempt_at' => null]);

        if ($result['kind'] !== null && $result['booking'] !== null) {
            try {
                LumoraStaffLine::add($event->connection, $result['kind'], $result['booking']);
                app(\App\Services\Lumora\LumoraAutomations::class)->fromEvent($event, $result['kind'], $result['booking']);
            } catch (\Throwable $e) {
                // النسخة حُدّثت: الإعادة تراه حدثاً قديماً. يُسجَّل ويظهر رمزه.
                Log::error('Lumora event line or rules failed', ['event_id' => $event->id, 'error' => $e->getMessage()]);
                $event->update(['error_code' => 'after_effects']);
            }
        }
    }

    private function retryOrFail(LumoraWebhookEvent $event, string $state, string $code): void
    {
        $attempts = $event->attempts + 1;
        $retry = in_array($state, self::RETRY_STATES, true) && $attempts <= count(self::BACKOFF);

        $event->update([
            'attempts' => $attempts,
            'error_code' => mb_substr($code, 0, 64),
            'status' => $retry ? LumoraWebhookEvent::PENDING : LumoraWebhookEvent::FAILED,
            'next_attempt_at' => $retry ? now()->addSeconds(self::BACKOFF[$attempts - 1]) : null,
        ]);

        if ($retry && $this->job !== null) {
            $this->release(self::BACKOFF[$attempts - 1]);
        }
    }
}

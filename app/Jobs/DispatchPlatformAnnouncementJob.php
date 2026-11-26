<?php

namespace App\Jobs;

use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementRecipient;
use App\Services\PlatformAnnouncements\AnnouncementAudience;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

/**
 * توزيع رسالة جماعية: صفّ لكل منشأة في الجمهور بحالته الأولى، ثم مهمّة
 * توصيل لكل مالك (البريد) أو لكل مئة مالك (الإشعار). النافذة لا تحتاج
 * توصيلاً: تظهر عند المالك في طلبه التالي.
 *
 * الجمهور يُقرأ الآن لا وقت الحفظ: منشأة حُظرت أو حُذفت في الأثناء لا تصلها.
 *
 * إعادة التشغيل آمنة: insertOrIgnore على (الرسالة، المنشأة)، والتوصيل
 * لصفوف pending وحدها، وكل مهمّة توصيل تحجز صفوفها قبل الإرسال.
 */
class DispatchPlatformAnnouncementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const PUSH_CHUNK = 100;

    public $tries = 3;
    // هنّة قصيرة في القاعدة لا تستنفد المحاولات الثلاث في ثوانٍ.
    public $backoff = [10, 60];
    public $timeout = 300;

    /** حجم دفعة القراءة والإدخال (يُصغَّر في الاختبار ليُرى أكثر من دفعة). */
    public int $chunkSize = 500;

    public function __construct(public int $announcementId)
    {
        $this->onQueue('default');
    }

    public function handle(AnnouncementAudience $audience): void
    {
        // queued أو sending (محاولة سابقة سقطت) فقط. failed أُغلقت صفوفه وسُجّل
        // سببه: تشغيلٌ لاحق (queue:retry) كان يقلبها «أُرسلت» وصفوفها فاشلة.
        $announcement = PlatformAnnouncement::find($this->announcementId);
        if (!$announcement || !in_array($announcement->status, [PlatformAnnouncement::STATUS_QUEUED, PlatformAnnouncement::STATUS_SENDING], true)) {
            return;
        }

        $announcement->update([
            'status' => PlatformAnnouncement::STATUS_SENDING,
            'started_at' => $announcement->started_at ?? now(),
        ]);

        $audience->rows($announcement->audience ?? [])
            ->chunkById($this->chunkSize, function ($rows) use ($announcement) {
                $now = now();
                PlatformAnnouncementRecipient::insertOrIgnore($rows->map(fn ($row) => [
                    'announcement_id' => $announcement->id,
                    'organization_id' => $row->organization_id,
                    'user_id' => $row->user_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ] + $this->initialState($announcement->channel, $row, $now))->all());
            }, 'o.id', 'organization_id');

        $this->dispatchDeliveries($announcement);

        $announcement->update([
            'status' => PlatformAnnouncement::STATUS_SENT,
            'sent_at' => now(),
            'last_error' => null,
        ]);
    }

    /** @return array{status: string, sent_at: mixed, skip_reason: ?string} */
    private function initialState(string $channel, object $row, \DateTimeInterface $now): array
    {
        $skip = fn (string $reason) => ['status' => PlatformAnnouncementRecipient::STATUS_SKIPPED, 'sent_at' => null, 'skip_reason' => $reason];
        $pending = ['status' => PlatformAnnouncementRecipient::STATUS_PENDING, 'sent_at' => null, 'skip_reason' => null];

        if ($row->user_id === null) {
            return $skip(PlatformAnnouncementRecipient::SKIP_NO_OWNER);
        }

        return match ($channel) {
            PlatformAnnouncement::CHANNEL_EMAIL => $row->email === '' ? $skip(PlatformAnnouncementRecipient::SKIP_NO_EMAIL) : $pending,
            PlatformAnnouncement::CHANNEL_PUSH => (bool) $row->has_device ? $pending : $skip(PlatformAnnouncementRecipient::SKIP_NO_DEVICE),
            // النافذة تصل حين تُحفظ: يراها المالك في طلبه التالي.
            default => ['status' => PlatformAnnouncementRecipient::STATUS_SENT, 'sent_at' => $now, 'skip_reason' => null],
        };
    }

    /**
     * مالك واحد لكل مهمّة، مهما كانت منشآته: بريد واحد وإشعار واحد. صفوف
     * النافذة تبدأ «sent» فلا pending فيها، ولا مهمّة لها.
     */
    private function dispatchDeliveries(PlatformAnnouncement $announcement): void
    {
        $userIds = PlatformAnnouncementRecipient::where('announcement_id', $announcement->id)
            ->where('status', PlatformAnnouncementRecipient::STATUS_PENDING)
            ->whereNotNull('user_id')
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id);

        if ($announcement->channel === PlatformAnnouncement::CHANNEL_EMAIL) {
            foreach ($userIds as $userId) {
                SendPlatformAnnouncementEmailJob::dispatch($announcement->id, $userId);
            }

            return;
        }

        // لم يبقَ إلا الإشعار: النافذة لا pending فيها فالقائمة فارغة.
        foreach ($userIds->chunk(self::PUSH_CHUNK) as $chunk) {
            SendPlatformAnnouncementPushJob::dispatch($announcement->id, $chunk->values()->all());
        }
    }

    /**
     * سقطت المحاولات كلها. الصفوف التي أُدخلت بلا مهمّة توصيل تُغلق: «بانتظار
     * الإرسال» إلى الأبد كان يُخفي أنها لن تُرسل. المحجوز (sending) لمهمّة تعمل
     * الآن، وما أُرسل (والنافذة منه) يبقى كما هو.
     */
    public function failed(\Throwable $exception): void
    {
        PlatformAnnouncement::whereKey($this->announcementId)
            ->where('status', '!=', PlatformAnnouncement::STATUS_SENT)
            ->update([
                'status' => PlatformAnnouncement::STATUS_FAILED,
                'last_error' => Str::limit($exception->getMessage(), 1000),
            ]);

        PlatformAnnouncementRecipient::where('announcement_id', $this->announcementId)
            ->where('status', PlatformAnnouncementRecipient::STATUS_PENDING)
            ->update(['status' => PlatformAnnouncementRecipient::STATUS_FAILED, 'error' => 'fan_out_failed', 'updated_at' => now()]);
    }
}

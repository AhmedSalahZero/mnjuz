<?php

namespace App\Jobs;

use App\Mail\PlatformAnnouncementMail;
use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementRecipient;
use App\Models\Setting;
use App\Models\User;
use App\Services\PlatformAnnouncements\PlatformAnnouncementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * بريد الرسالة الجماعية لمالك واحد، مرّة واحدة مهما كانت منشآته.
 *
 * يُرسل داخل المهمّة (البريد ليس ShouldQueue) فيُسجَّل وقت إرساله الفعلي.
 * الحجز قبل الإرسال (pending ← sending) يمنع مهمّتين على المالك نفسه من
 * الإرسال مرّتين. إن قُتل العامل أثناء الإرسال بقيت الصفوف sending: بريد واحد
 * على الأكثر، لا بريدان، ويُغلق الحجز «انقطع» بعد مهلة المهمّة.
 */
class SendPlatformAnnouncementEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** إعادة المحاولة لأخطاء SMTP العابرة — انظر CustomEmail. */
    public $tries = 3;
    public $backoff = [10, 60];
    /** ولا مهمّة تعيش بعده: حجزٌ أقدم منه لمهمّة قُتلت. */
    public $timeout = 120;

    /**
     * عمر الحجز «المتروك» = المهلة + هذا. أقلّ عمر للحجز حين يعيد الطابور
     * مهمّةً قُتلت هو retry_after − المهلة (660 − 120)، فالحدّ دونه بهامش.
     */
    public const CLAIM_GRACE_SECONDS = 30;

    public function __construct(public int $announcementId, public int $userId)
    {
        $this->onQueue(config('messaging.email.queue', 'low'));
    }

    public function handle(): void
    {
        $announcement = PlatformAnnouncement::find($this->announcementId);
        if (!$announcement) {
            return;
        }

        // حجزٌ أقدم من مهلة المهمّة تركته مهمّة قُتلت (لا تعيش مهمّة بعد مهلتها):
        // قد يكون البريد وصل، فلا يُعاد، ولا يبقى «يُرسل» إلى الأبد. الحجز
        // الأحدث لمهمّة مكرّرة ترسل الآن، فلا يُمسّ.
        $this->rows()->where('status', PlatformAnnouncementRecipient::STATUS_SENDING)
            ->where('updated_at', '<', now()->subSeconds($this->timeout + self::CLAIM_GRACE_SECONDS))
            ->update(['status' => PlatformAnnouncementRecipient::STATUS_FAILED, 'error' => 'interrupted', 'updated_at' => now()]);

        // كل ما يُقرأ من القاعدة قبل الحجز: تعثّرٌ هنا يترك الصفوف pending
        // للإعادة، لا محجوزةً ثم «انقطع» بلا إرسال.
        $user = User::find($this->userId);
        // حُذف حساب المالك بعد التوزيع.
        if (!$user) {
            $this->closeWaiting(PlatformAnnouncementRecipient::STATUS_SKIPPED, ['skip_reason' => PlatformAnnouncementRecipient::SKIP_NO_OWNER]);

            return;
        }

        $email = trim((string) $user->email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->closeWaiting(PlatformAnnouncementRecipient::STATUS_SKIPPED, ['skip_reason' => PlatformAnnouncementRecipient::SKIP_INVALID_EMAIL]);

            return;
        }

        // أُطفئ SMTP بعد التوزيع: لا يُرسل، ويُعرف السبب في التفاصيل.
        if (!PlatformAnnouncementService::smtpActive()) {
            $this->closeWaiting(PlatformAnnouncementRecipient::STATUS_FAILED, ['error' => 'smtp_disabled']);

            return;
        }

        $companyName = (string) (Setting::where('key', 'company_name')->value('value') ?: config('app.name'));
        $logoUrl = $this->logoUrl();

        $claimed = $this->rows()->where('status', PlatformAnnouncementRecipient::STATUS_PENDING)
            ->update(['status' => PlatformAnnouncementRecipient::STATUS_SENDING, 'updated_at' => now()]);
        if ($claimed === 0) {
            return;
        }

        try {
            Mail::to($email)
                // بحروف صغيرة كما في Localization: التطبيق يقبل أي نصّ للغة.
                ->locale(strtolower((string) ($user->language ?: config('app.locale', 'en'))))
                ->send(new PlatformAnnouncementMail($announcement->title, $announcement->body, $companyName, $logoUrl));
        } catch (\Throwable $exception) {
            if ($this->attempts() < $this->tries) {
                $this->rows()->where('status', PlatformAnnouncementRecipient::STATUS_SENDING)
                    ->update(['status' => PlatformAnnouncementRecipient::STATUS_PENDING, 'updated_at' => now()]);

                throw $exception;
            }

            $this->finish(PlatformAnnouncementRecipient::STATUS_FAILED, ['error' => Str::limit($exception->getMessage(), 490)]);

            return;
        }

        $this->finish(PlatformAnnouncementRecipient::STATUS_SENT, ['sent_at' => now()]);
    }

    /**
     * انتهت المحاولات (مهلة العامل…) ولا محاولة بعدها: ما بقي محجوزاً أو
     * أُعيد للانتظار فاشلٌ بسببه — لا «بانتظار الإرسال» إلى الأبد.
     */
    public function failed(\Throwable $exception): void
    {
        $this->rows()->whereIn('status', [PlatformAnnouncementRecipient::STATUS_PENDING, PlatformAnnouncementRecipient::STATUS_SENDING])
            ->update(['status' => PlatformAnnouncementRecipient::STATUS_FAILED, 'error' => Str::limit($exception->getMessage(), 490), 'updated_at' => now()]);
    }

    private function rows()
    {
        return PlatformAnnouncementRecipient::where('announcement_id', $this->announcementId)
            ->where('user_id', $this->userId);
    }

    /** ما لم يُحجز بعد ينتهي بلا إرسال (بريد غير صالح، SMTP مطفأ). */
    private function closeWaiting(string $status, array $attributes): void
    {
        $this->rows()->where('status', PlatformAnnouncementRecipient::STATUS_PENDING)
            ->update(['status' => $status, 'updated_at' => now()] + $attributes);
    }

    private function finish(string $status, array $attributes): void
    {
        $this->rows()->where('status', PlatformAnnouncementRecipient::STATUS_SENDING)
            ->update(['status' => $status, 'updated_at' => now()] + $attributes);
    }

    /** الشعار كما في رسالة رمز التحقّق (UserVerificationCodeMail). */
    private function logoUrl(): ?string
    {
        $logo = Setting::where('key', 'logo')->value('value');

        return $logo ? url('/media/' . ltrim($logo, '/')) : null;
    }
}

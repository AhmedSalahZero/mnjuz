<?php

namespace App\Jobs;

use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementRecipient;
use App\Models\User;
use App\Services\Firebase\FcmNotification;
use App\Services\PlatformAnnouncements\PlatformAnnouncementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * إشعار الرسالة الجماعية لدفعة من الملّاك (حتى مئة)، برمز OAuth واحد.
 *
 * على low لا high: دفعات الإعلان لا تؤخّر إشعارات المحادثات.
 * يكفي أن يصل جهاز واحد من أجهزة المالك. FcmNotification يحذف الرمز الذي لم
 * يعد مسجّلاً، كما في إشعارات المحادثات.
 *
 * الإعادة آمنة: كل مالك يُحجز (pending ← sending) قبل الإرسال، فالمحاولة
 * التالية لا تصل إلا من لم يُحجز. ومن بقي محجوزاً من محاولة قُتلت يُغلق
 * «انقطع» بلا إعادة إرسال.
 */
class SendPlatformAnnouncementPushJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $backoff = [30, 120];
    public $timeout = 300;

    /**
     * عمر الحجز «المتروك» = المهلة + هذا. أقلّ عمر للحجز حين يعيد الطابور
     * مهمّةً قُتلت هو retry_after − المهلة (660 − 300 = 360)، فالحدّ دونه بهامش.
     */
    public const CLAIM_GRACE_SECONDS = 30;

    /** @param  array<int, int>  $userIds */
    public function __construct(public int $announcementId, public array $userIds)
    {
        $this->onQueue('low');
    }

    public function handle(FcmNotification $fcm): void
    {
        $announcement = PlatformAnnouncement::find($this->announcementId);
        if (!$announcement || $this->userIds === []) {
            return;
        }

        // حجزٌ أقدم من مهلة المهمّة تركته مهمّة قُتلت (لا تعيش مهمّة بعد مهلتها):
        // قد يكون الإشعار وصل، فلا يُعاد، ولا يبقى «يُرسل» إلى الأبد. الحجز الأحدث
        // لدفعة مكرّرة ترسل الآن، فلا يُمسّ.
        $this->rows()->where('status', PlatformAnnouncementRecipient::STATUS_SENDING)
            ->where('updated_at', '<', now()->subSeconds($this->timeout + self::CLAIM_GRACE_SECONDS))
            ->update(['status' => PlatformAnnouncementRecipient::STATUS_FAILED, 'error' => 'interrupted', 'updated_at' => now()]);

        if (!$fcm->isConfigured()) {
            // بلا ملف حساب الخدمة أو معرّف المشروع: لن ينجح بالإعادة.
            if (!PlatformAnnouncementService::pushConfigured()) {
                $this->closeRows([PlatformAnnouncementRecipient::STATUS_PENDING, PlatformAnnouncementRecipient::STATUS_SENDING], 'push_not_configured');

                return;
            }

            // البيانات موجودة ورمز OAuth لم يُجلب (انقطاع، ساعة الخادم): عابر.
            // لم يُحجز أحد بعد، فالإعادة لا ترسل لأحد مرّتين.
            if ($this->attempts() < $this->tries) {
                throw new \RuntimeException('FCM authentication failed: ' . ($fcm->getLastAuthError() ?? 'no access token'));
            }

            $this->closeRows([PlatformAnnouncementRecipient::STATUS_PENDING, PlatformAnnouncementRecipient::STATUS_SENDING], 'push_auth_failed');

            return;
        }

        $users = User::whereIn('id', $this->userIds)->with('deviceTokens')->get()->keyBy('id');
        // منشآت كل مالك في هذه الرسالة: organizationId في البيانات منها.
        $organizationsByUser = PlatformAnnouncementRecipient::where('announcement_id', $this->announcementId)
            ->whereIn('user_id', $this->userIds)
            ->orderBy('organization_id')
            ->get(['user_id', 'organization_id'])
            ->groupBy('user_id')
            ->map(fn ($rows) => $rows->pluck('organization_id')->map(fn ($id) => (int) $id)->all());

        foreach ($this->userIds as $userId) {
            $claimed = $this->rows($userId)->where('status', PlatformAnnouncementRecipient::STATUS_PENDING)
                ->update(['status' => PlatformAnnouncementRecipient::STATUS_SENDING, 'updated_at' => now()]);
            if ($claimed === 0) {
                continue;
            }

            // كإشعارات المحادثات: داخلٌ التطبيق الآن. الخروج يُفرغ
            // current_mobile_organization_id ولا يحذف الرمز، وقد يكون الجهاز لغيره.
            $user = $users->get($userId);
            // حُذف حساب المالك بعد التوزيع.
            if (!$user) {
                $this->finish($userId, PlatformAnnouncementRecipient::STATUS_SKIPPED, ['skip_reason' => PlatformAnnouncementRecipient::SKIP_NO_OWNER]);

                continue;
            }

            $tokens = $user->current_mobile_organization_id !== null ? $user->getDeviceTokens() : [];
            if ($tokens === []) {
                $this->finish($userId, PlatformAnnouncementRecipient::STATUS_SKIPPED, ['skip_reason' => PlatformAnnouncementRecipient::SKIP_NO_DEVICE]);

                continue;
            }

            [$delivered, $error] = $this->sendToDevices($fcm, $announcement, $userId, $this->organizationFor($user, $organizationsByUser[$userId] ?? []), $tokens);

            $delivered
                ? $this->finish($userId, PlatformAnnouncementRecipient::STATUS_SENT, ['sent_at' => now()])
                : $this->finish($userId, PlatformAnnouncementRecipient::STATUS_FAILED, ['error' => Str::limit((string) $error, 490)]);
        }
    }

    /**
     * @param  array<int, string>  $tokens
     * @return array{0: bool, 1: ?string}
     */
    private function sendToDevices(FcmNotification $fcm, PlatformAnnouncement $announcement, int $userId, string $organizationId, array $tokens): array
    {
        // FCM يقبل بيانات نصّية فقط. مفاتيح إشعار المحادثة كلها حاضرة كما في
        // MOBILE_MESSAGE_TYPES.md §8 (التطبيقات القديمة تقرؤها عند الضغط):
        // chatId فارغ يعني «لا محادثة»، والاسم والجوال فارغان.
        $data = [
            'type' => 'platform_announcement',
            'announcementUuid' => (string) $announcement->uuid,
            'contactFullName' => '',
            'phone' => '',
            'chatId' => '',
            'organizationId' => $organizationId,
            'userId' => (string) $userId,
            'createdAt' => now()->format('Y-m-d H:i:s'),
        ];

        $delivered = false;
        $error = null;
        foreach ($tokens as $token) {
            try {
                $result = $fcm->send($announcement->title, $announcement->body, $token, $data);
            } catch (\Throwable $exception) {
                Log::warning('Platform announcement push failed', ['user_id' => $userId, 'error' => $exception->getMessage()]);
                $error = $exception->getMessage();

                continue;
            }

            if (($result['status'] ?? false) === true) {
                $delivered = true;
            } else {
                $error = !empty($result['token_unregistered']) ? 'device_unregistered' : (string) ($result['message'] ?? 'push_failed');
            }
        }

        return [$delivered, $error];
    }

    /**
     * organizationId: المنشأة المفتوحة في التطبيق إن كانت من منشآته في هذه
     * الرسالة (كإشعار المحادثة)، وإلا أوّلها.
     *
     * @param  array<int, int>  $organizationIds
     */
    private function organizationFor(User $user, array $organizationIds): string
    {
        $current = (int) $user->current_mobile_organization_id;

        return (string) (in_array($current, $organizationIds, true) ? $current : ($organizationIds[0] ?? ''));
    }

    /**
     * سقطت المهمّة (مهلة العامل…) ولا محاولة ثانية: ما بقي محجوزاً، وما لم
     * يبلغه الدور بعد، فاشلٌ بسببه — لا «بانتظار الإرسال» إلى الأبد.
     */
    public function failed(\Throwable $exception): void
    {
        $this->closeRows([PlatformAnnouncementRecipient::STATUS_PENDING, PlatformAnnouncementRecipient::STATUS_SENDING], Str::limit($exception->getMessage(), 490));
    }

    /** صفوف الدفعة في هذه الحالات تفشل بهذا السبب. */
    private function closeRows(array $statuses, string $error): void
    {
        $this->rows()->whereIn('status', $statuses)
            ->update(['status' => PlatformAnnouncementRecipient::STATUS_FAILED, 'error' => $error, 'updated_at' => now()]);
    }

    private function rows(?int $userId = null)
    {
        return PlatformAnnouncementRecipient::where('announcement_id', $this->announcementId)
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId), fn ($q) => $q->whereIn('user_id', $this->userIds));
    }

    private function finish(int $userId, string $status, array $attributes): void
    {
        $this->rows($userId)->where('status', PlatformAnnouncementRecipient::STATUS_SENDING)
            ->update(['status' => $status, 'updated_at' => now()] + $attributes);
    }
}

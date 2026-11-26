<?php

namespace App\Services\PlatformAnnouncements;

use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementRecipient;

/**
 * الرسائل الجماعية «في لوحة التحكم» عند مالكها: أقدم ما لم يقرأه، وتعليم
 * القراءة.
 *
 * مرتبطة بالمستخدم لا بالمنشأة الحالية: مالك منشأتين يراها أيّاً دخل، ومرّة
 * واحدة، وقراءتها تعلّم صفوف منشآته كلها.
 */
class AnnouncementInbox
{
    /** @return array{uuid: string, title: string, body: string, created_at: string}|null */
    public function nextUnreadFor(int $userId): ?array
    {
        $announcement = PlatformAnnouncement::query()
            ->where('channel', PlatformAnnouncement::CHANNEL_IN_APP)
            ->whereIn('id', PlatformAnnouncementRecipient::query()
                ->select('announcement_id')
                ->where('user_id', $userId)
                ->whereNull('read_at')
                ->where('status', PlatformAnnouncementRecipient::STATUS_SENT))
            ->orderBy('id')
            ->first(['id', 'uuid', 'title', 'body', 'created_at']);

        if (!$announcement) {
            return null;
        }

        return [
            'uuid' => (string) $announcement->uuid,
            'title' => $announcement->title,
            'body' => $announcement->body,
            'created_at' => $announcement->created_at?->toIso8601String(),
        ];
    }

    /**
     * يعلّم الرسالة مقروءة لهذا المستخدم. false: ليست له، أو ليست نافذة.
     * القراءة الثانية لا تغيّر وقت الأولى.
     */
    public function markRead(string $uuid, int $userId): bool
    {
        $announcement = PlatformAnnouncement::where('uuid', $uuid)
            ->where('channel', PlatformAnnouncement::CHANNEL_IN_APP)
            ->first(['id']);
        if (!$announcement) {
            return false;
        }

        $rows = PlatformAnnouncementRecipient::where('announcement_id', $announcement->id)->where('user_id', $userId);
        if (!(clone $rows)->exists()) {
            return false;
        }

        (clone $rows)->where('status', PlatformAnnouncementRecipient::STATUS_SENT)
            ->update(['status' => PlatformAnnouncementRecipient::STATUS_READ, 'read_at' => now(), 'updated_at' => now()]);

        return true;
    }
}

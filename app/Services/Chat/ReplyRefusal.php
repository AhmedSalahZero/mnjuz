<?php

namespace App\Services\Chat;

use Illuminate\Http\JsonResponse;

/**
 * رفض إرسال في محادثة: من يحملها، وبأي سبب، وكيف يُقال لكل واجهة.
 *
 * 409 لا 403: الـ403 في هذه المسارات تعني «لا صلاحية» أو «الاشتراك منتهٍ»،
 * وهذا شيء آخر — المحادثة مع زميل الآن (ReplyGuard::ASSIGNED_TO_OTHER)، أو
 * زميل يكتب ردّاً فيها الآن (ReplyGuard::REPLY_LOCKED). code يقرؤه الويب
 * والتطبيق ليعرضا القفل بدل رسالة خطأ عامة.
 */
final class ReplyRefusal
{
    /**
     * @param  array{id: int, name: string}|null  $assignee  من تُسند إليه (ASSIGNED_TO_OTHER).
     * @param  array{id: int, name: string, expires_at: int}|null  $replying  من يكتب الآن (REPLY_LOCKED).
     */
    public function __construct(
        public readonly string $code,
        public readonly string $message,
        public readonly ?array $assignee,
        public readonly ?array $replying = null,
    ) {
    }

    /** هل هذا الكود أحد أسباب الرفض هنا؟ (الردود التي تمرّ بمحوّلات تفقد الكائن). */
    public static function isRefusalCode(mixed $code): bool
    {
        return in_array($code, [ReplyGuard::ASSIGNED_TO_OTHER, ReplyGuard::REPLY_LOCKED], true);
    }

    /** يعيد بناء الرفض من جسم ردّ الويب، أو null إن لم يكن رفضاً. */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data) || !self::isRefusalCode($data['code'] ?? null)) {
            return null;
        }

        return new self(
            (string) $data['code'],
            (string) ($data['message'] ?? ''),
            is_array($data['assignee'] ?? null) ? $data['assignee'] : null,
            is_array($data['replying'] ?? null) ? $data['replying'] : null,
        );
    }

    /** الويب (axios في ChatForm): JSON بالرسالة والسبب ومن يحملها. */
    public function webResponse(): JsonResponse
    {
        return response()->json(['success' => false] + $this->body(), 409);
    }

    /** التطبيق: الشكل نفسه مع statusCode كبقية ردوده. */
    public function apiResponse(): JsonResponse
    {
        return response()->json(['statusCode' => 409, 'success' => false] + $this->body(), 409);
    }

    /** المسارات التي تُرجع كائناً (ChatService::sendTemplateMessage). */
    public function legacyObject(): object
    {
        return (object) (['success' => false] + $this->body());
    }

    /** @return array<string, mixed> */
    private function body(): array
    {
        $body = [
            'code' => $this->code,
            'message' => $this->message,
            'assignee' => $this->assignee,
        ];

        if ($this->replying !== null) {
            // ساعة الخادم: الصفحة تحسب منها متى ينتهي الحجز بساعتها هي.
            $body['replying'] = $this->replying;
            $body['server_time'] = ReplyLock::nowMs();
        }

        return $body;
    }
}

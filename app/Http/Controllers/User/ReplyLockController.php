<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Services\Chat\ReplyGuard;
use App\Services\Chat\ReplyLock;
use App\Services\Chat\ReplyRefusal;
use App\Services\ChatService;
use Illuminate\Http\JsonResponse;

/**
 * «منع ردّين في الوقت نفسه» من صندوق الوارد على الويب.
 *
 *   POST   /chats/{uuid}/reply-lock   بدأ يكتب، أو ما زال يكتب (كل PING_SECONDS)
 *   DELETE /chats/{uuid}/reply-lock   مسح ما كتب أو غادر المحادثة
 *
 * الإرسال الناجح يفكّ الحجز بنفسه (ReplyGuard::send)، فلا تحتاجه الصفحة بعده.
 */
class ReplyLockController extends Controller
{
    public function store(string $uuid): JsonResponse
    {
        $contact = $this->contact($uuid);
        if (!$contact) {
            return response()->json(['success' => false, 'message' => __('Contact not found')], 404);
        }

        // ما لا يراه لا يكتب فيه: نفس قاعدة فتح المحادثة والإرسال.
        if (!(new ChatService((int) $contact->organization_id))->canAccessConversation(auth()->user(), $contact)) {
            return response()->json(['success' => false, 'message' => __('You are not allowed to access this conversation.')], 403);
        }

        $outcome = app(ReplyGuard::class)->holdReplyLock($contact, auth()->user());
        if ($outcome instanceof ReplyRefusal) {
            return $outcome->webResponse();
        }

        return response()->json(['success' => true] + $outcome + self::timings());
    }

    public function destroy(string $uuid): JsonResponse
    {
        $contact = $this->contact($uuid);
        if (!$contact) {
            return response()->json(['success' => false, 'message' => __('Contact not found')], 404);
        }

        // يفكّ حجزه هو وحده، فلا فحص صلاحية: من فقد المحادثة يفكّ ما حجز.
        return response()->json([
            'success' => true,
            'released' => app(ReplyGuard::class)->releaseReplyLock($contact, auth()->user()),
        ]);
    }

    private function contact(string $uuid): ?Contact
    {
        return Contact::where('uuid', $uuid)
            ->where('organization_id', (int) session()->get('current_organization'))
            ->whereNull('deleted_at')
            ->first();
    }

    /** @return array{ttl_seconds: int, ping_seconds: int, server_time: int} */
    private static function timings(): array
    {
        return [
            'ttl_seconds' => ReplyLock::TTL_SECONDS,
            'ping_seconds' => ReplyLock::PING_SECONDS,
            'server_time' => ReplyLock::nowMs(),
        ];
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\MobileApi;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Services\Chat\ReplyGuard;
use App\Services\Chat\ReplyLock;
use App\Services\Chat\ReplyRefusal;
use App\Services\ChatService;
use App\Services\ContactService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «منع ردّين في الوقت نفسه» من تطبيق الجوال — نظيرة ReplyLockController.
 *
 *   POST   /api/v1/chats/{id|uuid}/reply-lock   بدأ يكتب، أو ما زال يكتب
 *   DELETE /api/v1/chats/{id|uuid}/reply-lock   مسح ما كتب أو غادر المحادثة
 *
 * المنشأة من التوكن لا من الجلسة. انظر MOBILE_CONVERSATION_OWNERSHIP.md.
 */
class MobileReplyLockController extends Controller
{
    use MobileApi;

    public function store(Request $request, string $contact): JsonResponse
    {
        $found = $this->contact($request, $contact);
        if (!$found) {
            return $this->fail(404, __('Contact not found', [], getApiLang()));
        }

        // قيود الموظّف على الخادم (MOBILE_AGENT_RESTRICTIONS) كبقية نقاط المحادثة:
        // معطّلة ⇒ كما يرى التطبيق المحادثات اليوم.
        if (Contact::mobileAgentRestrictionsApply()
            && !(new ChatService($this->organizationId($request)))->canAccessConversation($request->user(), $found)) {
            return $this->forbidden(__('You are not allowed to access this conversation.', [], getApiLang()));
        }

        $outcome = app(ReplyGuard::class)->holdReplyLock($found, $request->user());
        if ($outcome instanceof ReplyRefusal) {
            return $outcome->apiResponse();
        }

        return $this->ok($outcome + [
            'ttl_seconds' => ReplyLock::TTL_SECONDS,
            'ping_seconds' => ReplyLock::PING_SECONDS,
            'server_time' => ReplyLock::nowMs(),
        ]);
    }

    public function destroy(Request $request, string $contact): JsonResponse
    {
        $found = $this->contact($request, $contact);
        if (!$found) {
            return $this->fail(404, __('Contact not found', [], getApiLang()));
        }

        return $this->ok(['released' => app(ReplyGuard::class)->releaseReplyLock($found, $request->user())]);
    }

    private function contact(Request $request, string $contact): ?Contact
    {
        return (new ContactService($this->organizationId($request)))->findInOrganizationByIdOrUuid($contact);
    }
}

<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Services\PlatformAnnouncements\AnnouncementInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * المالك يغلق نافذة الرسالة الجماعية فتُعلَّم مقروءة، وتعود التالية إن وُجدت.
 */
class PlatformAnnouncementController extends Controller
{
    public function markRead(Request $request, string $uuid, AnnouncementInbox $inbox): JsonResponse
    {
        // الأدمن داخلٌ «كمدير» يرى ما يراه المالك، ولا يقرأ عنه.
        if ($request->session()->get('admin_org_impersonation')) {
            abort(403);
        }

        $userId = (int) $request->user()->id;
        if (!$inbox->markRead($uuid, $userId)) {
            abort(404);
        }

        return response()->json(['next' => $inbox->nextUnreadFor($userId)]);
    }
}

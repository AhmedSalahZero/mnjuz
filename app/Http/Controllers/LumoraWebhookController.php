<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessLumoraEvent;
use App\Models\LumoraConnection;
use App\Services\Lumora\LumoraContactGate;
use App\Services\Lumora\LumoraEvents;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * يستقبل أحداث لامورا (Webhooks) لربط واحد، ويرد خلال ثوانٍ.
 *
 * لامورا تعيد الإرسال مع 429 و408 و409 و425 و5xx، وتتوقف مع بقية 4xx.
 * فالرفض النهائي (ربط غير موجود، توقيع خاطئ) يُرد بـ 4xx، والقبول بـ 200.
 */
class LumoraWebhookController extends Controller
{
    public function receive(Request $request, string $uuid): Response
    {
        $connection = LumoraConnection::where('uuid', $uuid)->first();

        if ($connection === null || !LumoraContactGate::moduleEnabled((int) $connection->organization_id)) {
            return response('', 410);
        }
        if (!filled($connection->webhook_secret)) {
            return response('', 401);
        }

        $raw = $request->getContent();
        if (strlen($raw) > LumoraEvents::MAX_BYTES) {
            return response('', 413);
        }
        if (!LumoraEvents::signed($request, $connection->webhook_secret, $raw)) {
            return response('', 401);
        }

        $event = json_decode($raw, true);
        if (!is_array($event) || ($event['event_id'] ?? null) !== $request->header('Lumora-Event-Id')) {
            return response('', 400);
        }

        LumoraConnection::whereKey($connection->id)->update(['webhook_received_at' => now()]);

        // فرع لم يختره التاجر: مقبول ومتجاهل، فلا تعيده لامورا.
        if (!in_array($event['branch_id'] ?? null, array_column($connection->branches, 'id'), true)) {
            return response('', 200);
        }

        $id = LumoraEvents::store($connection, $event);
        if ($id !== null) {
            ProcessLumoraEvent::dispatch($id)->onQueue('default')->afterCommit();
        }

        return response('', 200);
    }
}

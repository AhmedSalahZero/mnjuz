<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessSallaEvent;
use App\Services\Salla\SallaEvents;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** يستقبل أحداث كل متاجر سلة ويرد فوراً. سلة تعيد ما لم يُرد بـ 2xx ثلاث مرات. */
class SallaWebhookController extends Controller
{
    public function receive(Request $request): Response
    {
        if (!SallaEvents::authentic($request)) {
            return response('', 401);
        }

        $raw = $request->getContent();
        if (strlen($raw) > SallaEvents::MAX_BYTES) {
            return response('', 413);
        }

        $event = json_decode($raw, true);
        if (!is_array($event) || !is_string($event['event'] ?? null) || !is_numeric($event['merchant'] ?? null)) {
            return response('', 400);
        }

        $id = SallaEvents::store($event, $raw);
        if ($id !== null) {
            ProcessSallaEvent::dispatch($id)->onQueue('default')->afterCommit();
        }

        return response('', 200);
    }
}

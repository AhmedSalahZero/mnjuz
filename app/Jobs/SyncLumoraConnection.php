<?php

namespace App\Jobs;

use App\Models\LumoraConnection;
use App\Services\Lumora\LumoraSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/** أول نسخة بعد الربط أو تغيير الفروع، دون انتظار الجولة المجدولة. */
class SyncLumoraConnection implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 600;
    public $uniqueFor = 900;

    public function __construct(public int $connectionId)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(LumoraSync $sync): void
    {
        $connection = LumoraConnection::find($this->connectionId);
        if ($connection === null) {
            return;
        }

        try {
            $sync->run($connection);
        } catch (\Throwable $e) {
            // الجولة المجدولة تكمل من حيث توقفت.
            Log::warning('Lumora first sync stopped', ['connection_id' => $connection->id, 'error' => class_basename($e) . ': ' . $e->getMessage()]);
        }
    }
}

<?php

namespace App\Jobs;

use App\Services\Lumora\LumoraAutomations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** يرسل تشغيلاً واحداً لقاعدة لامورا. لا إعادة: الحجز الذري يمنع التكرار. */
class SendLumoraAutomationRun implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 60;

    public function __construct(public int $runId)
    {
    }

    public function handle(): void
    {
        app(LumoraAutomations::class)->send($this->runId);
    }
}

<?php

namespace App\Jobs;

use App\Services\Salla\SallaAutomations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** يرسل رسالة واحدة لقاعدة سلة. الإعادة من الجدول لا من الطابور. */
class SendSallaAutomationRun implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    /** قراءة الطلب وتجديد الرمز ثم Meta. */
    public $timeout = 120;

    public function __construct(public int $runId)
    {
    }

    public function handle(): void
    {
        app(SallaAutomations::class)->send($this->runId);
    }
}

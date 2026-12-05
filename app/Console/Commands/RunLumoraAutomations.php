<?php

namespace App\Console\Commands;

use App\Services\Lumora\LumoraAutomations;
use Illuminate\Console\Command;

/** كل دقيقة: تشغيلات قواعد لامورا التي حان موعدها. */
class RunLumoraAutomations extends Command
{
    protected $signature = 'lumora:automations';

    protected $description = 'Send the Lumora rule messages that are due';

    public function handle(): int
    {
        $count = LumoraAutomations::dispatchDue();
        if ($count > 0) {
            $this->info("Dispatched {$count} Lumora rule messages.");
        }

        return self::SUCCESS;
    }
}

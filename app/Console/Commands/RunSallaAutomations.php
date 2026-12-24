<?php

namespace App\Console\Commands;

use App\Services\Salla\SallaAutomations;
use Illuminate\Console\Command;

/** كل دقيقة: رسائل قواعد سلة التي حان موعدها. */
class RunSallaAutomations extends Command
{
    protected $signature = 'salla:automations';

    protected $description = 'Send the Salla rule messages that are due';

    public function handle(): int
    {
        $count = SallaAutomations::dispatchDue();
        if ($count > 0) {
            $this->info("Dispatched {$count} Salla rule messages.");
        }

        return self::SUCCESS;
    }
}

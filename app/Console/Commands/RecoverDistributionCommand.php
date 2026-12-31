<?php

namespace App\Console\Commands;

use App\Support\DistributionScheduler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('distribution:recover')]
#[Description('Release expired distribution claims and refill idle group slots')]
class RecoverDistributionCommand extends Command
{
    public function handle(): int
    {
        $queued = 0;

        foreach (DistributionScheduler::all() as $scheduler) {
            $queued += $scheduler->recover();
        }

        $this->info('Queued '.$queued.' distribution job'.($queued === 1 ? '' : 's').'.');

        return self::SUCCESS;
    }
}

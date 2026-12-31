<?php

namespace App\Console\Commands;

use App\Support\CoalescedBroadcasts;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('broadcasts:recover')]
#[Description('Requeue realtime updates left behind by stopped broadcast workers')]
class RecoverBroadcastsCommand extends Command
{
    public function handle(): int
    {
        $recovered = CoalescedBroadcasts::recoverAbandoned();
        $this->info('Recovered '.$recovered.' broadcast channel'.($recovered === 1 ? '' : 's').'.');

        return self::SUCCESS;
    }
}

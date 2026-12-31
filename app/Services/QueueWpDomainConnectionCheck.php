<?php

namespace App\Services;

use App\Jobs\CheckWpDomainConnection;
use App\Models\WpDomain;
use App\Support\CoalesceWpDomainConnectionUpdates;

class QueueWpDomainConnectionCheck
{
    public function handle(WpDomain $domain): void
    {
        $domain->forceFill([
            'last_checked_at' => null,
            'check_started_at' => null,
            'next_attempt_at' => null,
            'check_generation' => (int) $domain->check_generation + 1,
        ])->refreshConnectionStatus()->save();

        app(CoalesceWpDomainConnectionUpdates::class)->push($domain);

        CheckWpDomainConnection::dispatch($domain->id, (int) $domain->check_generation)->afterCommit();
    }
}

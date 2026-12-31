<?php

namespace App\Services;

use App\Jobs\CheckDomainConnection;
use App\Models\Domain;
use App\Support\CoalesceDomainConnectionUpdates;

class QueueDomainConnectionCheck
{
    public function handle(Domain $domain): void
    {
        $domain->forceFill([
            'last_checked_at' => null,
            'check_started_at' => null,
            'next_attempt_at' => null,
            'check_generation' => (int) $domain->check_generation + 1,
        ])->refreshConnectionStatus()->save();

        app(CoalesceDomainConnectionUpdates::class)->push($domain);

        CheckDomainConnection::dispatch($domain->id, (int) $domain->check_generation)->afterCommit();
    }
}

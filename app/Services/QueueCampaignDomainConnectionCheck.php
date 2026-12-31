<?php

namespace App\Services;

use App\Jobs\CheckCampaignDomainConnection;
use App\Models\CampaignDomain;
use App\Support\CoalesceCampaignDomainConnectionUpdates;

class QueueCampaignDomainConnectionCheck
{
    public function handle(CampaignDomain $domain): void
    {
        $domain->forceFill([
            'last_checked_at' => null,
            'check_started_at' => null,
            'next_attempt_at' => null,
            'check_generation' => (int) $domain->check_generation + 1,
        ])->refreshConnectionStatus()->save();

        app(CoalesceCampaignDomainConnectionUpdates::class)->push($domain);

        CheckCampaignDomainConnection::dispatch($domain->id, (int) $domain->check_generation)->afterCommit();
    }
}

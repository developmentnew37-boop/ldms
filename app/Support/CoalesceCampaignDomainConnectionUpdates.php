<?php

namespace App\Support;

use App\Jobs\FlushCampaignDomainConnectionBroadcasts;
use App\Models\CampaignDomain;

class CoalesceCampaignDomainConnectionUpdates extends CoalescedSnapshotBroadcasts
{
    public function push(CampaignDomain $domain): void
    {
        $this->pushSnapshot((int) $domain->user_id, function (bool $includeOwner) use ($domain): array {
            $domain->loadMissing(['category:id,name', 'group:id,name', 'user:id,name']);

            return PresentCampaignDomainConnection::from($domain, includeOwner: $includeOwner);
        });
    }

    protected function prefix(): string
    {
        return 'campaign-domain-ws';
    }

    protected function flushJob(): string
    {
        return FlushCampaignDomainConnectionBroadcasts::class;
    }
}

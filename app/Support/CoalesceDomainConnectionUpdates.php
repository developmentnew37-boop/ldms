<?php

namespace App\Support;

use App\Jobs\FlushDomainConnectionBroadcasts;
use App\Models\Domain;

class CoalesceDomainConnectionUpdates extends CoalescedSnapshotBroadcasts
{
    public function push(Domain $domain): void
    {
        $this->pushSnapshot((int) $domain->user_id, function (bool $includeOwner) use ($domain): array {
            $domain->loadMissing(['category:id,name', 'group:id,name', 'user:id,name']);

            return PresentDomainConnection::from($domain, includeOwner: $includeOwner);
        });
    }

    protected function prefix(): string
    {
        return 'domain-ws';
    }

    protected function flushJob(): string
    {
        return FlushDomainConnectionBroadcasts::class;
    }
}

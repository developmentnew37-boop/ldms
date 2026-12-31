<?php

namespace App\Support;

use App\Jobs\FlushWpDomainConnectionBroadcasts;
use App\Models\WpDomain;

class CoalesceWpDomainConnectionUpdates extends CoalescedSnapshotBroadcasts
{
    public function push(WpDomain $domain): void
    {
        $this->pushSnapshot((int) $domain->user_id, function (bool $includeOwner) use ($domain): array {
            $domain->loadMissing(['category:id,name', 'group:id,name', 'user:id,name']);

            return PresentWpDomainConnection::from($domain, includeOwner: $includeOwner);
        });
    }

    protected function prefix(): string
    {
        return 'wp-domain-ws';
    }

    protected function flushJob(): string
    {
        return FlushWpDomainConnectionBroadcasts::class;
    }
}

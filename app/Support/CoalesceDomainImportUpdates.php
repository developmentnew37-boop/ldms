<?php

namespace App\Support;

use App\Jobs\FlushDomainImportBroadcasts;
use App\Models\Import;

class CoalesceDomainImportUpdates extends CoalescedIdBroadcasts
{
    public function push(int $importId): void
    {
        $this->pushId($importId);
    }

    protected function model(): string
    {
        return Import::class;
    }

    protected function prefix(): string
    {
        return 'import-ws';
    }

    protected function flushJob(): string
    {
        return FlushDomainImportBroadcasts::class;
    }
}

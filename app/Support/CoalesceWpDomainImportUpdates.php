<?php

namespace App\Support;

use App\Jobs\FlushWpDomainImportBroadcasts;
use App\Models\WpImport;

class CoalesceWpDomainImportUpdates extends CoalescedIdBroadcasts
{
    public function push(int $importId): void
    {
        $this->pushId($importId);
    }

    protected function model(): string
    {
        return WpImport::class;
    }

    protected function prefix(): string
    {
        return 'wp-import-ws';
    }

    protected function flushJob(): string
    {
        return FlushWpDomainImportBroadcasts::class;
    }
}

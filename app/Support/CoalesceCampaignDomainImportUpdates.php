<?php

namespace App\Support;

use App\Jobs\FlushCampaignDomainImportBroadcasts;
use App\Models\CampaignImport;

class CoalesceCampaignDomainImportUpdates extends CoalescedIdBroadcasts
{
    public function push(int $importId): void
    {
        $this->pushId($importId);
    }

    protected function model(): string
    {
        return CampaignImport::class;
    }

    protected function prefix(): string
    {
        return 'campaign-import-ws';
    }

    protected function flushJob(): string
    {
        return FlushCampaignDomainImportBroadcasts::class;
    }
}

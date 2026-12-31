<?php

namespace App\Support;

use App\Jobs\FlushCampaignProgressBroadcasts;
use App\Models\Campaign;

class CoalesceCampaignProgressUpdates extends CoalescedIdBroadcasts
{
    public function push(int $campaignId): void
    {
        $this->pushId($campaignId);
    }

    protected function model(): string
    {
        return Campaign::class;
    }

    protected function prefix(): string
    {
        return 'campaign-ws';
    }

    protected function flushJob(): string
    {
        return FlushCampaignProgressBroadcasts::class;
    }
}

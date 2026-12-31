<?php

namespace App\Support;

use App\Jobs\FlushCampaignRemoteDeleteBroadcasts;
use App\Models\Campaign;

/**
 * Debounces wipe/link-op UI updates into FlushCampaignRemoteDeleteBroadcasts (~1s).
 * Controllers and jobs call push() after mutating deletion rows.
 */
class CoalesceCampaignRemoteDeleteUpdates extends CoalescedDeletionBroadcasts
{
    public function push(int $campaignId, ?int $domainId = null): void
    {
        $this->pushLiving($campaignId, $domainId);
    }

    public function pushRemoved(int $campaignId, int $userId): void
    {
        $this->pushRemovedId($campaignId, $userId);
    }

    protected function model(): string
    {
        return Campaign::class;
    }

    protected function prefix(): string
    {
        return 'campaign-rd-ws';
    }

    protected function flushJob(): string
    {
        return FlushCampaignRemoteDeleteBroadcasts::class;
    }
}

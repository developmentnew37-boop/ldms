<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Support\DistributionScheduler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fans out DistributeCampaignToSite jobs for manually reopened failed sites.
 */
class DispatchFailedCampaignSiteRetries implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /**
     * @param  list<int>  $siteIds
     */
    public function __construct(public int $campaignId, public array $siteIds)
    {
        $this->onQueue((string) config('campaign_distribution.queue', 'campaign-distribution'));
    }

    public function handle(): void
    {
        $campaign = Campaign::query()->find($this->campaignId);

        if ($campaign === null || $campaign->isPaused()) {
            return;
        }

        DistributionScheduler::forCampaigns()->fillForParent($this->campaignId);
    }
}

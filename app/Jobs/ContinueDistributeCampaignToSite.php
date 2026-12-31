<?php

namespace App\Jobs;

use App\Support\DistributionScheduler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ContinueDistributeCampaignToSite implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public int $campaignId, public int $siteId)
    {
        $this->onQueue((string) config('campaign_distribution.queue', 'campaign-distribution'));
    }

    public function handle(): void
    {
        DistributionScheduler::forCampaigns()->wake($this->campaignId, $this->siteId);
    }
}

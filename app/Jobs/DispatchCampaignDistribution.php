<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Support\DistributionScheduler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DispatchCampaignDistribution implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $campaignId)
    {
        $this->onQueue((string) config('campaign_distribution.queue', 'campaign-distribution'));
    }

    public function handle(): void
    {
        $campaign = Campaign::query()->find($this->campaignId);

        if ($campaign === null || $campaign->isPaused()) {
            return;
        }

        if ($campaign->started_at === null) {
            $campaign->forceFill(['started_at' => now()])->save();
        }

        DistributionScheduler::forCampaigns()->fillForParent($this->campaignId);
    }
}

<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Delayed bridge so UpdateCampaignLinkOnSite exits successfully instead of
 * release()-burning Laravel tries (soft retry, host pressure, run-budget continue).
 *
 * Not ShouldBeUnique: must enqueue while the unique update job still holds its lock.
 */
class ContinueUpdateCampaignLinkOnSite implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public int $campaignId, public int $domainId)
    {
        $this->onQueue((string) config('campaign_deletion.queue', 'campaign-deletion'));
    }

    public function handle(): void
    {
        UpdateCampaignLinkOnSite::dispatch($this->campaignId, $this->domainId);
    }
}

<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Delayed bridge so RemoveCampaignLinksFromSite exits successfully instead of
 * release()-burning Laravel tries (soft retry, host pressure, run-budget continue).
 *
 * Not ShouldBeUnique: must enqueue while the unique remove job still holds its lock.
 */
class ContinueRemoveCampaignLinksFromSite implements ShouldQueue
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
        RemoveCampaignLinksFromSite::dispatch($this->campaignId, $this->domainId);
    }
}

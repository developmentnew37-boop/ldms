<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Delayed bridge so DeleteCampaignFromSite exits successfully instead of
 * release()-burning Laravel tries (soft retry, host pressure).
 *
 * Not ShouldBeUnique: must enqueue while the unique wipe job still holds its lock.
 */
class ContinueDeleteCampaignFromSite implements ShouldQueue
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
        DeleteCampaignFromSite::dispatch($this->campaignId, $this->domainId);
    }
}

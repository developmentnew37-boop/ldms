<?php

namespace App\Jobs;

use App\Events\CampaignDomainConnectionsUpdated;
use App\Support\CoalesceCampaignDomainConnectionUpdates;
use App\Support\CoalescedBroadcasts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FlushCampaignDomainConnectionBroadcasts implements ShouldQueue
{
    use Queueable;

    /**
     * Delivery failures are retried by the coalescer; the spare attempt only lets
     * a redelivered job from a killed worker exit cleanly.
     */
    public int $tries = 2;

    public int $timeout = CoalescedBroadcasts::JOB_TIMEOUT_SECONDS;

    public function __construct(public ?int $userId)
    {
        $this->onQueue('campaign-broadcasts');
    }

    public function handle(CoalesceCampaignDomainConnectionUpdates $coalesce): void
    {
        $coalesce->flush(
            $this->userId,
            $this->job,
            fn (array $entries): array => array_values($entries),
            fn (array $chunk): CampaignDomainConnectionsUpdated => new CampaignDomainConnectionsUpdated($this->userId, $chunk),
        );
    }
}

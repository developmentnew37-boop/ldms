<?php

namespace App\Jobs;

use App\Events\WpDomainConnectionsUpdated;
use App\Support\CoalescedBroadcasts;
use App\Support\CoalesceWpDomainConnectionUpdates;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FlushWpDomainConnectionBroadcasts implements ShouldQueue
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
        $this->onQueue('wp-broadcasts');
    }

    public function handle(CoalesceWpDomainConnectionUpdates $coalesce): void
    {
        $coalesce->flush(
            $this->userId,
            $this->job,
            fn (array $entries): array => array_values($entries),
            fn (array $chunk): WpDomainConnectionsUpdated => new WpDomainConnectionsUpdated($this->userId, $chunk),
        );
    }
}

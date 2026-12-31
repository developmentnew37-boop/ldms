<?php

namespace App\Jobs;

use App\Support\DistributionScheduler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Delayed bridge so DistributeWpBatchToDomain can exit successfully instead of
 * release()-burning Laravel tries (run-budget continue, soft retry).
 *
 * Not ShouldBeUnique: must enqueue while the unique distribute job still holds its lock.
 */
class ContinueDistributeWpBatchToDomain implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public int $batchId, public int $domainId)
    {
        $this->onQueue((string) config('wp_distribution.queue', 'wp-distribution'));
    }

    public function handle(): void
    {
        DistributionScheduler::forWpBatches()->wake($this->batchId, $this->domainId);
    }
}

<?php

namespace App\Jobs;

use App\Models\WpBatch;
use App\Support\DistributionScheduler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fans out DistributeWpBatchToDomain jobs for manually reopened failed domains.
 */
class DispatchFailedWpBatchDomainRetries implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /**
     * @param  list<int>  $domainIds
     */
    public function __construct(public int $batchId, public array $domainIds)
    {
        $this->onQueue((string) config('wp_distribution.queue', 'wp-distribution'));
    }

    public function handle(): void
    {
        $batch = WpBatch::query()->find($this->batchId);

        if ($batch === null || $batch->isPaused()) {
            return;
        }

        DistributionScheduler::forWpBatches()->fillForParent($this->batchId);
    }
}

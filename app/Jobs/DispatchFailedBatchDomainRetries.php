<?php

namespace App\Jobs;

use App\Models\Batch;
use App\Support\DistributionScheduler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fans out DistributeBatchToDomain jobs for manually reopened failed domains.
 */
class DispatchFailedBatchDomainRetries implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /**
     * @param  list<int>  $domainIds
     */
    public function __construct(public int $batchId, public array $domainIds)
    {
        $this->onQueue('batch-distribution');
    }

    public function handle(): void
    {
        $batch = Batch::query()->find($this->batchId);

        if ($batch === null || $batch->isPaused()) {
            return;
        }

        DistributionScheduler::forBatches()->fillForParent($this->batchId);
    }
}

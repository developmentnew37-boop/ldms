<?php

namespace App\Jobs;

use App\Models\Batch;
use App\Support\DistributionScheduler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fan-out entrypoint: one lightweight job per batch create so the HTTP
 * request does not enqueue thousands of domain jobs inline.
 */
/**
 * Lightweight fan-out after create/resume: dispatches DistributeBatchToDomain per domain.
 */
class DispatchBatchDistribution implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $batchId)
    {
        $this->onQueue('batch-distribution');
    }

    public function handle(): void
    {
        $batch = Batch::query()->find($this->batchId);

        if ($batch === null || $batch->isPaused()) {
            return;
        }

        if ($batch->started_at === null) {
            $batch->forceFill(['started_at' => now()])->save();
        }

        DistributionScheduler::forBatches()->fillForParent($this->batchId);
    }
}

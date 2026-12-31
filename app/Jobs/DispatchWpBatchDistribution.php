<?php

namespace App\Jobs;

use App\Models\WpBatch;
use App\Support\DistributionScheduler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fan-out entrypoint: one lightweight job per WP batch create so the HTTP
 * request does not enqueue thousands of domain jobs inline.
 */
class DispatchWpBatchDistribution implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $batchId)
    {
        $this->onQueue((string) config('wp_distribution.queue', 'wp-distribution'));
    }

    public function handle(): void
    {
        $batch = WpBatch::query()->find($this->batchId);

        if ($batch === null || $batch->isPaused()) {
            return;
        }

        if ($batch->started_at === null) {
            $batch->forceFill(['started_at' => now()])->save();
        }

        DistributionScheduler::forWpBatches()->fillForParent($this->batchId);
    }
}

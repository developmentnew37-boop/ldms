<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Delayed bridge so DeleteBatchFromDomain exits successfully instead of
 * release()-burning Laravel tries (soft retry, host pressure).
 *
 * Not ShouldBeUnique: must enqueue while the unique wipe job still holds its lock.
 */
class ContinueDeleteBatchFromDomain implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public int $batchId, public int $domainId)
    {
        $this->onQueue((string) config('batch_deletion.queue', 'batch-deletion'));
    }

    public function handle(): void
    {
        DeleteBatchFromDomain::dispatch($this->batchId, $this->domainId);
    }
}

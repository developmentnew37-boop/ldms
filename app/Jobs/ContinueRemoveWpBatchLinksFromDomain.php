<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Delayed bridge so RemoveWpBatchLinksFromDomain exits successfully instead of
 * release()-burning Laravel tries (soft retry, host pressure, run-budget continue).
 *
 * Not ShouldBeUnique: must enqueue while the unique remove job still holds its lock.
 */
class ContinueRemoveWpBatchLinksFromDomain implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public int $batchId, public int $domainId)
    {
        $this->onQueue((string) config('wp_deletion.queue', 'wp-deletion'));
    }

    public function handle(): void
    {
        RemoveWpBatchLinksFromDomain::dispatch($this->batchId, $this->domainId);
    }
}

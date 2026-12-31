<?php

namespace App\Support;

use App\Jobs\FlushWpBatchRemoteDeleteBroadcasts;
use App\Models\WpBatch;

/**
 * Debounces wipe/link-op UI updates into FlushWpBatchRemoteDeleteBroadcasts (~1s).
 * Controllers and jobs call push() after mutating deletion rows.
 */
class CoalesceWpBatchRemoteDeleteUpdates extends CoalescedDeletionBroadcasts
{
    public function push(int $batchId, ?int $domainId = null): void
    {
        $this->pushLiving($batchId, $domainId);
    }

    public function pushRemoved(int $batchId, int $userId): void
    {
        $this->pushRemovedId($batchId, $userId);
    }

    protected function model(): string
    {
        return WpBatch::class;
    }

    protected function prefix(): string
    {
        return 'wp-batch-rd-ws';
    }

    protected function flushJob(): string
    {
        return FlushWpBatchRemoteDeleteBroadcasts::class;
    }
}

<?php

namespace App\Support;

use App\Jobs\FlushBatchRemoteDeleteBroadcasts;
use App\Models\Batch;

/**
 * Debounces wipe/link-op UI updates into FlushBatchRemoteDeleteBroadcasts (~1s).
 * Controllers and jobs call push() after mutating deletion rows.
 */
class CoalesceBatchRemoteDeleteUpdates extends CoalescedDeletionBroadcasts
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
        return Batch::class;
    }

    protected function prefix(): string
    {
        return 'batch-rd-ws';
    }

    protected function flushJob(): string
    {
        return FlushBatchRemoteDeleteBroadcasts::class;
    }
}

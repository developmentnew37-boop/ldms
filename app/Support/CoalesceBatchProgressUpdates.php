<?php

namespace App\Support;

use App\Jobs\FlushBatchProgressBroadcasts;
use App\Models\Batch;

class CoalesceBatchProgressUpdates extends CoalescedIdBroadcasts
{
    public function push(int $batchId): void
    {
        $this->pushId($batchId);
    }

    protected function model(): string
    {
        return Batch::class;
    }

    protected function prefix(): string
    {
        return 'batch-ws';
    }

    protected function flushJob(): string
    {
        return FlushBatchProgressBroadcasts::class;
    }
}

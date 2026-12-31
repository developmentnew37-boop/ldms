<?php

namespace App\Support;

use App\Jobs\FlushWpBatchProgressBroadcasts;
use App\Models\WpBatch;

class CoalesceWpBatchProgressUpdates extends CoalescedIdBroadcasts
{
    public function push(int $batchId): void
    {
        $this->pushId($batchId);
    }

    protected function model(): string
    {
        return WpBatch::class;
    }

    protected function prefix(): string
    {
        return 'wp-batch-ws';
    }

    protected function flushJob(): string
    {
        return FlushWpBatchProgressBroadcasts::class;
    }
}

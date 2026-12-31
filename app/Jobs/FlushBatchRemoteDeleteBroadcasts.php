<?php

namespace App\Jobs;

use App\Events\BatchRemoteDeleteUpdated;
use App\Models\Batch;
use App\Support\CoalesceBatchRemoteDeleteUpdates;
use App\Support\CoalescedBroadcasts;
use App\Support\CoalescedDeletionBroadcasts;
use App\Support\PresentBatchRemoteDelete;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FlushBatchRemoteDeleteBroadcasts implements ShouldQueue
{
    use Queueable;

    /**
     * Delivery failures are retried by the coalescer; the spare attempt only lets
     * a redelivered job from a killed worker exit cleanly.
     */
    public int $tries = 2;

    public int $timeout = CoalescedBroadcasts::JOB_TIMEOUT_SECONDS;

    public function __construct(public ?int $userId)
    {
        $this->onQueue('broadcasts');
    }

    public function handle(CoalesceBatchRemoteDeleteUpdates $coalesce): void
    {
        $coalesce->flush(
            $this->userId,
            $this->job,
            function (array $entries): array {
                $buffers = CoalescedDeletionBroadcasts::unpack($entries);
                $payload = array_map(fn (int $id): array => PresentBatchRemoteDelete::removed($id), $buffers['removed']);

                if ($buffers['living'] === []) {
                    return $payload;
                }

                $query = Batch::query()
                    ->whereKey($buffers['living'])
                    ->with('user:id,name');

                if ($this->userId !== null) {
                    $query->where('user_id', $this->userId);
                }

                $found = $query->get()->keyBy('id');

                foreach ($buffers['living'] as $id) {
                    $batch = $found->get($id);
                    $payload[] = $batch === null
                        ? PresentBatchRemoteDelete::removed($id)
                        : PresentBatchRemoteDelete::broadcastFrom($batch, $this->userId === null, $buffers['dirtyDomains'][$id] ?? []);
                }

                return $payload;
            },
            fn (array $chunk): BatchRemoteDeleteUpdated => new BatchRemoteDeleteUpdated($this->userId, $chunk),
        );
    }
}

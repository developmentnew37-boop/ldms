<?php

namespace App\Jobs;

use App\Events\BatchProgressUpdated;
use App\Models\Batch;
use App\Support\CoalesceBatchProgressUpdates;
use App\Support\CoalescedBroadcasts;
use App\Support\PresentBatchProgress;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FlushBatchProgressBroadcasts implements ShouldQueue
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

    public function handle(CoalesceBatchProgressUpdates $coalesce): void
    {
        $coalesce->flush(
            $this->userId,
            $this->job,
            function (array $entries): array {
                $query = Batch::query()
                    ->whereKey(array_keys($entries))
                    ->with('user:id,name');

                if ($this->userId !== null) {
                    $query->where('user_id', $this->userId);
                }

                return $query->get()
                    ->map(fn (Batch $batch): array => PresentBatchProgress::from($batch, $this->userId === null))
                    ->values()
                    ->all();
            },
            fn (array $chunk): BatchProgressUpdated => new BatchProgressUpdated($this->userId, $chunk),
        );
    }
}

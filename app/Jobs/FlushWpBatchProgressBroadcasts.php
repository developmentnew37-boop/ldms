<?php

namespace App\Jobs;

use App\Events\WpBatchProgressUpdated;
use App\Models\WpBatch;
use App\Support\CoalescedBroadcasts;
use App\Support\CoalesceWpBatchProgressUpdates;
use App\Support\PresentWpBatchProgress;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FlushWpBatchProgressBroadcasts implements ShouldQueue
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
        $this->onQueue('wp-broadcasts');
    }

    public function handle(CoalesceWpBatchProgressUpdates $coalesce): void
    {
        $coalesce->flush(
            $this->userId,
            $this->job,
            function (array $entries): array {
                $query = WpBatch::query()
                    ->whereKey(array_keys($entries))
                    ->with('user:id,name');

                if ($this->userId !== null) {
                    $query->where('user_id', $this->userId);
                }

                return $query->get()
                    ->map(fn (WpBatch $batch): array => PresentWpBatchProgress::from($batch, $this->userId === null))
                    ->values()
                    ->all();
            },
            fn (array $chunk): WpBatchProgressUpdated => new WpBatchProgressUpdated($this->userId, $chunk),
        );
    }
}

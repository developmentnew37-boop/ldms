<?php

namespace App\Jobs;

use App\Events\WpDomainImportsUpdated;
use App\Models\WpImport;
use App\Support\CoalescedBroadcasts;
use App\Support\CoalesceWpDomainImportUpdates;
use App\Support\PresentWpDomainImport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FlushWpDomainImportBroadcasts implements ShouldQueue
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

    public function handle(CoalesceWpDomainImportUpdates $coalesce): void
    {
        $coalesce->flush(
            $this->userId,
            $this->job,
            function (array $entries): array {
                $query = WpImport::query()
                    ->whereKey(array_keys($entries))
                    ->with('user:id,name');

                if ($this->userId !== null) {
                    $query->where('user_id', $this->userId);
                }

                return $query->get()
                    ->map(fn (WpImport $import): array => PresentWpDomainImport::from($import, $this->userId === null))
                    ->values()
                    ->all();
            },
            fn (array $chunk): WpDomainImportsUpdated => new WpDomainImportsUpdated($this->userId, $chunk),
        );
    }
}

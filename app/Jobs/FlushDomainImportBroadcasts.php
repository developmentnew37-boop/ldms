<?php

namespace App\Jobs;

use App\Events\DomainImportsUpdated;
use App\Models\Import;
use App\Support\CoalescedBroadcasts;
use App\Support\CoalesceDomainImportUpdates;
use App\Support\PresentDomainImport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FlushDomainImportBroadcasts implements ShouldQueue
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

    public function handle(CoalesceDomainImportUpdates $coalesce): void
    {
        $coalesce->flush(
            $this->userId,
            $this->job,
            function (array $entries): array {
                $query = Import::query()
                    ->whereKey(array_keys($entries))
                    ->with('user:id,name');

                if ($this->userId !== null) {
                    $query->where('user_id', $this->userId);
                }

                return $query->get()
                    ->map(fn (Import $import): array => PresentDomainImport::from($import, $this->userId === null))
                    ->values()
                    ->all();
            },
            fn (array $chunk): DomainImportsUpdated => new DomainImportsUpdated($this->userId, $chunk),
        );
    }
}

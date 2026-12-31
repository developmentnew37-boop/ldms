<?php

namespace App\Jobs;

use App\Events\CampaignDomainImportsUpdated;
use App\Models\CampaignImport;
use App\Support\CoalesceCampaignDomainImportUpdates;
use App\Support\CoalescedBroadcasts;
use App\Support\PresentCampaignDomainImport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FlushCampaignDomainImportBroadcasts implements ShouldQueue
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
        $this->onQueue('campaign-broadcasts');
    }

    public function handle(CoalesceCampaignDomainImportUpdates $coalesce): void
    {
        $coalesce->flush(
            $this->userId,
            $this->job,
            function (array $entries): array {
                $query = CampaignImport::query()
                    ->whereKey(array_keys($entries))
                    ->with('user:id,name');

                if ($this->userId !== null) {
                    $query->where('user_id', $this->userId);
                }

                return $query->get()
                    ->map(fn (CampaignImport $import): array => PresentCampaignDomainImport::from($import, $this->userId === null))
                    ->values()
                    ->all();
            },
            fn (array $chunk): CampaignDomainImportsUpdated => new CampaignDomainImportsUpdated($this->userId, $chunk),
        );
    }
}

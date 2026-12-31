<?php

namespace App\Jobs;

use App\Events\CampaignProgressUpdated;
use App\Models\Campaign;
use App\Support\CoalesceCampaignProgressUpdates;
use App\Support\CoalescedBroadcasts;
use App\Support\PresentCampaignProgress;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FlushCampaignProgressBroadcasts implements ShouldQueue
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

    public function handle(CoalesceCampaignProgressUpdates $coalesce): void
    {
        $coalesce->flush(
            $this->userId,
            $this->job,
            function (array $entries): array {
                $query = Campaign::query()
                    ->whereKey(array_keys($entries))
                    ->with('user:id,name');

                if ($this->userId !== null) {
                    $query->where('user_id', $this->userId);
                }

                return $query->get()
                    ->map(fn (Campaign $campaign): array => PresentCampaignProgress::from($campaign, $this->userId === null))
                    ->values()
                    ->all();
            },
            fn (array $chunk): CampaignProgressUpdated => new CampaignProgressUpdated($this->userId, $chunk),
        );
    }
}

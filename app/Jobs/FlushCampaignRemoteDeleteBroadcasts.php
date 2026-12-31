<?php

namespace App\Jobs;

use App\Events\CampaignRemoteDeleteUpdated;
use App\Models\Campaign;
use App\Support\CoalesceCampaignRemoteDeleteUpdates;
use App\Support\CoalescedBroadcasts;
use App\Support\CoalescedDeletionBroadcasts;
use App\Support\PresentCampaignRemoteDelete;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FlushCampaignRemoteDeleteBroadcasts implements ShouldQueue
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

    public function handle(CoalesceCampaignRemoteDeleteUpdates $coalesce): void
    {
        $coalesce->flush(
            $this->userId,
            $this->job,
            function (array $entries): array {
                $buffers = CoalescedDeletionBroadcasts::unpack($entries);
                $payload = array_map(fn (int $id): array => PresentCampaignRemoteDelete::removed($id), $buffers['removed']);

                if ($buffers['living'] === []) {
                    return $payload;
                }

                $query = Campaign::query()
                    ->whereKey($buffers['living'])
                    ->with('user:id,name');

                if ($this->userId !== null) {
                    $query->where('user_id', $this->userId);
                }

                $found = $query->get()->keyBy('id');

                foreach ($buffers['living'] as $id) {
                    $campaign = $found->get($id);
                    $payload[] = $campaign === null
                        ? PresentCampaignRemoteDelete::removed($id)
                        : PresentCampaignRemoteDelete::broadcastFrom($campaign, $this->userId === null, $buffers['dirtyDomains'][$id] ?? []);
                }

                return $payload;
            },
            fn (array $chunk): CampaignRemoteDeleteUpdated => new CampaignRemoteDeleteUpdated($this->userId, $chunk),
        );
    }
}

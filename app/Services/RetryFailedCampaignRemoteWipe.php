<?php

namespace App\Services;

use App\Jobs\DeleteCampaignFromSite;
use App\Models\Campaign;
use App\Models\CampaignSite;
use App\Support\CoalesceCampaignRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;

class RetryFailedCampaignRemoteWipe
{
    /**
     * @param  list<int>|null  $onlyDomainIds
     */
    public function handle(Campaign $campaign, ?array $onlyDomainIds = null): int
    {
        $domainIds = [];

        DB::transaction(function () use ($campaign, $onlyDomainIds, &$domainIds): void {
            /** @var Campaign|null $locked */
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->hasActiveRemoteDelete()) {
                return;
            }

            $query = CampaignSite::query()
                ->where('campaign_id', $locked->id)
                ->where('remote_delete_status', 'failed')
                ->orderBy('id')
                ->lockForUpdate();

            if ($onlyDomainIds !== null) {
                $query->whereIn('campaign_domain_id', $onlyDomainIds);
            }

            $failed = $query->get();

            if ($failed->isEmpty()) {
                return;
            }

            $locked->forceFill(['deletion_status' => 'deleting_remote'])->save();

            foreach ($failed as $site) {
                $site->forceFill([
                    'remote_delete_status' => 'pending',
                    'remote_delete_error' => null,
                    'remote_delete_attempts' => 0,
                    'next_attempt_at' => null,
                ])->save();

                $domainIds[] = (int) $site->campaign_domain_id;
            }
        });

        foreach ($domainIds as $domainId) {
            DeleteCampaignFromSite::dispatch((int) $campaign->id, $domainId);
        }

        if ($domainIds !== []) {
            app(CoalesceCampaignRemoteDeleteUpdates::class)->push((int) $campaign->id);
        }

        return count($domainIds);
    }
}

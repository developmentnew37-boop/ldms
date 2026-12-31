<?php

namespace App\Services;

use App\Jobs\RemoveCampaignLinksFromSite;
use App\Models\Campaign;
use App\Models\CampaignLinkRemoval;
use App\Support\CoalesceCampaignRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;

class RetryFailedCampaignLinkRemovals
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

            if ($locked === null || ! $locked->hasActiveLinkRemoval()) {
                return;
            }

            $query = CampaignLinkRemoval::query()
                ->where('campaign_id', $locked->id)
                ->where('status', 'failed')
                ->orderBy('id')
                ->lockForUpdate();

            if ($onlyDomainIds !== null) {
                $query->whereIn('campaign_domain_id', $onlyDomainIds);
            }

            $failed = $query->get();

            if ($failed->isEmpty()) {
                return;
            }

            foreach ($failed as $row) {
                $row->forceFill([
                    'status' => 'pending',
                    'attempts' => 0,
                    'last_error' => null,
                    'next_attempt_at' => null,
                ])->save();

                $domainIds[] = (int) $row->campaign_domain_id;
            }

            $locked->forceFill(['deletion_status' => 'removing_links'])->save();
        });

        $domainIds = array_values(array_unique($domainIds));

        foreach ($domainIds as $domainId) {
            RemoveCampaignLinksFromSite::dispatch((int) $campaign->id, $domainId);
        }

        if ($domainIds !== []) {
            app(CoalesceCampaignRemoteDeleteUpdates::class)->push((int) $campaign->id);
        }

        return count($domainIds);
    }
}

<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignSite;
use App\Support\CoalesceCampaignProgressUpdates;
use App\Support\CoalesceCampaignRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;

/**
 * Keeps batch deletion_status / total_domains / aggregates consistent after
 * domain-removal or remote-wipe row changes.
 */
class SyncCampaignDeletionWave
{
    public function __construct(private CampaignLinkAssignment $assignment) {}

    /**
     * Detach domains without a remote wipe wave (dead/suspended sites).
     *
     * @param  list<int>  $siteIds  Primary keys of `campaign_sites` rows
     * @return bool True when the campaign was deleted
     */
    public function detachDomainsLocally(int $campaignId, array $siteIds): bool
    {
        $deleted = false;
        $userId = null;
        $touched = false;

        /** @var list<int> $ids */
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $siteIds),
            fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return false;
        }

        DB::transaction(function () use ($campaignId, $ids, &$deleted, &$userId, &$touched): void {
            /** @var Campaign|null $campaign */
            $campaign = Campaign::query()->whereKey($campaignId)->lockForUpdate()->first();

            if ($campaign === null) {
                $deleted = true;

                return;
            }

            $userId = (int) $campaign->user_id;

            $this->assignment->stripSiteIds((int) $campaign->id, $ids);

            $removed = CampaignSite::query()
                ->where('campaign_id', $campaign->id)
                ->whereIn('id', $ids)
                ->delete();

            if ($removed < 1) {
                return;
            }

            $touched = true;

            $remaining = CampaignSite::query()->where('campaign_id', $campaign->id)->count();

            if ($remaining === 0) {
                $campaign->delete();
                $deleted = true;

                return;
            }

            $campaign->forceFill(['total_domains' => $remaining])->save();
            $this->recountAggregates($campaign);

            if (! CampaignSite::query()->where('campaign_id', $campaign->id)->whereNull('completed_at')->exists()) {
                Campaign::query()
                    ->whereKey($campaign->id)
                    ->whereNull('completed_at')
                    ->update(['completed_at' => now()]);
            }
        });

        if ($userId !== null && ($touched || $deleted)) {
            app(CoalesceCampaignProgressUpdates::class)->push($campaignId);

            $coalesce = app(CoalesceCampaignRemoteDeleteUpdates::class);

            if ($deleted) {
                $coalesce->pushRemoved($campaignId, $userId);
            } else {
                $coalesce->push($campaignId);
            }
        }

        return $deleted;
    }

    /**
     * @return bool True when the campaign was deleted
     */
    public function syncDomainRemoval(int $campaignId): bool
    {
        $deleted = false;
        $userId = null;
        $touched = false;

        DB::transaction(function () use ($campaignId, &$deleted, &$userId, &$touched): void {
            /** @var Campaign|null $campaign */
            $campaign = Campaign::query()->whereKey($campaignId)->lockForUpdate()->first();

            if ($campaign === null) {
                $deleted = true;

                return;
            }

            $userId = (int) $campaign->user_id;

            if (! $this->domainRemovalIsActive($campaign)) {
                return;
            }

            $touched = true;

            $remaining = CampaignSite::query()->where('campaign_id', $campaign->id)->count();

            if ($remaining === 0) {
                $campaign->delete();
                $deleted = true;

                return;
            }

            $campaign->forceFill(['total_domains' => $remaining])->save();
            $this->applyDomainRemovalStatus($campaign);
            $this->recountAggregates($campaign);
        });

        if ($userId !== null && ($touched || $deleted)) {
            $coalesce = app(CoalesceCampaignRemoteDeleteUpdates::class);

            if ($deleted) {
                $coalesce->pushRemoved($campaignId, $userId);
            } else {
                $coalesce->push($campaignId);
            }
        }

        return $deleted;
    }

    /**
     * @return bool True when the campaign was deleted
     */
    public function syncRemoteWipe(int $campaignId): bool
    {
        $deleted = false;
        $userId = null;
        $touched = false;

        DB::transaction(function () use ($campaignId, &$deleted, &$userId, &$touched): void {
            /** @var Campaign|null $campaign */
            $campaign = Campaign::query()->whereKey($campaignId)->lockForUpdate()->first();

            if ($campaign === null) {
                $deleted = true;

                return;
            }

            $userId = (int) $campaign->user_id;

            if (! $this->remoteWipeIsActive($campaign)) {
                return;
            }

            $touched = true;

            $domains = CampaignSite::query()
                ->where('campaign_id', $campaign->id)
                ->lockForUpdate()
                ->get(['id', 'remote_delete_status']);

            if ($domains->isEmpty()) {
                $campaign->delete();
                $deleted = true;

                return;
            }

            $hasIncomplete = $domains->contains(
                fn (CampaignSite $row): bool => $row->remote_delete_status !== 'succeeded',
            );

            if (! $hasIncomplete) {
                $campaign->delete();
                $deleted = true;

                return;
            }

            $hasFailed = $domains->contains(
                fn (CampaignSite $row): bool => $row->remote_delete_status === 'failed',
            );

            if ($hasFailed) {
                $campaign->forceFill(['deletion_status' => 'remote_failed'])->save();

                return;
            }

            $hasInFlight = $domains->contains(
                fn (CampaignSite $row): bool => in_array($row->remote_delete_status, ['pending', 'running'], true),
            );

            if ($hasInFlight) {
                $campaign->forceFill(['deletion_status' => 'deleting_remote'])->save();

                return;
            }

            $campaign->forceFill(['deletion_status' => 'remote_failed'])->save();
        });

        if ($userId !== null && ($touched || $deleted)) {
            $coalesce = app(CoalesceCampaignRemoteDeleteUpdates::class);

            if ($deleted) {
                $coalesce->pushRemoved($campaignId, $userId);
            } else {
                $coalesce->push($campaignId);
            }
        }

        return $deleted;
    }

    private function applyDomainRemovalStatus(Campaign $campaign): void
    {
        $hasFailed = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->where('remote_delete_status', 'failed')
            ->exists();

        if ($hasFailed) {
            $campaign->forceFill(['deletion_status' => 'removing_domains_failed'])->save();

            return;
        }

        $hasInFlight = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('remote_delete_status', ['pending', 'running'])
            ->exists();

        if ($hasInFlight) {
            $campaign->forceFill(['deletion_status' => 'removing_domains'])->save();

            return;
        }

        $campaign->forceFill($campaign->clearedDeletionWave())->save();
    }

    private function recountAggregates(Campaign $campaign): void
    {
        $domains = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->get(['completed_links', 'failed_links']);

        $success = (int) $domains->sum(fn (CampaignSite $row): int => (int) $row->completed_links);
        $failed = (int) $domains->sum(fn (CampaignSite $row): int => (int) $row->failed_links);

        $campaign->forceFill([
            'success_count' => $success,
            'failed_count' => $failed,
            'processed_count' => $success + $failed,
        ])->save();
    }

    private function domainRemovalIsActive(Campaign $campaign): bool
    {
        return in_array($campaign->deletion_status, ['removing_domains', 'removing_domains_failed'], true);
    }

    private function remoteWipeIsActive(Campaign $campaign): bool
    {
        return in_array($campaign->deletion_status, ['deleting_remote', 'remote_failed'], true);
    }
}

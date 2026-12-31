<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignLink;
use App\Models\CampaignLinkRemoval;
use App\Models\CampaignSite;
use App\Support\CoalesceCampaignRemoteDeleteUpdates;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deletes local links and keeps batch / batch-domain counters consistent after remote wipe
 * (or when no sites had successful publishes and only local cleanup is needed).
 */
class FinalizeCampaignLinkRemoval
{
    public function __construct(private CampaignLinkAssignment $assignment) {}

    /**
     * After every CampaignLinkRemoval row for the link has succeeded, delete the local link
     * and recount counters. No-ops if the removal wave is inactive or the link is already gone.
     */
    public function afterAllDomainsSucceeded(int $campaignId, int $linkId): void
    {
        $incomplete = CampaignLinkRemoval::query()
            ->where('campaign_link_id', $linkId)
            ->where('status', '!=', 'succeeded')
            ->exists();

        if ($incomplete) {
            return;
        }

        DB::transaction(function () use ($campaignId, $linkId): void {
            /** @var Campaign|null $campaign */
            $campaign = Campaign::query()->whereKey($campaignId)->lockForUpdate()->first();

            if ($campaign === null || ! $this->removalIsActive($campaign)) {
                return;
            }

            $link = CampaignLink::query()->whereKey($linkId)->lockForUpdate()->first();

            if ($link === null) {
                return;
            }

            $this->deleteLinkAndAdjustCounters($campaign, $link);
        });
    }

    /**
     * Delete selected local links without a remote wipe wave (no eligible domains).
     *
     * @param  Collection<int, CampaignLink>  $links
     * @return array{deleted: int, batch_deleted: bool}
     */
    public function deleteLinksLocally(Campaign $campaign, Collection $links): array
    {
        $deleted = 0;
        $campaignDeleted = false;

        DB::transaction(function () use ($campaign, $links, &$deleted, &$campaignDeleted): void {
            /** @var Campaign|null $locked */
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            foreach ($links as $link) {
                $lockedLink = CampaignLink::query()
                    ->whereKey($link->id)
                    ->where('campaign_id', $locked->id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedLink === null) {
                    continue;
                }

                $this->deleteLinkAndAdjustCounters($locked, $lockedLink);
                $deleted++;

                if (Campaign::query()->whereKey($locked->id)->doesntExist()) {
                    $campaignDeleted = true;

                    return;
                }

                $locked->refresh();
            }
        });

        return [
            'deleted' => $deleted,
            'batch_deleted' => $campaignDeleted,
        ];
    }

    public function syncWaveStatus(int $campaignId): void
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

            if (! $this->removalIsActive($campaign)) {
                return;
            }

            $touched = true;

            $remainingLinks = CampaignLink::query()->where('campaign_id', $campaign->id)->count();

            if ($remainingLinks === 0) {
                $campaign->delete();
                $deleted = true;

                return;
            }

            $hasFailed = CampaignLinkRemoval::query()
                ->where('campaign_id', $campaign->id)
                ->where('status', 'failed')
                ->exists();

            if ($hasFailed) {
                $campaign->forceFill(['deletion_status' => 'removing_links_failed'])->save();

                return;
            }

            $hasInFlight = CampaignLinkRemoval::query()
                ->where('campaign_id', $campaign->id)
                ->whereIn('status', ['pending', 'running'])
                ->exists();

            if ($hasInFlight) {
                $campaign->forceFill(['deletion_status' => 'removing_links'])->save();

                return;
            }

            $campaign->forceFill($campaign->clearedDeletionWave())->save();
        });

        if ($userId !== null && ($touched || $deleted)) {
            $coalesce = app(CoalesceCampaignRemoteDeleteUpdates::class);

            if ($deleted) {
                $coalesce->pushRemoved($campaignId, $userId);
            } else {
                $coalesce->push($campaignId);
            }
        }
    }

    private function deleteLinkAndAdjustCounters(Campaign $campaign, CampaignLink $link): void
    {
        $assignedSiteIds = $this->assignment->siteIdsForLink($link);

        $link->delete();

        CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('id', $assignedSiteIds === [] ? [0] : $assignedSiteIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(function (CampaignSite $site): void {
                $total = max(0, (int) $site->total_links - 1);
                $completed = (int) $site->completed_links;
                $failed = (int) $site->failed_links;

                // Keep completed_links + failed_links <= total_links (DB check).
                if ($completed > 0) {
                    $completed--;
                } elseif ($failed > 0) {
                    $failed--;
                }

                if ($completed + $failed > $total) {
                    $overflow = ($completed + $failed) - $total;
                    if ($failed >= $overflow) {
                        $failed -= $overflow;
                    } else {
                        $completed = max(0, $completed - ($overflow - $failed));
                        $failed = 0;
                    }
                }

                $site->forceFill([
                    'total_links' => $total,
                    'completed_links' => max(0, $completed),
                    'failed_links' => max(0, $failed),
                ])->save();
            });

        $remainingLinks = CampaignLink::query()->where('campaign_id', $campaign->id)->count();

        if ($remainingLinks === 0) {
            $campaign->delete();

            return;
        }

        $domains = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->get(['completed_links', 'failed_links']);

        $success = (int) $domains->sum(fn (CampaignSite $row): int => (int) $row->completed_links);
        $failed = (int) $domains->sum(fn (CampaignSite $row): int => (int) $row->failed_links);

        $campaign->forceFill([
            'total_links' => $remainingLinks,
            'success_count' => $success,
            'failed_count' => $failed,
            'processed_count' => $success + $failed,
        ])->save();
    }

    private function removalIsActive(Campaign $campaign): bool
    {
        return in_array($campaign->deletion_status, ['removing_links', 'removing_links_failed'], true);
    }
}

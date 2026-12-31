<?php

namespace App\Services;

use App\Jobs\DispatchFailedCampaignSiteRetries;
use App\Models\Campaign;
use App\Models\CampaignSite;
use App\Support\HardFailedChunks;
use Illuminate\Support\Facades\DB;

/**
 * Reopens hard-failed chunks on finished campaign sites and fans out retries.
 *
 * Hard-failed = chunk key in failed_links_chunks_data but not in chunk_results.
 * Partial-in-chunk failures (same chunk already in chunk_results) are left alone
 * to avoid duplicate remote posts.
 */
class RetryFailedCampaignSites
{
    public function __construct(private CampaignLinkAssignment $assignment) {}

    /**
     * @param  list<int>|null  $onlyDomainIds
     */
    public function handle(Campaign $campaign, ?array $onlyDomainIds = null): int
    {
        /** @var list<int> $siteIds */
        $siteIds = [];

        DB::transaction(function () use ($campaign, $onlyDomainIds, &$siteIds): void {
            /** @var Campaign|null $lockedCampaign */
            $lockedCampaign = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->first();

            if ($lockedCampaign === null) {
                return;
            }

            $query = CampaignSite::query()
                ->where('campaign_id', $lockedCampaign->id)
                ->whereNotNull('completed_at')
                ->where('failed_links', '>', 0)
                ->orderBy('id')
                ->lockForUpdate();

            if ($onlyDomainIds !== null) {
                $query->whereIn('campaign_domain_id', $onlyDomainIds);
            }

            $sites = $query->get();

            $reopenedLinks = 0;

            foreach ($sites as $site) {
                $reopened = $this->reopenHardFailedChunks($site);

                if ($reopened === 0) {
                    continue;
                }

                $reopenedLinks += $reopened;
                $siteIds[] = (int) $site->id;
            }

            if ($siteIds === []) {
                return;
            }

            $lockedCampaign->forceFill([
                'failed_count' => max(0, (int) $lockedCampaign->failed_count - $reopenedLinks),
                'processed_count' => max(0, (int) $lockedCampaign->processed_count - $reopenedLinks),
                'completed_at' => null,
            ])->save();
        });

        if ($siteIds === []) {
            return 0;
        }

        DispatchFailedCampaignSiteRetries::dispatch($campaign->id, $siteIds)->afterCommit();

        return count($siteIds);
    }

    public function retryableSiteCount(Campaign $campaign): int
    {
        if ($campaign->relationLoaded('sites')) {
            return $this->retryableSiteCountFrom($campaign->sites);
        }

        return HardFailedChunks::countRows(CampaignSite::query()->where('campaign_id', $campaign->id));
    }

    /**
     * @param  iterable<int, CampaignSite>  $sites
     */
    public function retryableSiteCountFrom(iterable $sites): int
    {
        $count = 0;

        foreach ($sites as $site) {
            if ($site->completed_at === null || (int) $site->failed_links < 1) {
                continue;
            }

            if ($this->hardFailedChunkIds($site) !== []) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return int Reopened link count for this site (0 if nothing to retry)
     */
    private function reopenHardFailedChunks(CampaignSite $site): int
    {
        $hardFailedChunkIds = $this->hardFailedChunkIds($site);

        if ($hardFailedChunkIds === []) {
            return 0;
        }

        $failedData = $site->failed_links_chunks_data ?? [];
        $reopenedLinks = 0;
        $reopenedChunks = 0;

        foreach ($hardFailedChunkIds as $chunkId) {
            $key = (string) $chunkId;
            $linkCount = $this->assignment->countLinksForSiteChunk(
                (int) $site->campaign_id,
                (int) $site->id,
                $chunkId,
            );
            unset($failedData[$key]);
            $reopenedLinks += $linkCount;
            $reopenedChunks++;
        }

        $site->forceFill([
            'failed_links_chunks_data' => $failedData === [] ? null : $failedData,
            'failed_chunks' => max(0, (int) $site->failed_chunks - $reopenedChunks),
            'failed_links' => max(0, (int) $site->failed_links - $reopenedLinks),
            'attempts' => 0,
            'last_error' => null,
            'next_attempt_at' => null,
            'completed_at' => null,
        ])->save();

        return $reopenedLinks;
    }

    /**
     * @return list<int>
     */
    private function hardFailedChunkIds(CampaignSite $site): array
    {
        $failedData = $site->failed_links_chunks_data ?? [];
        $chunkResults = $site->chunk_results ?? [];

        if (! is_array($failedData) || $failedData === []) {
            return [];
        }

        $ids = [];

        foreach (array_keys($failedData) as $key) {
            if (array_key_exists((string) $key, is_array($chunkResults) ? $chunkResults : [])) {
                continue;
            }

            if (! ctype_digit((string) $key)) {
                continue;
            }

            $ids[] = (int) $key;
        }

        sort($ids);

        return $ids;
    }
}

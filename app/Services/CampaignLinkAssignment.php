<?php

namespace App\Services;

use App\Models\CampaignLink;
use App\Models\CampaignSite;
use Illuminate\Support\Collection;

/**
 * Reads and updates frozen per-link assignment JSON on campaign_links.assigned_sites.
 */
class CampaignLinkAssignment
{
    /**
     * @return list<int>
     */
    public function siteIdsForLink(CampaignLink $link): array
    {
        $siteIds = [];

        foreach ($this->entries($link->assigned_sites) as $entry) {
            $siteIds[] = $entry['site_id'];
        }

        return $siteIds;
    }

    /**
     * @param  iterable<int, CampaignLink>  $links
     * @return list<int>
     */
    public function siteIdsForLinks(iterable $links): array
    {
        $siteIds = [];

        foreach ($links as $link) {
            foreach ($this->siteIdsForLink($link) as $siteId) {
                $siteIds[$siteId] = $siteId;
            }
        }

        return array_values($siteIds);
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<int>
     */
    public function domainIdsForSiteIds(int $campaignId, array $siteIds): array
    {
        if ($siteIds === []) {
            return [];
        }

        $sites = CampaignSite::query()
            ->where('campaign_id', $campaignId)
            ->whereIn('id', $siteIds)
            ->get(['id', 'campaign_domain_id'])
            ->keyBy('id');

        $domainIds = [];

        foreach ($siteIds as $siteId) {
            $site = $sites->get($siteId);

            if ($site !== null) {
                $domainIds[] = (int) $site->campaign_domain_id;
            }
        }

        return $domainIds;
    }

    /**
     * @param  list<int>|null  $onlyDomainIds
     * @return list<int>
     */
    public function domainIdsForLink(CampaignLink $link, ?array $onlyDomainIds = null): array
    {
        $domainIds = $this->domainIdsForSiteIds((int) $link->campaign_id, $this->siteIdsForLink($link));

        if ($onlyDomainIds === null) {
            return $domainIds;
        }

        $allowed = [];

        foreach ($onlyDomainIds as $domainId) {
            $allowed[(int) $domainId] = true;
        }

        return array_values(array_filter(
            $domainIds,
            fn (int $domainId): bool => isset($allowed[$domainId]),
        ));
    }

    /**
     * @return Collection<int, CampaignLink>
     */
    public function linksForSiteChunk(int $campaignId, int $siteId, int $chunkId): Collection
    {
        $links = CampaignLink::query()
            ->where('campaign_id', $campaignId)
            ->whereRaw('assigned_sites @> ?::jsonb', [$this->siteChunkContainment($siteId, $chunkId)])
            ->get(['id', 'keyword', 'link', 'nofollow', 'assigned_sites']);

        return $links
            ->sortBy(fn (CampaignLink $link): int => $this->positionOnSite($link, $siteId))
            ->values();
    }

    public function countLinksForSiteChunk(int $campaignId, int $siteId, int $chunkId): int
    {
        return CampaignLink::query()
            ->where('campaign_id', $campaignId)
            ->whereRaw('assigned_sites @> ?::jsonb', [$this->siteChunkContainment($siteId, $chunkId)])
            ->count();
    }

    /**
     * @param  list<int>  $siteIds
     */
    public function stripSiteIds(int $campaignId, array $siteIds): void
    {
        $remove = [];

        foreach ($siteIds as $siteId) {
            $siteId = (int) $siteId;

            if ($siteId > 0) {
                $remove[$siteId] = true;
            }
        }

        if ($remove === []) {
            return;
        }

        CampaignLink::query()
            ->where('campaign_id', $campaignId)
            ->orderBy('id')
            ->select(['id', 'assigned_sites'])
            ->chunkById(200, function ($links) use ($remove): void {
                foreach ($links as $link) {
                    $current = $this->entries($link->assigned_sites);
                    $next = [];

                    foreach ($current as $entry) {
                        if (! isset($remove[$entry['site_id']])) {
                            $next[] = $entry;
                        }
                    }

                    if (count($next) === count($current)) {
                        continue;
                    }

                    CampaignLink::query()->whereKey($link->id)->update([
                        'assigned_sites' => $next,
                    ]);
                }
            });
    }

    /**
     * @return list<array{site_id: int, position: int, chunk_id: int}>
     */
    private function entries(mixed $assignedSites): array
    {
        if (! is_array($assignedSites)) {
            return [];
        }

        $entries = [];

        foreach ($assignedSites as $entry) {
            if (! is_array($entry) || ! isset($entry['site_id'], $entry['position'], $entry['chunk_id'])) {
                continue;
            }

            $entries[] = [
                'site_id' => (int) $entry['site_id'],
                'position' => (int) $entry['position'],
                'chunk_id' => (int) $entry['chunk_id'],
            ];
        }

        return $entries;
    }

    private function positionOnSite(CampaignLink $link, int $siteId): int
    {
        foreach ($this->entries($link->assigned_sites) as $entry) {
            if ($entry['site_id'] === $siteId) {
                return $entry['position'];
            }
        }

        return PHP_INT_MAX;
    }

    private function siteChunkContainment(int $siteId, int $chunkId): string
    {
        return json_encode([
            [
                'site_id' => $siteId,
                'chunk_id' => $chunkId,
            ],
        ], JSON_THROW_ON_ERROR);
    }
}

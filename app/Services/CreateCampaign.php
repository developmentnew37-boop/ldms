<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignSite;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateCampaign
{
    public const MAX_PAIRS = 5000;

    public function __construct(private AssignCampaignSiteLinks $assigner) {}

    /**
     * Persist a new campaign, client links, sites, and per-site assignments.
     *
     * @param  list<int>  $domainIds
     * @param  list<array{keyword: string, link: string}>  $pairs
     */
    public function handle(
        User $user,
        string $name,
        int $chunksize,
        int $linksPerSite,
        ?string $description,
        array $domainIds,
        array $pairs,
    ): Campaign {
        $totalLinks = count($pairs);
        $totalDomains = count($domainIds);
        $slug = $this->uniqueSlug($name);
        $now = now();

        return DB::transaction(function () use (
            $user,
            $name,
            $slug,
            $description,
            $chunksize,
            $linksPerSite,
            $totalLinks,
            $totalDomains,
            $domainIds,
            $pairs,
            $now,
        ): Campaign {
            $campaign = Campaign::query()->create([
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'chunksize' => $chunksize,
                'links_per_site' => $linksPerSite,
                'total_links' => $totalLinks,
                'total_domains' => $totalDomains,
                'processed_count' => 0,
                'success_count' => 0,
                'failed_count' => 0,
                'started_at' => null,
                'completed_at' => null,
                'user_id' => $user->id,
            ]);

            $linkRows = [];

            foreach ($pairs as $pair) {
                $linkRows[] = [
                    'keyword' => $pair['keyword'],
                    'link' => $pair['link'],
                    'nofollow' => false,
                    'campaign_id' => $campaign->id,
                    'user_id' => $user->id,
                    'extra_data' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($linkRows, 500) as $chunk) {
                DB::table('campaign_links')->insert($chunk);
            }

            $siteRows = array_map(fn (int $domainId): array => [
                'campaign_id' => $campaign->id,
                'campaign_domain_id' => $domainId,
                'user_id' => $user->id,
                'total_chunks' => 0,
                'completed_chunks' => 0,
                'failed_chunks' => 0,
                'total_links' => 0,
                'completed_links' => 0,
                'failed_links' => 0,
                'failed_links_chunks_data' => null,
                'attempts' => 0,
                'completed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $domainIds);

            foreach (array_chunk($siteRows, 500) as $chunk) {
                DB::table('campaign_sites')->insert($chunk);
            }

            $linkIds = DB::table('campaign_links')
                ->where('campaign_id', $campaign->id)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $sitesByDomain = CampaignSite::query()
                ->where('campaign_id', $campaign->id)
                ->get(['id', 'campaign_domain_id'])
                ->keyBy('campaign_domain_id');

            $siteIds = [];

            foreach ($domainIds as $domainId) {
                $site = $sitesByDomain->get($domainId);
                $siteIds[] = (int) $site->id;
            }

            $assignments = $this->assigner->assign($siteIds, $linkIds, $linksPerSite);
            $assignedByLink = [];

            foreach ($linkIds as $linkId) {
                $assignedByLink[$linkId] = [];
            }

            foreach ($assignments as $siteId => $assignedLinkIds) {
                $assignedCount = count($assignedLinkIds);
                $totalChunks = $assignedCount === 0 ? 0 : (int) ceil($assignedCount / $chunksize);

                CampaignSite::query()->whereKey($siteId)->update([
                    'total_links' => $assignedCount,
                    'total_chunks' => $totalChunks,
                    'updated_at' => $now,
                ]);

                foreach ($assignedLinkIds as $index => $linkId) {
                    $assignedByLink[$linkId][] = [
                        'site_id' => (int) $siteId,
                        'position' => $index + 1,
                        'chunk_id' => intdiv($index, $chunksize) + 1,
                    ];
                }
            }

            foreach ($assignedByLink as $linkId => $assignedSites) {
                DB::table('campaign_links')->where('id', $linkId)->update([
                    'assigned_sites' => json_encode($assignedSites, JSON_THROW_ON_ERROR),
                    'updated_at' => $now,
                ]);
            }

            return $campaign;
        });
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);

        if ($base === '') {
            $base = 'campaign';
        }

        $slug = $base;
        $suffix = 2;

        while (Campaign::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}

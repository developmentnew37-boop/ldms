<?php

namespace App\Support;

use App\Models\Campaign;
use App\Models\CampaignLinkRemoval;
use App\Models\CampaignLinkUpdate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Paginated per-site rows for the link-operations UI (removal or update wave).
 * Used by BatchController::linkOperations and ::linkOperationsRows.
 */
class PresentCampaignLinkOperations
{
    public const WAVE_REMOVAL = 'removal';

    public const WAVE_UPDATE = 'update';

    /**
     * @return self::WAVE_REMOVAL|self::WAVE_UPDATE|null
     */
    public static function waveType(Campaign $campaign): ?string
    {
        if (in_array($campaign->deletion_status, ['removing_links', 'removing_links_failed'], true)) {
            return self::WAVE_REMOVAL;
        }

        if (in_array($campaign->deletion_status, ['updating_links', 'updating_links_failed'], true)) {
            return self::WAVE_UPDATE;
        }

        return null;
    }

    /**
     * @return array{status: string, per_page: int}
     */
    public static function filtersFromRequest(string $status, int $perPage): array
    {
        if (! in_array($status, ['all', 'pending', 'running', 'succeeded', 'failed'], true)) {
            $status = 'all';
        }

        if (! in_array($perPage, [25, 50, 100], true)) {
            $perPage = 50;
        }

        return [
            'status' => $status,
            'per_page' => $perPage,
        ];
    }

    /**
     * @param  array{status: string, per_page: int}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public static function paginate(Campaign $campaign, string $wave, array $filters): LengthAwarePaginator
    {
        $query = $wave === self::WAVE_UPDATE
            ? self::updateQuery($campaign)
            : self::removalQuery($campaign);

        if ($filters['status'] !== 'all') {
            $query->where($wave === self::WAVE_UPDATE ? 'campaign_link_updates.status' : 'campaign_link_removals.status', $filters['status']);
        }

        /** @var LengthAwarePaginator<int, Model> $paginator */
        $paginator = $query
            ->paginate($filters['per_page'])
            ->withQueryString();

        $paginator->setCollection(
            $paginator->getCollection()->values()->map(
                fn (Model $row): array => self::presentRow($row, $wave),
            ),
        );

        return $paginator;
    }

    /**
     * @return array<string, mixed>
     */
    public static function presentRow(Model $row, string $wave): array
    {
        $domainName = $row->relationLoaded('domain')
            ? (string) ($row->domain?->name ?: 'domain-'.$row->campaign_domain_id)
            : 'domain-'.$row->campaign_domain_id;

        $keyword = '';
        $url = '';
        $toUrl = null;

        if ($row->relationLoaded('link') && $row->link !== null) {
            $keyword = (string) $row->link->keyword;
            $url = (string) $row->link->link;
        }

        if ($wave === self::WAVE_UPDATE && $row instanceof CampaignLinkUpdate) {
            $url = (string) $row->from_url;
            $toUrl = (string) $row->to_url;
        } elseif ($row instanceof CampaignLinkRemoval && $url === '' && $row->relationLoaded('link') && $row->link !== null) {
            $url = (string) $row->link->link;
        }

        return [
            'id' => (int) $row->id,
            'domain_id' => (int) $row->campaign_domain_id,
            'domain_name' => $domainName,
            'link_id' => (int) $row->campaign_link_id,
            'keyword' => $keyword,
            'url' => $url,
            'to_url' => $toUrl,
            'status' => (string) $row->status,
            'attempts' => (int) $row->attempts,
            'last_error' => $row->last_error,
            'next_attempt_at' => $row->next_attempt_at?->clone()->utc()->toIso8601String(),
            'can_force_abandon' => in_array((string) $row->status, ['pending', 'running'], true),
            'updated_at' => $row->updated_at?->clone()->utc()->toIso8601String(),
        ];
    }

    /**
     * @return Builder<CampaignLinkRemoval>
     */
    private static function removalQuery(Campaign $campaign): Builder
    {
        return CampaignLinkRemoval::query()
            ->where('campaign_link_removals.campaign_id', $campaign->id)
            ->with(['domain:id,name', 'link:id,keyword,link'])
            ->leftJoin('campaign_domains', 'campaign_domains.id', '=', 'campaign_link_removals.campaign_domain_id')
            ->orderByRaw(self::statusOrderSql('campaign_link_removals.status'))
            ->orderBy('campaign_domains.name')
            ->orderBy('campaign_link_removals.id')
            ->select('campaign_link_removals.*');
    }

    /**
     * @return Builder<CampaignLinkUpdate>
     */
    private static function updateQuery(Campaign $campaign): Builder
    {
        return CampaignLinkUpdate::query()
            ->where('campaign_link_updates.campaign_id', $campaign->id)
            ->with(['domain:id,name', 'link:id,keyword,link'])
            ->leftJoin('campaign_domains', 'campaign_domains.id', '=', 'campaign_link_updates.campaign_domain_id')
            ->orderByRaw(self::statusOrderSql('campaign_link_updates.status'))
            ->orderBy('campaign_domains.name')
            ->orderBy('campaign_link_updates.id')
            ->select('campaign_link_updates.*');
    }

    private static function statusOrderSql(string $column): string
    {
        return "CASE {$column} WHEN 'failed' THEN 0 WHEN 'running' THEN 1 WHEN 'pending' THEN 2 WHEN 'succeeded' THEN 3 ELSE 4 END";
    }
}

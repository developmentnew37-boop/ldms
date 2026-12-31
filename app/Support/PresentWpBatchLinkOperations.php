<?php

namespace App\Support;

use App\Models\WpBatch;
use App\Models\WpBatchLinkRemoval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Paginated per-site rows for the link-operations UI (removal wave).
 * Used by WpBatchController::linkOperations and ::linkOperationsRows.
 */
class PresentWpBatchLinkOperations
{
    public const WAVE_REMOVAL = 'removal';

    /**
     * @return self::WAVE_REMOVAL|null
     */
    public static function waveType(WpBatch $batch): ?string
    {
        if (in_array($batch->deletion_status, ['removing_links', 'removing_links_failed'], true)) {
            return self::WAVE_REMOVAL;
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
    public static function paginate(WpBatch $batch, string $wave, array $filters): LengthAwarePaginator
    {
        $query = self::removalQuery($batch);

        if ($filters['status'] !== 'all') {
            $query->where('wp_batch_link_removals.status', $filters['status']);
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
            ? (string) ($row->domain?->name ?: 'domain-'.$row->wp_domain_id)
            : 'domain-'.$row->wp_domain_id;

        $keyword = '';
        $url = '';

        if ($row->relationLoaded('link') && $row->link !== null) {
            $keyword = (string) $row->link->keyword;
            $url = (string) $row->link->link;
        }

        if ($row instanceof WpBatchLinkRemoval && $url === '' && $row->relationLoaded('link') && $row->link !== null) {
            $url = (string) $row->link->link;
        }

        return [
            'id' => (int) $row->id,
            'domain_id' => (int) $row->wp_domain_id,
            'wp_domain_id' => (int) $row->wp_domain_id,
            'domain_name' => $domainName,
            'link_id' => (int) $row->wp_link_id,
            'wp_link_id' => (int) $row->wp_link_id,
            'keyword' => $keyword,
            'url' => $url,
            'to_url' => null,
            'status' => (string) $row->status,
            'attempts' => (int) $row->attempts,
            'last_error' => $row->last_error,
            'next_attempt_at' => $row->next_attempt_at?->clone()->utc()->toIso8601String(),
            'can_force_abandon' => in_array((string) $row->status, ['pending', 'running'], true),
            'updated_at' => $row->updated_at?->clone()->utc()->toIso8601String(),
        ];
    }

    /**
     * @return Builder<WpBatchLinkRemoval>
     */
    private static function removalQuery(WpBatch $batch): Builder
    {
        return WpBatchLinkRemoval::query()
            ->where('wp_batch_link_removals.wp_batch_id', $batch->id)
            ->with(['domain:id,name', 'link:id,keyword,link'])
            ->leftJoin('wp_domains', 'wp_domains.id', '=', 'wp_batch_link_removals.wp_domain_id')
            ->orderByRaw(self::statusOrderSql('wp_batch_link_removals.status'))
            ->orderBy('wp_domains.name')
            ->orderBy('wp_batch_link_removals.id')
            ->select('wp_batch_link_removals.*');
    }

    private static function statusOrderSql(string $column): string
    {
        return "CASE {$column} WHEN 'failed' THEN 0 WHEN 'running' THEN 1 WHEN 'pending' THEN 2 WHEN 'succeeded' THEN 3 ELSE 4 END";
    }
}

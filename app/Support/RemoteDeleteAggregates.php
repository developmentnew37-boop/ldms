<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * SQL aggregates for remote-delete counters, link-operation summaries, and
 * deletion-progress grouping. Callers keep PHP classification and DTO shape.
 */
class RemoteDeleteAggregates
{
    /**
     * @return array{
     *     deleted_sum: int,
     *     remaining_sum: int,
     *     expected_sum: int,
     *     domains_done: int,
     *     domains_total: int,
     *     has_remote_progress: bool
     * }
     */
    public static function remoteDeleteTotals(string $table, string $foreignKey, int $parentId): array
    {
        $expected = 'greatest(0, coalesce(remote_delete_expected, 0))';
        $deleted = 'coalesce(remote_deleted_count, 0)';
        $credited = "case when {$expected} > 0 then least({$deleted}, {$expected}) else 0 end";

        $row = DB::table($table)
            ->where($foreignKey, $parentId)
            ->selectRaw(
                "coalesce(sum({$credited}), 0) as deleted_sum,
                coalesce(sum(case when remote_delete_status = 'succeeded' then 0 else greatest(0, {$expected} - ({$credited})) end), 0) as remaining_sum,
                coalesce(sum({$expected}), 0) as expected_sum,
                coalesce(sum(case when remote_delete_status = 'succeeded' then 1 else 0 end), 0) as domains_done,
                count(*) as domains_total,
                coalesce(sum(case when remote_delete_status is not null then 1 else 0 end), 0) as remote_progress_count",
            )
            ->first();

        return [
            'deleted_sum' => (int) ($row->deleted_sum ?? 0),
            'remaining_sum' => (int) ($row->remaining_sum ?? 0),
            'expected_sum' => (int) ($row->expected_sum ?? 0),
            'domains_done' => (int) ($row->domains_done ?? 0),
            'domains_total' => (int) ($row->domains_total ?? 0),
            'has_remote_progress' => (int) ($row->remote_progress_count ?? 0) > 0,
        ];
    }

    /**
     * @return array{
     *     pending: int,
     *     running: int,
     *     succeeded: int,
     *     failed: int,
     *     total: int,
     *     link_count: int,
     *     next_attempt_at: string|null
     * }
     */
    public static function linkOperationSummary(
        string $table,
        string $foreignKey,
        int $parentId,
        string $linkColumn,
    ): array {
        $now = now();

        $row = DB::table($table)
            ->where($foreignKey, $parentId)
            ->selectRaw(
                "coalesce(sum(case when status = 'pending' then 1 else 0 end), 0) as pending,
                coalesce(sum(case when status = 'running' then 1 else 0 end), 0) as running,
                coalesce(sum(case when status = 'succeeded' then 1 else 0 end), 0) as succeeded,
                coalesce(sum(case when status = 'failed' then 1 else 0 end), 0) as failed,
                count(*) as total,
                count(distinct {$linkColumn}) as link_count,
                min(case when next_attempt_at is not null and next_attempt_at >= ? then next_attempt_at end) as next_attempt_at",
                [$now],
            )
            ->first();

        return [
            'pending' => (int) ($row->pending ?? 0),
            'running' => (int) ($row->running ?? 0),
            'succeeded' => (int) ($row->succeeded ?? 0),
            'failed' => (int) ($row->failed ?? 0),
            'total' => (int) ($row->total ?? 0),
            'link_count' => (int) ($row->link_count ?? 0),
            'next_attempt_at' => self::isoTimestamp($row->next_attempt_at ?? null),
        ];
    }

    /**
     * @return Collection<int, object{
     *     remote_delete_status: string|null,
     *     remote_delete_error: string|null,
     *     attempt_is_future: int|string,
     *     group_count: int|string,
     *     last_deleted_at: string|null
     * }>
     */
    public static function domainProgressGroups(string $table, string $foreignKey, int $parentId): Collection
    {
        $inner = DB::table($table)
            ->where($foreignKey, $parentId)
            ->selectRaw(
                'remote_delete_status,
                remote_delete_error,
                remote_deleted_at,
                case when next_attempt_at is not null and next_attempt_at > ? then 1 else 0 end as attempt_is_future',
                [now()],
            );

        return DB::query()
            ->fromSub($inner, 'progress_rows')
            ->selectRaw(
                "remote_delete_status,
                remote_delete_error,
                attempt_is_future,
                count(*) as group_count,
                max(case when remote_delete_status = 'succeeded' then remote_deleted_at end) as last_deleted_at",
            )
            ->groupBy('remote_delete_status', 'remote_delete_error', 'attempt_is_future')
            ->get();
    }

    /**
     * @return Collection<int, object{
     *     domain_id: int|string,
     *     status: string|null,
     *     last_error: string|null,
     *     attempt_is_future: int|string,
     *     group_count: int|string,
     *     last_updated_at: string|null
     * }>
     */
    public static function linkProgressGroups(
        string $table,
        string $foreignKey,
        int $parentId,
        string $domainColumn,
    ): Collection {
        $inner = DB::table($table)
            ->where($foreignKey, $parentId)
            ->selectRaw(
                "{$domainColumn} as domain_id,
                status,
                last_error,
                updated_at,
                case when next_attempt_at is not null and next_attempt_at > ? then 1 else 0 end as attempt_is_future",
                [now()],
            );

        return DB::query()
            ->fromSub($inner, 'progress_rows')
            ->selectRaw(
                'domain_id,
                status,
                last_error,
                attempt_is_future,
                count(*) as group_count,
                max(updated_at) as last_updated_at',
            )
            ->groupBy('domain_id', 'status', 'last_error', 'attempt_is_future')
            ->get();
    }

    public static function isoTimestamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->utc()->toIso8601String();
    }

    /**
     * Dummy Carbon for bucketForRow(): future flag from SQL, classified with isFuture().
     */
    public static function nextAttemptAtForBucket(mixed $attemptIsFuture): ?Carbon
    {
        if ((int) $attemptIsFuture === 1) {
            return now()->addSecond();
        }

        return null;
    }
}

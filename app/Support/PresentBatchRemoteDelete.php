<?php

namespace App\Support;

use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\BatchLinkRemoval;
use App\Models\BatchLinkUpdate;

/**
 * Builds wipe / domain-removal / link-removal / link-update summary DTOs for
 * BatchController presenters and realtime coalesce payloads.
 *
 * No DB writes. linkRemovalSummary / linkUpdateSummary include earliest next_attempt_at.
 */
class PresentBatchRemoteDelete
{
    /**
     * Full deletion-work payload for HTTP / SSR (includes every domain row).
     *
     * @return array<string, mixed>
     */
    public static function from(Batch $batch, bool $includeOwner = false): array
    {
        return self::present($batch, $includeOwner, null);
    }

    /**
     * Compact WebSocket payload: full summary counters, only dirty domain rows.
     *
     * @param  list<int>  $dirtyDomainIds
     * @return array<string, mixed>
     */
    public static function broadcastFrom(Batch $batch, bool $includeOwner = false, array $dirtyDomainIds = []): array
    {
        return self::present($batch, $includeOwner, array_values(array_map('intval', $dirtyDomainIds)));
    }

    /**
     * @param  list<int>|null  $dirtyDomainIds  null = full domain list; list = partial delta
     * @return array<string, mixed>
     */
    private static function present(Batch $batch, bool $includeOwner, ?array $dirtyDomainIds): array
    {
        if ($dirtyDomainIds === null) {
            $batch->loadMissing(['batchDomains.domain:id,name', 'user:id,name']);
        } elseif ($includeOwner) {
            $batch->loadMissing('user:id,name');
        }

        $item = [
            'id' => (int) $batch->id,
            'removed' => false,
            'deletion_status' => $batch->deletion_status,
            'has_active_remote_delete' => $batch->hasActiveRemoteDelete(),
            'has_active_domain_removal' => $batch->hasActiveDomainRemoval(),
            'has_active_link_removal' => $batch->hasActiveLinkRemoval(),
            'has_active_link_update' => $batch->hasActiveLinkUpdate(),
            'has_active_deletion_work' => $batch->hasActiveDeletionWork(),
            'can_remove_domains' => ! $batch->hasActiveDeletionWork(),
            'can_remove_links' => $batch->completed_at !== null && ! $batch->hasActiveDeletionWork(),
            'can_update_links' => $batch->completed_at !== null && ! $batch->hasActiveDeletionWork(),
            'remote_delete' => self::remoteDeleteSummary($batch, $dirtyDomainIds),
            'link_removal' => self::linkRemovalSummary($batch),
            'link_update' => self::linkUpdateSummary($batch),
            'deletion_progress' => PresentBatchDeletionProgress::from($batch),
            'updated_at' => $batch->updated_at?->clone()->utc()->toIso8601String(),
        ];

        if ($includeOwner) {
            $item['owner'] = $batch->user?->name ?? '';
        }

        return $item;
    }

    /**
     * @return array{id: int, removed: true}
     */
    public static function removed(int $batchId): array
    {
        return [
            'id' => $batchId,
            'removed' => true,
        ];
    }

    /**
     * @param  list<int>|null  $dirtyDomainIds  null = include all domain rows; list = partial delta only
     * @return array<string, mixed>|null
     */
    public static function remoteDeleteSummary(Batch $batch, ?array $dirtyDomainIds = null): ?array
    {
        if ($dirtyDomainIds !== null && ! $batch->relationLoaded('batchDomains')) {
            return self::partialRemoteDeleteSummary($batch, $dirtyDomainIds);
        }

        if ($batch->deletion_status === null && ! $batch->relationLoaded('batchDomains')) {
            return null;
        }

        if (! $batch->relationLoaded('batchDomains')) {
            $batch->load('batchDomains.domain:id,name');
        }

        $domains = $batch->batchDomains;
        $hasRemoteProgress = $domains->contains(
            fn (BatchDomain $row): bool => $row->remote_delete_status !== null,
        );

        if ($batch->deletion_status === null && ! $hasRemoteProgress) {
            return null;
        }

        $partial = $dirtyDomainIds !== null;
        $dirtySet = $partial ? array_fill_keys($dirtyDomainIds, true) : [];

        $deletedSum = 0;
        $remainingSum = 0;
        $expectedSum = 0;
        $done = 0;
        $presented = [];

        foreach ($domains as $batchDomain) {
            $status = $batchDomain->remote_delete_status;
            $deleted = (int) $batchDomain->remote_deleted_count;
            $expected = max(0, (int) $batchDomain->remote_delete_expected);
            // Credit at most this batch's expected deliveries (WP may report extra rows).
            $credited = $expected > 0 ? min($deleted, $expected) : 0;
            $remaining = $status === 'succeeded'
                ? 0
                : max(0, $expected - $credited);

            if ($status === 'succeeded') {
                $done++;
            }

            $deletedSum += $credited;
            $remainingSum += $remaining;
            $expectedSum += $expected;

            $domainId = (int) $batchDomain->domain_id;

            if ($partial && ! isset($dirtySet[$domainId])) {
                continue;
            }

            $presented[] = self::presentDomainRow($batch, $batchDomain);
        }

        $summary = [
            'deleted_sum' => $deletedSum,
            'remaining_sum' => $remainingSum,
            'expected_sum' => $expectedSum,
            'domains_done' => $done,
            'domains_total' => $domains->count(),
            'domains' => $presented,
        ];

        if ($partial) {
            $summary['domains_partial'] = true;
        }

        return $summary;
    }

    /**
     * @param  list<int>  $dirtyDomainIds
     * @return array<string, mixed>|null
     */
    private static function partialRemoteDeleteSummary(Batch $batch, array $dirtyDomainIds): ?array
    {
        $totals = RemoteDeleteAggregates::remoteDeleteTotals(
            (new BatchDomain)->getTable(),
            'batch_id',
            (int) $batch->id,
        );

        if ($batch->deletion_status === null && ! $totals['has_remote_progress']) {
            return null;
        }

        $presented = [];

        if ($dirtyDomainIds !== []) {
            $dirtyRows = BatchDomain::query()
                ->where('batch_id', $batch->id)
                ->whereIn('domain_id', $dirtyDomainIds)
                ->with('domain:id,name')
                ->orderBy('id')
                ->get();

            foreach ($dirtyRows as $batchDomain) {
                $presented[] = self::presentDomainRow($batch, $batchDomain);
            }
        }

        return [
            'deleted_sum' => $totals['deleted_sum'],
            'remaining_sum' => $totals['remaining_sum'],
            'expected_sum' => $totals['expected_sum'],
            'domains_done' => $totals['domains_done'],
            'domains_total' => $totals['domains_total'],
            'domains' => $presented,
            'domains_partial' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function presentDomainRow(Batch $batch, BatchDomain $batchDomain): array
    {
        $status = $batchDomain->remote_delete_status;
        $deleted = (int) $batchDomain->remote_deleted_count;
        $expected = max(0, (int) $batchDomain->remote_delete_expected);
        $credited = $expected > 0 ? min($deleted, $expected) : 0;
        $remaining = $status === 'succeeded'
            ? 0
            : max(0, $expected - $credited);

        return [
            'id' => (int) $batchDomain->domain_id,
            'name' => $batchDomain->domain?->name ?: 'domain-'.$batchDomain->domain_id,
            'status' => $status,
            'expected' => $expected,
            'deleted_count' => $credited,
            'remaining' => $remaining,
            'attempts' => (int) $batchDomain->remote_delete_attempts,
            'error' => $batchDomain->remote_delete_error,
            'deleted_at' => $batchDomain->remote_deleted_at?->clone()->utc()->toIso8601String(),
            'next_attempt_at' => $batchDomain->next_attempt_at?->clone()->utc()->toIso8601String(),
            'can_retry_remote_delete' => self::canRetryDomainRemoteDelete($batchDomain),
            'can_force_abandon_remote_delete' => self::canForceAbandonDomainRemoteDelete($batch, $batchDomain),
        ];
    }

    /**
     * @return array{pending: int, running: int, succeeded: int, failed: int, total: int, link_count: int, next_attempt_at: string|null}|null
     */
    public static function linkRemovalSummary(Batch $batch): ?array
    {
        $summary = RemoteDeleteAggregates::linkOperationSummary(
            (new BatchLinkRemoval)->getTable(),
            'batch_id',
            (int) $batch->id,
            'link_id',
        );

        if ($summary['total'] === 0 && ! $batch->hasActiveLinkRemoval()) {
            return null;
        }

        return $summary;
    }

    /**
     * @return array{pending: int, running: int, succeeded: int, failed: int, total: int, link_count: int, next_attempt_at: string|null}|null
     */
    public static function linkUpdateSummary(Batch $batch): ?array
    {
        $summary = RemoteDeleteAggregates::linkOperationSummary(
            (new BatchLinkUpdate)->getTable(),
            'batch_id',
            (int) $batch->id,
            'link_id',
        );

        if ($summary['total'] === 0 && ! $batch->hasActiveLinkUpdate()) {
            return null;
        }

        return $summary;
    }

    private static function canRetryDomainRemoteDelete(BatchDomain $batchDomain): bool
    {
        $status = $batchDomain->remote_delete_status;

        if ($status === 'failed') {
            return true;
        }

        return in_array($status, ['pending', 'running'], true)
            && (int) $batchDomain->remote_delete_attempts > 0;
    }

    private static function canForceAbandonDomainRemoteDelete(Batch $batch, BatchDomain $batchDomain): bool
    {
        if (! $batch->hasActiveDomainRemoval() && ! $batch->hasActiveRemoteDelete()) {
            return false;
        }

        $status = $batchDomain->remote_delete_status;
        $maxAttempts = (int) config('batch_deletion.max_send_attempts', 5);
        $attempts = (int) $batchDomain->remote_delete_attempts;

        if ($status === 'failed') {
            return true;
        }

        return in_array($status, ['pending', 'running'], true) && $attempts >= $maxAttempts;
    }
}

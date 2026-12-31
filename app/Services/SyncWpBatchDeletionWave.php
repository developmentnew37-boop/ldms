<?php

namespace App\Services;

use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Support\CoalesceWpBatchProgressUpdates;
use App\Support\CoalesceWpBatchRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;

/**
 * Keeps batch deletion_status / total_domains / aggregates consistent after
 * domain-removal or remote-wipe row changes.
 */
class SyncWpBatchDeletionWave
{
    /**
     * Detach domains without a remote wipe wave (dead/suspended sites).
     *
     * @param  list<int>  $batchDomainIds  Primary keys of `wp_batch_domains` rows
     * @return bool True when the batch was deleted
     */
    public function detachDomainsLocally(int $batchId, array $batchDomainIds): bool
    {
        $deleted = false;
        $userId = null;
        $touched = false;

        /** @var list<int> $ids */
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $batchDomainIds),
            fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return false;
        }

        DB::transaction(function () use ($batchId, $ids, &$deleted, &$userId, &$touched): void {
            /** @var WpBatch|null $batch */
            $batch = WpBatch::query()->whereKey($batchId)->lockForUpdate()->first();

            if ($batch === null) {
                $deleted = true;

                return;
            }

            $userId = (int) $batch->user_id;

            $removed = WpBatchDomain::query()
                ->where('wp_batch_id', $batch->id)
                ->whereIn('id', $ids)
                ->delete();

            if ($removed < 1) {
                return;
            }

            $touched = true;

            $remaining = WpBatchDomain::query()->where('wp_batch_id', $batch->id)->count();

            if ($remaining === 0) {
                $batch->delete();
                $deleted = true;

                return;
            }

            $batch->forceFill(['total_domains' => $remaining])->save();
            $this->recountAggregates($batch);

            if (! WpBatchDomain::query()->where('wp_batch_id', $batch->id)->whereNull('completed_at')->exists()) {
                WpBatch::query()
                    ->whereKey($batch->id)
                    ->whereNull('completed_at')
                    ->update(['completed_at' => now()]);
            }
        });

        if ($userId !== null && ($touched || $deleted)) {
            app(CoalesceWpBatchProgressUpdates::class)->push($batchId);

            $coalesce = app(CoalesceWpBatchRemoteDeleteUpdates::class);

            if ($deleted) {
                $coalesce->pushRemoved($batchId, $userId);
            } else {
                $coalesce->push($batchId);
            }
        }

        return $deleted;
    }

    /**
     * @return bool True when the batch was deleted
     */
    public function syncDomainRemoval(int $batchId): bool
    {
        $deleted = false;
        $userId = null;
        $touched = false;

        DB::transaction(function () use ($batchId, &$deleted, &$userId, &$touched): void {
            /** @var WpBatch|null $batch */
            $batch = WpBatch::query()->whereKey($batchId)->lockForUpdate()->first();

            if ($batch === null) {
                $deleted = true;

                return;
            }

            $userId = (int) $batch->user_id;

            if (! $this->domainRemovalIsActive($batch)) {
                return;
            }

            $touched = true;

            $remaining = WpBatchDomain::query()->where('wp_batch_id', $batch->id)->count();

            if ($remaining === 0) {
                $batch->delete();
                $deleted = true;

                return;
            }

            $batch->forceFill(['total_domains' => $remaining])->save();
            $this->applyDomainRemovalStatus($batch);
            $this->recountAggregates($batch);
        });

        if ($userId !== null && ($touched || $deleted)) {
            $coalesce = app(CoalesceWpBatchRemoteDeleteUpdates::class);

            if ($deleted) {
                $coalesce->pushRemoved($batchId, $userId);
            } else {
                $coalesce->push($batchId);
            }
        }

        return $deleted;
    }

    /**
     * @return bool True when the batch was deleted
     */
    public function syncRemoteWipe(int $batchId): bool
    {
        $deleted = false;
        $userId = null;
        $touched = false;

        DB::transaction(function () use ($batchId, &$deleted, &$userId, &$touched): void {
            /** @var WpBatch|null $batch */
            $batch = WpBatch::query()->whereKey($batchId)->lockForUpdate()->first();

            if ($batch === null) {
                $deleted = true;

                return;
            }

            $userId = (int) $batch->user_id;

            if (! $this->remoteWipeIsActive($batch)) {
                return;
            }

            $touched = true;

            $domains = WpBatchDomain::query()
                ->where('wp_batch_id', $batch->id)
                ->lockForUpdate()
                ->get(['id', 'remote_delete_status']);

            if ($domains->isEmpty()) {
                $batch->delete();
                $deleted = true;

                return;
            }

            $hasIncomplete = $domains->contains(
                fn (WpBatchDomain $row): bool => $row->remote_delete_status !== 'succeeded',
            );

            if (! $hasIncomplete) {
                $batch->delete();
                $deleted = true;

                return;
            }

            $hasFailed = $domains->contains(
                fn (WpBatchDomain $row): bool => $row->remote_delete_status === 'failed',
            );

            if ($hasFailed) {
                $batch->forceFill(['deletion_status' => 'remote_failed'])->save();

                return;
            }

            $hasInFlight = $domains->contains(
                fn (WpBatchDomain $row): bool => in_array($row->remote_delete_status, ['pending', 'running'], true),
            );

            if ($hasInFlight) {
                $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();

                return;
            }

            $batch->forceFill(['deletion_status' => 'remote_failed'])->save();
        });

        if ($userId !== null && ($touched || $deleted)) {
            $coalesce = app(CoalesceWpBatchRemoteDeleteUpdates::class);

            if ($deleted) {
                $coalesce->pushRemoved($batchId, $userId);
            } else {
                $coalesce->push($batchId);
            }
        }

        return $deleted;
    }

    private function applyDomainRemovalStatus(WpBatch $batch): void
    {
        $hasFailed = WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('remote_delete_status', 'failed')
            ->exists();

        if ($hasFailed) {
            $batch->forceFill(['deletion_status' => 'removing_domains_failed'])->save();

            return;
        }

        $hasInFlight = WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->whereIn('remote_delete_status', ['pending', 'running'])
            ->exists();

        if ($hasInFlight) {
            $batch->forceFill(['deletion_status' => 'removing_domains'])->save();

            return;
        }

        $batch->forceFill($batch->clearedDeletionWave())->save();
    }

    private function recountAggregates(WpBatch $batch): void
    {
        $domains = WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->get(['completed_links', 'failed_links']);

        $success = (int) $domains->sum(fn (WpBatchDomain $row): int => (int) $row->completed_links);
        $failed = (int) $domains->sum(fn (WpBatchDomain $row): int => (int) $row->failed_links);

        $batch->forceFill([
            'success_count' => $success,
            'failed_count' => $failed,
            'processed_count' => $success + $failed,
        ])->save();
    }

    private function domainRemovalIsActive(WpBatch $batch): bool
    {
        return in_array($batch->deletion_status, ['removing_domains', 'removing_domains_failed'], true);
    }

    private function remoteWipeIsActive(WpBatch $batch): bool
    {
        return in_array($batch->deletion_status, ['deleting_remote', 'remote_failed'], true);
    }
}

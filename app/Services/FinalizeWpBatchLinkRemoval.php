<?php

namespace App\Services;

use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpBatchLinkRemoval;
use App\Models\WpLink;
use App\Support\CoalesceWpBatchRemoteDeleteUpdates;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deletes local links and keeps batch / batch-domain counters consistent after remote wipe
 * (or when no sites had successful publishes and only local cleanup is needed).
 */
class FinalizeWpBatchLinkRemoval
{
    /**
     * After every WpBatchLinkRemoval row for the link has succeeded, delete the local link
     * and recount counters. No-ops if the removal wave is inactive or the link is already gone.
     */
    public function afterAllDomainsSucceeded(int $batchId, int $linkId): void
    {
        $incomplete = WpBatchLinkRemoval::query()
            ->where('wp_link_id', $linkId)
            ->where('status', '!=', 'succeeded')
            ->exists();

        if ($incomplete) {
            return;
        }

        DB::transaction(function () use ($batchId, $linkId): void {
            /** @var WpBatch|null $batch */
            $batch = WpBatch::query()->whereKey($batchId)->lockForUpdate()->first();

            if ($batch === null || ! $this->removalIsActive($batch)) {
                return;
            }

            $link = WpLink::query()->whereKey($linkId)->lockForUpdate()->first();

            if ($link === null) {
                return;
            }

            $this->deleteLinkAndAdjustCounters($batch, $link);
        });
    }

    /**
     * Delete selected local links without a remote wipe wave (no eligible domains).
     *
     * @param  Collection<int, WpLink>  $links
     * @return array{deleted: int, batch_deleted: bool}
     */
    public function deleteLinksLocally(WpBatch $batch, Collection $links): array
    {
        $deleted = 0;
        $batchDeleted = false;

        DB::transaction(function () use ($batch, $links, &$deleted, &$batchDeleted): void {
            /** @var WpBatch|null $locked */
            $locked = WpBatch::query()->whereKey($batch->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            foreach ($links as $link) {
                $lockedLink = WpLink::query()
                    ->whereKey($link->id)
                    ->where('wp_batch_id', $locked->id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedLink === null) {
                    continue;
                }

                $this->deleteLinkAndAdjustCounters($locked, $lockedLink);
                $deleted++;

                if (WpBatch::query()->whereKey($locked->id)->doesntExist()) {
                    $batchDeleted = true;

                    return;
                }

                $locked->refresh();
            }
        });

        return [
            'deleted' => $deleted,
            'batch_deleted' => $batchDeleted,
        ];
    }

    public function syncWaveStatus(int $batchId): void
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

            if (! $this->removalIsActive($batch)) {
                return;
            }

            $touched = true;

            $remainingLinks = WpLink::query()->where('wp_batch_id', $batch->id)->count();

            if ($remainingLinks === 0) {
                $batch->delete();
                $deleted = true;

                return;
            }

            $hasFailed = WpBatchLinkRemoval::query()
                ->where('wp_batch_id', $batch->id)
                ->where('status', 'failed')
                ->exists();

            if ($hasFailed) {
                $batch->forceFill(['deletion_status' => 'removing_links_failed'])->save();

                return;
            }

            $hasInFlight = WpBatchLinkRemoval::query()
                ->where('wp_batch_id', $batch->id)
                ->whereIn('status', ['pending', 'running'])
                ->exists();

            if ($hasInFlight) {
                $batch->forceFill(['deletion_status' => 'removing_links'])->save();

                return;
            }

            $batch->forceFill($batch->clearedDeletionWave())->save();
        });

        if ($userId !== null && ($touched || $deleted)) {
            $coalesce = app(CoalesceWpBatchRemoteDeleteUpdates::class);

            if ($deleted) {
                $coalesce->pushRemoved($batchId, $userId);
            } else {
                $coalesce->push($batchId);
            }
        }
    }

    private function deleteLinkAndAdjustCounters(WpBatch $batch, WpLink $link): void
    {
        $link->delete();

        WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(function (WpBatchDomain $batchDomain): void {
                $total = max(0, (int) $batchDomain->total_links - 1);
                $completed = (int) $batchDomain->completed_links;
                $failed = (int) $batchDomain->failed_links;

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

                $batchDomain->forceFill([
                    'total_links' => $total,
                    'completed_links' => max(0, $completed),
                    'failed_links' => max(0, $failed),
                ])->save();
            });

        $remainingLinks = WpLink::query()->where('wp_batch_id', $batch->id)->count();

        if ($remainingLinks === 0) {
            $batch->delete();

            return;
        }

        $domains = WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->get(['completed_links', 'failed_links']);

        $success = (int) $domains->sum(fn (WpBatchDomain $row): int => (int) $row->completed_links);
        $failed = (int) $domains->sum(fn (WpBatchDomain $row): int => (int) $row->failed_links);

        $batch->forceFill([
            'total_links' => $remainingLinks,
            'success_count' => $success,
            'failed_count' => $failed,
            'processed_count' => $success + $failed,
        ])->save();
    }

    private function removalIsActive(WpBatch $batch): bool
    {
        return in_array($batch->deletion_status, ['removing_links', 'removing_links_failed'], true);
    }
}

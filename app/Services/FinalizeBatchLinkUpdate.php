<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\BatchLinkUpdate;
use App\Models\Link;
use App\Support\CoalesceBatchRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;

/**
 * Applies the local URL change after every remote site for a link has succeeded,
 * and keeps batch deletion_status in sync for the update wave.
 */
class FinalizeBatchLinkUpdate
{
    /**
     * After every BatchLinkUpdate row for the link has succeeded, set links.link = to_url
     * and clear those rows. No-ops if the wave is inactive or the link is already gone.
     */
    public function afterAllDomainsSucceeded(int $batchId, int $linkId): void
    {
        $incomplete = BatchLinkUpdate::query()
            ->where('link_id', $linkId)
            ->where('status', '!=', 'succeeded')
            ->exists();

        if ($incomplete) {
            return;
        }

        $toUrl = null;

        DB::transaction(function () use ($batchId, $linkId, &$toUrl): void {
            /** @var Batch|null $batch */
            $batch = Batch::query()->whereKey($batchId)->lockForUpdate()->first();

            if ($batch === null || ! $this->updateIsActive($batch)) {
                return;
            }

            $link = Link::query()
                ->whereKey($linkId)
                ->where('batch_id', $batchId)
                ->lockForUpdate()
                ->first();

            if ($link === null) {
                BatchLinkUpdate::query()->where('link_id', $linkId)->delete();

                return;
            }

            $sample = BatchLinkUpdate::query()
                ->where('link_id', $linkId)
                ->where('status', 'succeeded')
                ->orderBy('id')
                ->first();

            if ($sample === null) {
                return;
            }

            $toUrl = (string) $sample->to_url;
            $link->forceFill(['link' => $toUrl])->save();

            BatchLinkUpdate::query()->where('link_id', $linkId)->delete();
        });

        $this->syncWaveStatus($batchId);
    }

    public function syncWaveStatus(int $batchId): void
    {
        $touched = false;

        DB::transaction(function () use ($batchId, &$touched): void {
            /** @var Batch|null $batch */
            $batch = Batch::query()->whereKey($batchId)->lockForUpdate()->first();

            if ($batch === null || ! $this->updateIsActive($batch)) {
                return;
            }

            $touched = true;

            $hasFailed = BatchLinkUpdate::query()
                ->where('batch_id', $batch->id)
                ->where('status', 'failed')
                ->exists();

            if ($hasFailed) {
                $batch->forceFill(['deletion_status' => 'updating_links_failed'])->save();

                return;
            }

            $hasInFlight = BatchLinkUpdate::query()
                ->where('batch_id', $batch->id)
                ->whereIn('status', ['pending', 'running'])
                ->exists();

            if ($hasInFlight) {
                $batch->forceFill(['deletion_status' => 'updating_links'])->save();

                return;
            }

            $batch->forceFill($batch->clearedDeletionWave())->save();
        });

        if ($touched) {
            app(CoalesceBatchRemoteDeleteUpdates::class)->push($batchId);
        }
    }

    private function updateIsActive(Batch $batch): bool
    {
        return in_array($batch->deletion_status, ['updating_links', 'updating_links_failed'], true);
    }
}

<?php

namespace App\Services;

use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Support\CoalesceWpBatchProgressUpdates;
use Illuminate\Support\Facades\DB;

/**
 * Atomically records one WP chunk outcome and rolls counters up to the batch.
 *
 * Guarded so a retry never double-counts a chunk already stored in
 * chunk_results or failed_links_chunks_data.
 */
class RecordWpBatchDomainChunkResult
{
    /**
     * @param  array<string, mixed>|null  $failureDetail
     */
    public function recordSuccess(
        WpBatchDomain $batchDomain,
        int $chunkId,
        int $successLinks,
        int $failedLinksInChunk,
        ?array $failureDetail = null,
    ): void {
        $batchId = (int) $batchDomain->wp_batch_id;

        DB::transaction(function () use ($batchDomain, $chunkId, $successLinks, $failedLinksInChunk, $failureDetail): void {
            /** @var WpBatchDomain|null $row */
            $row = WpBatchDomain::query()->whereKey($batchDomain->id)->lockForUpdate()->first();

            if ($row === null || $row->completed_at !== null) {
                return;
            }

            if ($this->chunkAlreadyRecorded($row, $chunkId)) {
                return;
            }

            $chunkResults = $row->chunk_results ?? [];
            $chunkResults[(string) $chunkId] = [
                'success' => $successLinks,
                'failed' => $failedLinksInChunk,
            ];

            $failedData = $row->failed_links_chunks_data ?? [];

            if ($failureDetail !== null && $failedLinksInChunk > 0) {
                $failedData[(string) $chunkId] = $failureDetail;
            }

            $row->forceFill([
                'chunk_results' => $chunkResults,
                'failed_links_chunks_data' => $failedData === [] ? null : $failedData,
                'completed_chunks' => (int) $row->completed_chunks + 1,
                'completed_links' => (int) $row->completed_links + $successLinks,
                'failed_links' => (int) $row->failed_links + $failedLinksInChunk,
            ])->save();

            $this->rollUpBatch($row->wp_batch_id, $successLinks, $failedLinksInChunk);
            $this->maybeCompleteDomain($row);
            $this->maybeCompleteBatch($row->wp_batch_id);
        });

        app(CoalesceWpBatchProgressUpdates::class)->push($batchId);
    }

    /**
     * @param  array<string, mixed>  $failureDetail
     */
    public function recordChunkFailure(
        WpBatchDomain $batchDomain,
        int $chunkId,
        int $linkCount,
        array $failureDetail,
    ): void {
        $batchId = (int) $batchDomain->wp_batch_id;

        DB::transaction(function () use ($batchDomain, $chunkId, $linkCount, $failureDetail): void {
            /** @var WpBatchDomain|null $row */
            $row = WpBatchDomain::query()->whereKey($batchDomain->id)->lockForUpdate()->first();

            if ($row === null || $row->completed_at !== null) {
                return;
            }

            if ($this->chunkAlreadyRecorded($row, $chunkId)) {
                return;
            }

            $failedData = $row->failed_links_chunks_data ?? [];
            $failedData[(string) $chunkId] = $failureDetail;

            $row->forceFill([
                'failed_links_chunks_data' => $failedData,
                'failed_chunks' => (int) $row->failed_chunks + 1,
                'failed_links' => (int) $row->failed_links + $linkCount,
            ])->save();

            $this->rollUpBatch($row->wp_batch_id, 0, $linkCount);
            $this->maybeCompleteDomain($row);
            $this->maybeCompleteBatch($row->wp_batch_id);
        });

        app(CoalesceWpBatchProgressUpdates::class)->push($batchId);
    }

    /**
     * Mark every still-pending chunk as failed (permanent key error or attempts exhausted).
     */
    public function failRemainingChunks(WpBatchDomain $batchDomain, string $reason, ?int $httpStatus = null): void
    {
        $batchId = (int) $batchDomain->wp_batch_id;

        DB::transaction(function () use ($batchDomain, $reason, $httpStatus): void {
            /** @var WpBatchDomain|null $row */
            $row = WpBatchDomain::query()->whereKey($batchDomain->id)->lockForUpdate()->first();

            if ($row === null || $row->completed_at !== null) {
                return;
            }

            $pending = $this->pendingChunkIds($row);
            $failedData = $row->failed_links_chunks_data ?? [];
            $failedChunks = 0;
            $failedLinks = 0;

            foreach ($pending as $chunkId) {
                $linkCount = $this->linksInChunk($row->wp_batch_id, $chunkId);
                $failedData[(string) $chunkId] = [
                    'reason' => $reason,
                    'http_status' => $httpStatus,
                ];
                $failedChunks++;
                $failedLinks += $linkCount;
            }

            if ($failedChunks === 0) {
                $attributes = [
                    'last_error' => $reason,
                    'next_attempt_at' => null,
                    'completed_at' => now(),
                ];

                if ((int) $row->failed_links === 0) {
                    $attributes['chunk_results'] = null;
                }

                $row->forceFill($attributes)->save();
                $this->maybeCompleteBatch($row->wp_batch_id);

                return;
            }

            $row->forceFill([
                'failed_links_chunks_data' => $failedData,
                'failed_chunks' => (int) $row->failed_chunks + $failedChunks,
                'failed_links' => (int) $row->failed_links + $failedLinks,
                'last_error' => $reason,
                'next_attempt_at' => null,
                'completed_at' => now(),
            ])->save();

            $this->rollUpBatch($row->wp_batch_id, 0, $failedLinks);
            $this->maybeCompleteBatch($row->wp_batch_id);
        });

        app(CoalesceWpBatchProgressUpdates::class)->push($batchId);
    }

    /**
     * @return list<int>
     */
    public function pendingChunkIds(WpBatchDomain $batchDomain): array
    {
        $total = max(0, (int) $batchDomain->total_chunks);
        $pending = [];

        for ($chunkId = 1; $chunkId <= $total; $chunkId++) {
            if (! $this->chunkAlreadyRecorded($batchDomain, $chunkId)) {
                $pending[] = $chunkId;
            }
        }

        return $pending;
    }

    private function chunkAlreadyRecorded(WpBatchDomain $row, int $chunkId): bool
    {
        $key = (string) $chunkId;
        $results = $row->chunk_results ?? [];
        $failed = $row->failed_links_chunks_data ?? [];

        return array_key_exists($key, $results) || array_key_exists($key, $failed);
    }

    private function linksInChunk(int $batchId, int $chunkId): int
    {
        return (int) DB::table('wp_links')
            ->where('wp_batch_id', $batchId)
            ->where('chunk_id', $chunkId)
            ->count();
    }

    private function rollUpBatch(int $batchId, int $successLinks, int $failedLinks): void
    {
        if ($successLinks === 0 && $failedLinks === 0) {
            return;
        }

        $updates = [];

        if ($successLinks > 0) {
            $updates['success_count'] = DB::raw('success_count + '.(int) $successLinks);
        }

        if ($failedLinks > 0) {
            $updates['failed_count'] = DB::raw('failed_count + '.(int) $failedLinks);
        }

        $updates['processed_count'] = DB::raw('processed_count + '.(int) ($successLinks + $failedLinks));

        WpBatch::query()->whereKey($batchId)->update($updates);
    }

    private function maybeCompleteDomain(WpBatchDomain $row): void
    {
        $row->refresh();

        if ($row->completed_at !== null) {
            return;
        }

        if ($this->pendingChunkIds($row) !== []) {
            return;
        }

        $attributes = [
            'completed_at' => now(),
            'next_attempt_at' => null,
            'last_error' => null,
        ];

        if ((int) $row->failed_links === 0) {
            $attributes['chunk_results'] = null;
        }

        $row->forceFill($attributes)->save();
    }

    private function maybeCompleteBatch(int $batchId): void
    {
        $open = WpBatchDomain::query()
            ->where('wp_batch_id', $batchId)
            ->whereNull('completed_at')
            ->exists();

        if ($open) {
            return;
        }

        WpBatch::query()
            ->whereKey($batchId)
            ->whereNull('completed_at')
            ->update(['completed_at' => now()]);
    }
}

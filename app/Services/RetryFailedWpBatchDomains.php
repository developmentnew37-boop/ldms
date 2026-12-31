<?php

namespace App\Services;

use App\Jobs\DispatchFailedWpBatchDomainRetries;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Support\HardFailedChunks;
use Illuminate\Support\Facades\DB;

/**
 * Reopens hard-failed chunks on finished WP batch domains and fans out retries.
 *
 * Hard-failed = chunk key in failed_links_chunks_data but not in chunk_results.
 * Partial-in-chunk failures (same chunk already in chunk_results) are left alone
 * to avoid duplicate remote posts.
 */
class RetryFailedWpBatchDomains
{
    /**
     * @param  list<int>|null  $onlyDomainIds
     */
    public function handle(WpBatch $batch, ?array $onlyDomainIds = null): int
    {
        /** @var list<int> $domainIds */
        $domainIds = [];

        DB::transaction(function () use ($batch, $onlyDomainIds, &$domainIds): void {
            /** @var WpBatch|null $lockedBatch */
            $lockedBatch = WpBatch::query()->whereKey($batch->id)->lockForUpdate()->first();

            if ($lockedBatch === null) {
                return;
            }

            $query = WpBatchDomain::query()
                ->where('wp_batch_id', $lockedBatch->id)
                ->whereNotNull('completed_at')
                ->where('failed_links', '>', 0)
                ->orderBy('id')
                ->lockForUpdate();

            if ($onlyDomainIds !== null) {
                $query->whereIn('wp_domain_id', $onlyDomainIds);
            }

            $domains = $query->get();

            $reopenedLinks = 0;

            foreach ($domains as $domain) {
                $reopened = $this->reopenHardFailedChunks($domain);

                if ($reopened === 0) {
                    continue;
                }

                $reopenedLinks += $reopened;
                $domainIds[] = (int) $domain->wp_domain_id;
            }

            if ($domainIds === []) {
                return;
            }

            $lockedBatch->forceFill([
                'failed_count' => max(0, (int) $lockedBatch->failed_count - $reopenedLinks),
                'processed_count' => max(0, (int) $lockedBatch->processed_count - $reopenedLinks),
                'completed_at' => null,
            ])->save();
        });

        if ($domainIds === []) {
            return 0;
        }

        DispatchFailedWpBatchDomainRetries::dispatch($batch->id, $domainIds)->afterCommit();

        return count($domainIds);
    }

    public function retryableDomainCount(WpBatch $batch): int
    {
        if ($batch->relationLoaded('wpBatchDomains')) {
            return $this->retryableDomainCountFrom($batch->wpBatchDomains);
        }

        return HardFailedChunks::countRows(WpBatchDomain::query()->where('wp_batch_id', $batch->id));
    }

    /**
     * @param  iterable<int, WpBatchDomain>  $domains
     */
    public function retryableDomainCountFrom(iterable $domains): int
    {
        $count = 0;

        foreach ($domains as $domain) {
            if ($domain->completed_at === null || (int) $domain->failed_links < 1) {
                continue;
            }

            if ($this->hardFailedChunkIds($domain) !== []) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return int Reopened link count for this domain (0 if nothing to retry)
     */
    private function reopenHardFailedChunks(WpBatchDomain $domain): int
    {
        $hardFailedChunkIds = $this->hardFailedChunkIds($domain);

        if ($hardFailedChunkIds === []) {
            return 0;
        }

        $failedData = $domain->failed_links_chunks_data ?? [];
        $reopenedLinks = 0;
        $reopenedChunks = 0;

        foreach ($hardFailedChunkIds as $chunkId) {
            $key = (string) $chunkId;
            $linkCount = $this->linksInChunk((int) $domain->wp_batch_id, $chunkId);
            unset($failedData[$key]);
            $reopenedLinks += $linkCount;
            $reopenedChunks++;
        }

        $domain->forceFill([
            'failed_links_chunks_data' => $failedData === [] ? null : $failedData,
            'failed_chunks' => max(0, (int) $domain->failed_chunks - $reopenedChunks),
            'failed_links' => max(0, (int) $domain->failed_links - $reopenedLinks),
            'attempts' => 0,
            'last_error' => null,
            'next_attempt_at' => null,
            'completed_at' => null,
        ])->save();

        return $reopenedLinks;
    }

    /**
     * @return list<int>
     */
    private function hardFailedChunkIds(WpBatchDomain $domain): array
    {
        $failedData = $domain->failed_links_chunks_data ?? [];
        $chunkResults = $domain->chunk_results ?? [];

        if (! is_array($failedData) || $failedData === []) {
            return [];
        }

        $ids = [];

        foreach (array_keys($failedData) as $key) {
            if (array_key_exists((string) $key, is_array($chunkResults) ? $chunkResults : [])) {
                continue;
            }

            if (! ctype_digit((string) $key)) {
                continue;
            }

            $ids[] = (int) $key;
        }

        sort($ids);

        return $ids;
    }

    private function linksInChunk(int $batchId, int $chunkId): int
    {
        return (int) DB::table('wp_links')
            ->where('wp_batch_id', $batchId)
            ->where('chunk_id', $chunkId)
            ->count();
    }
}

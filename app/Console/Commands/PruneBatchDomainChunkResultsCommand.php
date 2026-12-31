<?php

namespace App\Console\Commands;

use App\Models\BatchDomain;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('batches:prune-chunk-results {--chunk=500 : Rows to update per batch}')]
#[Description('Clear chunk_results on completed batch domains with zero failures')]
class PruneBatchDomainChunkResultsCommand extends Command
{
    public function handle(): int
    {
        $chunkSize = max(1, (int) $this->option('chunk'));
        $pruned = 0;

        do {
            $ids = BatchDomain::query()
                ->whereNotNull('completed_at')
                ->where('failed_links', 0)
                ->whereNotNull('chunk_results')
                ->orderBy('id')
                ->limit($chunkSize)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $updated = BatchDomain::query()
                ->whereIn('id', $ids)
                ->update(['chunk_results' => null]);

            $pruned += $updated;
        } while ($ids->count() === $chunkSize);

        $this->info("Pruned chunk_results on {$pruned} batch domain(s).");

        return self::SUCCESS;
    }
}

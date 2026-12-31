<?php

namespace App\Services;

use App\Models\User;
use App\Models\WpBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Transactional WP batch create: WpBatch + wp_batch_domains + wp_links.
 * Called from WpBatchController::store. The controller fans out distribution.
 */
class CreateWpBatch
{
    public const MAX_PAIRS = 5000;

    public const MAX_CHUNKSIZE = 5000;

    /**
     * Persist a new WP batch and its domain/link rows. Does not dispatch jobs.
     *
     * @param  list<int>  $domainIds
     * @param  list<array{keyword: string, link: string}>  $pairs
     */
    public function handle(
        User $user,
        string $name,
        int $chunksize,
        ?string $description,
        array $domainIds,
        array $pairs,
    ): WpBatch {
        $totalLinks = count($pairs);
        $totalDomains = count($domainIds);
        $totalChunks = (int) ceil($totalLinks / $chunksize);
        $slug = $this->uniqueSlug($name);
        $now = now();

        return DB::transaction(function () use (
            $user,
            $name,
            $slug,
            $description,
            $chunksize,
            $totalLinks,
            $totalDomains,
            $totalChunks,
            $domainIds,
            $pairs,
            $now,
        ): WpBatch {
            $batch = WpBatch::query()->create([
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'chunksize' => $chunksize,
                'total_links' => $totalLinks,
                'total_domains' => $totalDomains,
                'processed_count' => 0,
                'success_count' => 0,
                'failed_count' => 0,
                'started_at' => null,
                'completed_at' => null,
                'user_id' => $user->id,
            ]);

            $batchDomainRows = array_map(fn (int $domainId): array => [
                'wp_batch_id' => $batch->id,
                'wp_domain_id' => $domainId,
                'user_id' => $user->id,
                'total_chunks' => $totalChunks,
                'completed_chunks' => 0,
                'failed_chunks' => 0,
                'total_links' => $totalLinks,
                'completed_links' => 0,
                'failed_links' => 0,
                'failed_links_chunks_data' => null,
                'attempts' => 0,
                'completed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $domainIds);

            foreach (array_chunk($batchDomainRows, 500) as $chunk) {
                DB::table('wp_batch_domains')->insert($chunk);
            }

            $linkRows = [];

            foreach ($pairs as $index => $pair) {
                $linkRows[] = [
                    'keyword' => $pair['keyword'],
                    'link' => $pair['link'],
                    'nofollow' => false,
                    'wp_batch_id' => $batch->id,
                    'user_id' => $user->id,
                    'chunk_id' => intdiv($index, $chunksize) + 1,
                    'extra_data' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($linkRows, 500) as $chunk) {
                DB::table('wp_links')->insert($chunk);
            }

            return $batch;
        });
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);

        if ($base === '') {
            $base = 'wp-batch';
        }

        $slug = $base;
        $suffix = 2;

        while (WpBatch::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}

<?php

namespace Tests\Feature;

use App\Models\BatchDomain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class PruneBatchDomainChunkResultsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_prunes_chunk_results_on_completed_zero_fail_domains_only(): void
    {
        $successDomain = BatchDomain::factory()->create([
            'failed_links' => 0,
            'completed_at' => now(),
            'chunk_results' => [
                '1' => ['success' => 2, 'failed' => 0],
            ],
        ]);

        $failedDomain = BatchDomain::factory()->create([
            'failed_links' => 1,
            'completed_at' => now(),
            'chunk_results' => [
                '1' => ['success' => 1, 'failed' => 0],
            ],
            'failed_links_chunks_data' => [
                '2' => ['reason' => 'Send attempts exhausted.'],
            ],
        ]);

        $openDomain = BatchDomain::factory()->create([
            'failed_links' => 0,
            'completed_at' => null,
            'chunk_results' => [
                '1' => ['success' => 1, 'failed' => 0],
            ],
        ]);

        $exitCode = Artisan::call('batches:prune-chunk-results');

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Pruned chunk_results on 1 batch domain(s).', Artisan::output());

        $this->assertNull($successDomain->fresh()->chunk_results);

        $failedResults = $failedDomain->fresh()->chunk_results;
        $this->assertSame(1, $failedResults['1']['success']);
        $this->assertSame(0, $failedResults['1']['failed']);

        $openResults = $openDomain->fresh()->chunk_results;
        $this->assertSame(1, $openResults['1']['success']);
        $this->assertSame(0, $openResults['1']['failed']);
    }
}

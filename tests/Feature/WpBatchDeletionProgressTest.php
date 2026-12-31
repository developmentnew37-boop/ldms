<?php

namespace Tests\Feature;

use App\Jobs\DeleteWpBatchFromDomain;
use App\Models\User;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpBatchLinkRemoval;
use App\Models\WpDomain;
use App\Models\WpLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WpBatchDeletionProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_remote_delete_start_sets_deletion_started_at_and_sites_total(): void
    {
        Queue::fake();
        $this->freezeTime();
        [$user, $batch] = $this->completedWipeBatch(2);

        $this->actingAs($user)
            ->deleteJson(route('admin.wp-batches.destroy', $batch), ['mode' => 'remote'])
            ->assertOk()
            ->assertJsonPath('batch.deletion_status', 'deleting_remote')
            ->assertJsonPath('batch.deletion_progress.sites_total', 2)
            ->assertJsonPath('batch.deletion_progress.sites_left', 2)
            ->assertJsonPath('batch.deletion_progress.waiting', 2)
            ->assertJsonPath('batch.deletion_progress.started_at', now()->utc()->toIso8601String());

        $batch->refresh();
        $this->assertNotNull($batch->deletion_started_at);
        $this->assertSame(2, $batch->deletion_sites_total);
        Queue::assertPushed(DeleteWpBatchFromDomain::class);
    }

    public function test_retry_remote_delete_keeps_original_deletion_started_at(): void
    {
        Queue::fake();
        $this->freezeTime();
        [$user, $batch] = $this->completedWipeBatch(1);
        $startedAt = now()->subHour();

        $batch->forceFill([
            'deletion_status' => 'remote_failed',
            'deletion_started_at' => $startedAt,
            'deletion_sites_total' => 1,
        ])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 5,
        ]);

        $this->travel(10)->minutes();

        $this->actingAs($user)
            ->postJson(route('admin.wp-batches.retry-remote-delete', $batch))
            ->assertOk()
            ->assertJsonPath('batch.deletion_status', 'deleting_remote');

        $this->assertSame(
            $startedAt->clone()->utc()->toIso8601String(),
            $batch->fresh()->deletion_started_at?->clone()->utc()->toIso8601String(),
        );
    }

    public function test_show_json_counts_exclusive_leftover_buckets(): void
    {
        $this->freezeTime();
        [$user, $batch, $domains] = $this->completedWipeBatch(7);
        $nextAttempt = now()->addMinutes(8);

        $batch->forceFill([
            'deletion_status' => 'deleting_remote',
            'deletion_started_at' => now()->subMinutes(12),
            'deletion_sites_total' => 7,
        ])->save();

        $states = [
            ['remote_delete_status' => 'failed', 'remote_delete_error' => 'Invalid API key.', 'next_attempt_at' => null],
            ['remote_delete_status' => 'running', 'remote_delete_error' => 'The remote host is under resource pressure.', 'next_attempt_at' => null],
            ['remote_delete_status' => 'pending', 'remote_delete_error' => 'The remote host is under resource pressure. (HTTP 429)', 'next_attempt_at' => $nextAttempt],
            ['remote_delete_status' => 'pending', 'remote_delete_error' => 'The connection timed out.', 'next_attempt_at' => $nextAttempt],
            ['remote_delete_status' => 'pending', 'remote_delete_error' => 'The remote site returned a server error. (HTTP 508)', 'next_attempt_at' => $nextAttempt],
            ['remote_delete_status' => 'pending', 'remote_delete_error' => null, 'next_attempt_at' => $nextAttempt],
            ['remote_delete_status' => 'pending', 'remote_delete_error' => null, 'next_attempt_at' => null],
        ];

        foreach ($domains as $index => $domain) {
            WpBatchDomain::query()
                ->where('wp_batch_id', $batch->id)
                ->where('wp_domain_id', $domain->id)
                ->update([
                    'remote_delete_expected' => 1,
                    ...$states[$index],
                ]);
        }

        $this->actingAs($user)
            ->getJson(route('admin.wp-batches.show', $batch))
            ->assertOk()
            ->assertJsonPath('batch.deletion_progress.sites_total', 7)
            ->assertJsonPath('batch.deletion_progress.sites_done', 0)
            ->assertJsonPath('batch.deletion_progress.sites_left', 7)
            ->assertJsonPath('batch.deletion_progress.failed', 1)
            ->assertJsonPath('batch.deletion_progress.running', 1)
            ->assertJsonPath('batch.deletion_progress.host_pressure', 1)
            ->assertJsonPath('batch.deletion_progress.offline', 1)
            ->assertJsonPath('batch.deletion_progress.soft_error', 1)
            ->assertJsonPath('batch.deletion_progress.retry_wait', 1)
            ->assertJsonPath('batch.deletion_progress.waiting', 1)
            ->assertJsonPath(
                'batch.deletion_progress.summary',
                '0 of 7 sites done · 7 left · 1 waiting · 1 running · 1 retry wait · 1 host pressure · 1 offline · 1 soft error · 1 failed',
            );
    }

    public function test_link_removal_progress_counts_unique_domains(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'completed_at' => now(),
            'total_links' => 2,
            'total_domains' => 2,
            'deletion_status' => 'removing_links',
            'deletion_started_at' => now(),
            'deletion_sites_total' => 2,
        ]);
        $domainA = WpDomain::factory()->for($user)->create();
        $domainB = WpDomain::factory()->for($user)->create();
        $linkA = WpLink::factory()->for($user)->create(['wp_batch_id' => $batch->id]);
        $linkB = WpLink::factory()->for($user)->create(['wp_batch_id' => $batch->id]);

        foreach ([$domainA, $domainB] as $domain) {
            WpBatchDomain::factory()->create([
                'wp_batch_id' => $batch->id,
                'wp_domain_id' => $domain->id,
                'user_id' => $user->id,
                'total_links' => 2,
                'completed_links' => 2,
                'completed_at' => now(),
            ]);
        }

        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $linkA->id,
            'wp_domain_id' => $domainA->id,
            'status' => 'succeeded',
            'attempts' => 1,
        ]);
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $linkB->id,
            'wp_domain_id' => $domainA->id,
            'status' => 'pending',
            'attempts' => 0,
        ]);
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $linkA->id,
            'wp_domain_id' => $domainB->id,
            'status' => 'succeeded',
            'attempts' => 1,
        ]);
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $linkB->id,
            'wp_domain_id' => $domainB->id,
            'status' => 'succeeded',
            'attempts' => 1,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.wp-batches.show', $batch))
            ->assertOk()
            ->assertJsonPath('batch.deletion_progress.sites_total', 2)
            ->assertJsonPath('batch.deletion_progress.sites_done', 1)
            ->assertJsonPath('batch.deletion_progress.sites_left', 1)
            ->assertJsonPath('batch.deletion_progress.waiting', 1)
            ->assertJsonPath('batch.deletion_progress.failed', 0);
    }

    public function test_cancel_remote_delete_clears_start_and_sites_total(): void
    {
        [$user, $batch] = $this->completedWipeBatch(1);
        $batch->forceFill([
            'deletion_status' => 'deleting_remote',
            'deletion_started_at' => now(),
            'deletion_sites_total' => 1,
        ])->save();

        $this->actingAs($user)
            ->postJson(route('admin.wp-batches.cancel-remote-delete', $batch))
            ->assertOk()
            ->assertJsonPath('batch.deletion_status', null)
            ->assertJsonPath('batch.deletion_progress', null);

        $batch->refresh();
        $this->assertNull($batch->deletion_started_at);
        $this->assertNull($batch->deletion_sites_total);
    }

    public function test_batches_index_drawer_contains_deletion_started_markup(): void
    {
        [$user] = $this->completedWipeBatch(1);

        $this->actingAs($user)
            ->get(route('admin.wp-batches.index'))
            ->assertOk()
            ->assertSee('Deletion started', false)
            ->assertSee('deletion_progress', false);
    }

    public function test_analysis_banner_shows_deletion_started_and_summary(): void
    {
        [$user, $batch] = $this->completedWipeBatch(1);
        $batch->forceFill([
            'deletion_status' => 'deleting_remote',
            'deletion_started_at' => now(),
            'deletion_sites_total' => 1,
        ])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
        ]);

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', $batch))
            ->assertOk()
            ->assertSee('Deletion started', false)
            ->assertSee('0 of 1 sites done', false);
    }

    public function test_completed_batch_analysis_renders_with_null_deletion_progress(): void
    {
        [$user, $batch] = $this->completedWipeBatch(1);

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', $batch))
            ->assertOk()
            ->assertSee('deletionProgress: null', false);
    }

    public function test_finished_wipe_analysis_keeps_remote_delete_summary_without_deletion_progress(): void
    {
        [$user, $batch] = $this->completedWipeBatch(1);
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'succeeded',
            'remote_delete_expected' => 1,
            'remote_deleted_count' => 1,
        ]);

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', $batch))
            ->assertOk()
            ->assertSee('deletionProgress: null', false)
            ->assertSee('Remote delete summary', false)
            ->assertSee('Remote wipe', false)
            ->assertSee('Links deleted', false)
            ->assertSee('Remote wiped: 1', false);
    }

    public function test_domain_removal_keeps_original_sites_total_after_a_site_detaches(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'completed_at' => now(),
            'total_links' => 1,
            'total_domains' => 2,
            'deletion_status' => 'removing_domains',
            'deletion_started_at' => now(),
            'deletion_sites_total' => 2,
        ]);
        $keep = WpDomain::factory()->for($user)->create();
        $stillRemoving = WpDomain::factory()->for($user)->create();

        WpBatchDomain::factory()->create([
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $keep->id,
            'user_id' => $user->id,
            'completed_links' => 1,
            'completed_at' => now(),
            'remote_delete_status' => null,
        ]);
        WpBatchDomain::factory()->create([
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $stillRemoving->id,
            'user_id' => $user->id,
            'completed_links' => 1,
            'completed_at' => now(),
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.wp-batches.show', $batch))
            ->assertOk()
            ->assertJsonPath('batch.deletion_progress.sites_total', 2)
            ->assertJsonPath('batch.deletion_progress.sites_done', 1)
            ->assertJsonPath('batch.deletion_progress.sites_left', 1)
            ->assertJsonPath('batch.deletion_progress.waiting', 1);
    }

    /**
     * @return array{0: User, 1: WpBatch, 2: list<WpDomain>}
     */
    private function completedWipeBatch(int $domainCount): array
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'completed_at' => now(),
            'started_at' => now(),
            'total_links' => 1,
            'total_domains' => $domainCount,
            'processed_count' => $domainCount,
            'success_count' => $domainCount,
            'failed_count' => 0,
        ]);

        $domains = [];

        for ($i = 0; $i < $domainCount; $i++) {
            $domain = WpDomain::factory()->for($user)->create();
            WpBatchDomain::factory()->create([
                'wp_batch_id' => $batch->id,
                'wp_domain_id' => $domain->id,
                'user_id' => $user->id,
                'total_links' => 1,
                'completed_links' => 1,
                'failed_links' => 0,
                'completed_at' => now(),
            ]);
            $domains[] = $domain;
        }

        return [$user, $batch->fresh(), $domains];
    }
}

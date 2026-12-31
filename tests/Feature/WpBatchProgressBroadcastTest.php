<?php

namespace Tests\Feature;

use App\Events\WpBatchProgressUpdated;
use App\Jobs\FlushWpBatchProgressBroadcasts;
use App\Models\User;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpDomain;
use App\Models\WpLink;
use App\Services\RecordWpBatchDomainChunkResult;
use App\Support\CoalesceWpBatchProgressUpdates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WpBatchProgressBroadcastTest extends TestCase
{
    use RefreshDatabase;

    public function test_coalesce_schedules_flush_on_wp_broadcasts_queue(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'total_links' => 10,
            'total_domains' => 2,
            'processed_count' => 4,
            'success_count' => 3,
            'failed_count' => 1,
            'started_at' => now(),
        ]);

        Queue::fake();

        app(CoalesceWpBatchProgressUpdates::class)->push((int) $batch->id);

        Queue::assertPushedOn('wp-broadcasts', FlushWpBatchProgressBroadcasts::class);
        Queue::assertPushed(FlushWpBatchProgressBroadcasts::class, function (FlushWpBatchProgressBroadcasts $job) use ($user): bool {
            return $job->userId === (int) $user->id;
        });
        Queue::assertPushed(FlushWpBatchProgressBroadcasts::class, function (FlushWpBatchProgressBroadcasts $job): bool {
            return $job->userId === null;
        });
    }

    public function test_flush_pulls_unique_batch_ids_and_broadcasts_progress(): void
    {
        $user = User::factory()->create();
        $first = WpBatch::factory()->for($user)->create([
            'name' => 'First batch',
            'total_links' => 5,
            'total_domains' => 1,
            'processed_count' => 2,
            'success_count' => 2,
            'failed_count' => 0,
            'started_at' => now(),
        ]);
        $second = WpBatch::factory()->for($user)->create([
            'name' => 'Second batch',
            'total_links' => 8,
            'total_domains' => 1,
            'processed_count' => 8,
            'success_count' => 6,
            'failed_count' => 2,
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        Queue::fake();

        $coalesce = app(CoalesceWpBatchProgressUpdates::class);
        $coalesce->push((int) $first->id);
        $first->forceFill(['processed_count' => 4, 'success_count' => 4])->save();
        $coalesce->push((int) $first->id);
        $coalesce->push((int) $second->id);

        $ids = $coalesce->pullIds((int) $user->id);

        $this->assertCount(2, $ids);
        $this->assertEqualsCanonicalizing([(int) $first->id, (int) $second->id], $ids);

        $coalesce->push((int) $first->id);
        $coalesce->push((int) $second->id);

        Event::fake([WpBatchProgressUpdated::class]);

        (new FlushWpBatchProgressBroadcasts((int) $user->id))->handle($coalesce);

        Event::assertDispatched(WpBatchProgressUpdated::class, function (WpBatchProgressUpdated $event) use ($user, $first, $second): bool {
            if ($event->userId !== (int) $user->id || count($event->batches) !== 2) {
                return false;
            }

            $byId = collect($event->batches)->keyBy('id');

            return (int) $byId[$first->id]['processed_count'] === 4
                && (int) $byId[$first->id]['success_count'] === 4
                && $byId[$first->id]['status'] === 'Processing'
                && ! array_key_exists('owner', $byId[$first->id])
                && (int) $byId[$second->id]['processed_count'] === 8
                && $byId[$second->id]['status'] === 'Completed with failures';
        });
    }

    public function test_admin_flush_includes_owner_name(): void
    {
        $user = User::factory()->create(['name' => 'Batch Owner']);
        $batch = WpBatch::factory()->for($user)->create([
            'total_links' => 3,
            'total_domains' => 1,
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
            'started_at' => now(),
        ]);

        Queue::fake();
        Event::fake([WpBatchProgressUpdated::class]);

        $coalesce = app(CoalesceWpBatchProgressUpdates::class);
        $coalesce->push((int) $batch->id);

        (new FlushWpBatchProgressBroadcasts(null))->handle($coalesce);

        Event::assertDispatched(WpBatchProgressUpdated::class, function (WpBatchProgressUpdated $event): bool {
            return $event->userId === null
                && count($event->batches) === 1
                && ($event->batches[0]['owner'] ?? null) === 'Batch Owner';
        });
    }

    public function test_flush_includes_can_retry_failed_flag(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'total_links' => 1,
            'total_domains' => 1,
            'processed_count' => 1,
            'success_count' => 0,
            'failed_count' => 1,
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        Queue::fake();
        Event::fake([WpBatchProgressUpdated::class]);

        $coalesce = app(CoalesceWpBatchProgressUpdates::class);
        $coalesce->push((int) $batch->id);

        (new FlushWpBatchProgressBroadcasts((int) $user->id))->handle($coalesce);

        Event::assertDispatched(WpBatchProgressUpdated::class, function (WpBatchProgressUpdated $event) use ($batch): bool {
            $row = collect($event->batches)->firstWhere('id', (int) $batch->id);

            return is_array($row)
                && array_key_exists('can_retry_failed', $row)
                && $row['can_retry_failed'] === false;
        });
    }

    public function test_recording_a_chunk_schedules_progress_broadcast(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'total_links' => 1,
            'total_domains' => 1,
            'started_at' => now(),
        ]);
        $domain = WpDomain::factory()->for($user)->create();
        $batchDomain = WpBatchDomain::factory()->create([
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_chunks' => 1,
            'total_links' => 1,
        ]);
        WpLink::factory()->create([
            'keyword' => 'alpha',
            'link' => 'https://example.test/a',
            'nofollow' => false,
            'wp_batch_id' => $batch->id,
            'user_id' => $user->id,
            'chunk_id' => 1,
        ]);

        app(RecordWpBatchDomainChunkResult::class)->recordSuccess($batchDomain, 1, 1, 0);

        Queue::assertPushedOn('wp-broadcasts', FlushWpBatchProgressBroadcasts::class);
    }
}

<?php

namespace Tests\Feature;

use App\Events\BatchProgressUpdated;
use App\Jobs\FlushBatchProgressBroadcasts;
use App\Models\Batch;
use App\Models\User;
use App\Support\CoalesceBatchProgressUpdates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BatchProgressBroadcastTest extends TestCase
{
    use RefreshDatabase;

    public function test_coalesce_schedules_flush_on_broadcasts_queue(): void
    {
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'total_links' => 10,
            'total_domains' => 2,
            'processed_count' => 4,
            'success_count' => 3,
            'failed_count' => 1,
            'started_at' => now(),
        ]);

        Queue::fake();

        app(CoalesceBatchProgressUpdates::class)->push((int) $batch->id);

        Queue::assertPushedOn('broadcasts', FlushBatchProgressBroadcasts::class);
        Queue::assertPushed(FlushBatchProgressBroadcasts::class, function (FlushBatchProgressBroadcasts $job) use ($user): bool {
            return $job->userId === (int) $user->id;
        });
        Queue::assertPushed(FlushBatchProgressBroadcasts::class, function (FlushBatchProgressBroadcasts $job): bool {
            return $job->userId === null;
        });
    }

    public function test_flush_pulls_unique_batch_ids_and_broadcasts_progress(): void
    {
        $user = User::factory()->create();
        $first = Batch::factory()->for($user)->create([
            'name' => 'First batch',
            'total_links' => 5,
            'total_domains' => 1,
            'processed_count' => 2,
            'success_count' => 2,
            'failed_count' => 0,
            'started_at' => now(),
        ]);
        $second = Batch::factory()->for($user)->create([
            'name' => 'Second batch',
            'total_links' => 8,
            'total_domains' => 1,
            'processed_count' => 8,
            'success_count' => 6,
            'failed_count' => 2,
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        // Sync queue would run delayed flush immediately and empty the buffer.
        Queue::fake();

        $coalesce = app(CoalesceBatchProgressUpdates::class);
        $coalesce->push((int) $first->id);
        $first->forceFill(['processed_count' => 4, 'success_count' => 4])->save();
        $coalesce->push((int) $first->id);
        $coalesce->push((int) $second->id);

        $ids = $coalesce->pullIds((int) $user->id);

        $this->assertCount(2, $ids);
        $this->assertEqualsCanonicalizing([(int) $first->id, (int) $second->id], $ids);

        $coalesce->push((int) $first->id);
        $coalesce->push((int) $second->id);

        Event::fake([BatchProgressUpdated::class]);

        (new FlushBatchProgressBroadcasts((int) $user->id))->handle($coalesce);

        Event::assertDispatched(BatchProgressUpdated::class, function (BatchProgressUpdated $event) use ($user, $first, $second): bool {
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
        $batch = Batch::factory()->for($user)->create([
            'total_links' => 3,
            'total_domains' => 1,
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
            'started_at' => now(),
        ]);

        Queue::fake();
        Event::fake([BatchProgressUpdated::class]);

        $coalesce = app(CoalesceBatchProgressUpdates::class);
        $coalesce->push((int) $batch->id);

        (new FlushBatchProgressBroadcasts(null))->handle($coalesce);

        Event::assertDispatched(BatchProgressUpdated::class, function (BatchProgressUpdated $event): bool {
            return $event->userId === null
                && count($event->batches) === 1
                && ($event->batches[0]['owner'] ?? null) === 'Batch Owner';
        });
    }

    public function test_flush_includes_can_retry_failed_flag(): void
    {
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'total_links' => 1,
            'total_domains' => 1,
            'processed_count' => 1,
            'success_count' => 0,
            'failed_count' => 1,
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        Queue::fake();
        Event::fake([BatchProgressUpdated::class]);

        $coalesce = app(CoalesceBatchProgressUpdates::class);
        $coalesce->push((int) $batch->id);

        (new FlushBatchProgressBroadcasts((int) $user->id))->handle($coalesce);

        Event::assertDispatched(BatchProgressUpdated::class, function (BatchProgressUpdated $event) use ($batch): bool {
            $row = collect($event->batches)->firstWhere('id', (int) $batch->id);

            return is_array($row)
                && array_key_exists('can_retry_failed', $row)
                && $row['can_retry_failed'] === false;
        });
    }
}

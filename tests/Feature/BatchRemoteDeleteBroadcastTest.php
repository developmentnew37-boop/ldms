<?php

namespace Tests\Feature;

use App\Events\BatchRemoteDeleteUpdated;
use App\Jobs\FlushBatchRemoteDeleteBroadcasts;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\BatchLinkRemoval;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\Link;
use App\Models\User;
use App\Support\CoalesceBatchRemoteDeleteUpdates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BatchRemoteDeleteBroadcastTest extends TestCase
{
    use RefreshDatabase;

    public function test_coalesce_schedules_flush_on_broadcasts_queue(): void
    {
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'deletion_status' => 'deleting_remote',
        ]);

        Queue::fake();

        app(CoalesceBatchRemoteDeleteUpdates::class)->push((int) $batch->id);

        Queue::assertPushedOn('broadcasts', FlushBatchRemoteDeleteBroadcasts::class);
        Queue::assertPushed(FlushBatchRemoteDeleteBroadcasts::class, function (FlushBatchRemoteDeleteBroadcasts $job) use ($user): bool {
            return $job->userId === (int) $user->id;
        });
        Queue::assertPushed(FlushBatchRemoteDeleteBroadcasts::class, function (FlushBatchRemoteDeleteBroadcasts $job): bool {
            return $job->userId === null;
        });
    }

    public function test_flush_broadcasts_living_remote_delete_payload(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create(['name' => 'Wipe Owner']);
        $batch = Batch::factory()->for($user)->create([
            'deletion_status' => 'deleting_remote',
            'completed_at' => now(),
            'total_domains' => 1,
        ]);
        $domain = Domain::factory()->for($user)->create([
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);
        $nextAttemptAt = now()->addMinutes(4);

        BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_links' => 10,
            'completed_links' => 10,
            'failed_links' => 0,
            'total_chunks' => 1,
            'completed_chunks' => 1,
            'failed_chunks' => 0,
            'remote_delete_status' => 'running',
            'remote_delete_expected' => 10,
            'remote_deleted_count' => 3,
            'remote_delete_attempts' => 1,
            'next_attempt_at' => $nextAttemptAt,
            'completed_at' => now(),
        ]);

        Queue::fake();
        Event::fake([BatchRemoteDeleteUpdated::class]);

        $coalesce = app(CoalesceBatchRemoteDeleteUpdates::class);
        $coalesce->push((int) $batch->id, (int) $domain->id);

        (new FlushBatchRemoteDeleteBroadcasts((int) $user->id))->handle($coalesce);

        Event::assertDispatched(BatchRemoteDeleteUpdated::class, function (BatchRemoteDeleteUpdated $event) use ($user, $batch, $domain): bool {
            if ($event->userId !== (int) $user->id || count($event->batches) !== 1) {
                return false;
            }

            $payload = $event->batches[0];
            $wipeDomain = $payload['remote_delete']['domains'][0] ?? null;

            return (int) $payload['id'] === (int) $batch->id
                && ($payload['removed'] ?? true) === false
                && $payload['deletion_status'] === 'deleting_remote'
                && ($payload['remote_delete']['domains_done'] ?? null) === 0
                && ($payload['remote_delete']['domains_total'] ?? null) === 1
                && ($payload['remote_delete']['deleted_sum'] ?? null) === 3
                && ($payload['remote_delete']['expected_sum'] ?? null) === 10
                && ($payload['remote_delete']['domains_partial'] ?? false) === true
                && is_array($payload['deletion_progress'] ?? null)
                && array_key_exists('started_at', $payload['deletion_progress'])
                && array_key_exists('sites_left', $payload['deletion_progress'])
                && array_key_exists('summary', $payload['deletion_progress'])
                && ! array_key_exists('owner', $payload)
                && is_array($wipeDomain)
                && (int) ($wipeDomain['id'] ?? 0) === (int) $domain->id
                && array_key_exists('next_attempt_at', $wipeDomain)
                && $wipeDomain['next_attempt_at'] !== null
                && ($wipeDomain['can_retry_remote_delete'] ?? false) === true
                && array_key_exists('can_force_abandon_remote_delete', $wipeDomain);
        });
    }

    public function test_flush_caps_deleted_sum_to_expected_per_domain(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'deletion_status' => 'deleting_remote',
            'completed_at' => now(),
            'total_domains' => 1,
        ]);
        $domain = Domain::factory()->for($user)->create([
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);
        BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_links' => 4,
            'completed_links' => 4,
            'failed_links' => 0,
            'total_chunks' => 1,
            'completed_chunks' => 1,
            'failed_chunks' => 0,
            'remote_delete_status' => 'succeeded',
            'remote_delete_expected' => 4,
            'remote_deleted_count' => 58,
            'remote_delete_attempts' => 1,
            'completed_at' => now(),
        ]);

        Queue::fake();
        Event::fake([BatchRemoteDeleteUpdated::class]);

        $coalesce = app(CoalesceBatchRemoteDeleteUpdates::class);
        $coalesce->push((int) $batch->id, (int) $domain->id);

        (new FlushBatchRemoteDeleteBroadcasts((int) $user->id))->handle($coalesce);

        Event::assertDispatched(BatchRemoteDeleteUpdated::class, function (BatchRemoteDeleteUpdated $event) use ($batch): bool {
            $payload = $event->batches[0] ?? null;
            $wipeDomain = $payload['remote_delete']['domains'][0] ?? null;

            return $payload !== null
                && (int) $payload['id'] === (int) $batch->id
                && ($payload['remote_delete']['deleted_sum'] ?? null) === 4
                && ($payload['remote_delete']['expected_sum'] ?? null) === 4
                && ($payload['remote_delete']['remaining_sum'] ?? null) === 0
                && ($payload['remote_delete']['domains_partial'] ?? false) === true
                && is_array($wipeDomain)
                && ($wipeDomain['deleted_count'] ?? null) === 4
                && ($wipeDomain['expected'] ?? null) === 4;
        });
    }

    public function test_flush_without_dirty_domain_omits_domain_rows(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'deletion_status' => 'deleting_remote',
            'completed_at' => now(),
            'total_domains' => 1,
        ]);
        $domain = Domain::factory()->for($user)->create([
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);
        BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_links' => 4,
            'completed_links' => 4,
            'failed_links' => 0,
            'total_chunks' => 1,
            'completed_chunks' => 1,
            'failed_chunks' => 0,
            'remote_delete_status' => 'running',
            'remote_delete_expected' => 4,
            'remote_deleted_count' => 1,
            'remote_delete_attempts' => 1,
            'completed_at' => now(),
        ]);

        Queue::fake();
        Event::fake([BatchRemoteDeleteUpdated::class]);

        $coalesce = app(CoalesceBatchRemoteDeleteUpdates::class);
        $coalesce->push((int) $batch->id);

        (new FlushBatchRemoteDeleteBroadcasts((int) $user->id))->handle($coalesce);

        Event::assertDispatched(BatchRemoteDeleteUpdated::class, function (BatchRemoteDeleteUpdated $event) use ($batch): bool {
            $payload = $event->batches[0] ?? null;

            return $payload !== null
                && (int) $payload['id'] === (int) $batch->id
                && ($payload['remote_delete']['deleted_sum'] ?? null) === 1
                && ($payload['remote_delete']['domains_partial'] ?? false) === true
                && ($payload['remote_delete']['domains'] ?? null) === [];
        });
    }

    public function test_flush_includes_link_removal_summary(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'deletion_status' => 'removing_links',
            'completed_at' => now(),
        ]);
        $domain = Domain::factory()->for($user)->create([
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);
        $link = Link::factory()->for($batch)->create();
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'running',
            'attempts' => 1,
        ]);

        Queue::fake();
        Event::fake([BatchRemoteDeleteUpdated::class]);

        $coalesce = app(CoalesceBatchRemoteDeleteUpdates::class);
        $coalesce->push((int) $batch->id);

        (new FlushBatchRemoteDeleteBroadcasts((int) $user->id))->handle($coalesce);

        Event::assertDispatched(BatchRemoteDeleteUpdated::class, function (BatchRemoteDeleteUpdated $event) use ($batch): bool {
            $payload = $event->batches[0] ?? null;

            return $payload !== null
                && (int) $payload['id'] === (int) $batch->id
                && $payload['deletion_status'] === 'removing_links'
                && ($payload['link_removal']['running'] ?? null) === 1
                && ($payload['has_active_link_removal'] ?? false) === true;
        });
    }

    public function test_flush_broadcasts_removed_tombstone(): void
    {
        $user = User::factory()->create();
        $batchId = 99;

        Queue::fake();
        Event::fake([BatchRemoteDeleteUpdated::class]);

        $coalesce = app(CoalesceBatchRemoteDeleteUpdates::class);
        $coalesce->pushRemoved($batchId, (int) $user->id);

        (new FlushBatchRemoteDeleteBroadcasts((int) $user->id))->handle($coalesce);

        Event::assertDispatched(BatchRemoteDeleteUpdated::class, function (BatchRemoteDeleteUpdated $event) use ($user, $batchId): bool {
            return $event->userId === (int) $user->id
                && count($event->batches) === 1
                && (int) $event->batches[0]['id'] === $batchId
                && ($event->batches[0]['removed'] ?? false) === true;
        });
    }

    public function test_flush_splits_large_remote_delete_payloads_across_events(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'deletion_status' => 'deleting_remote',
            'completed_at' => now(),
            'total_domains' => 60,
        ]);
        $domainIds = [];

        for ($index = 0; $index < 60; $index++) {
            $domain = Domain::factory()->for($user)->create([
                'category_id' => $category->id,
                'group_id' => $group->id,
            ]);
            BatchDomain::factory()->create([
                'batch_id' => $batch->id,
                'domain_id' => $domain->id,
                'user_id' => $user->id,
                'total_links' => 4,
                'completed_links' => 4,
                'failed_links' => 0,
                'total_chunks' => 1,
                'completed_chunks' => 1,
                'failed_chunks' => 0,
                'remote_delete_status' => 'running',
                'remote_delete_expected' => 4,
                'remote_deleted_count' => 1,
                'remote_delete_attempts' => 1,
                'completed_at' => now(),
            ]);
            $domainIds[] = (int) $domain->id;
        }

        Queue::fake();
        Event::fake([BatchRemoteDeleteUpdated::class]);

        $coalesce = app(CoalesceBatchRemoteDeleteUpdates::class);

        foreach ($domainIds as $domainId) {
            $coalesce->push((int) $batch->id, $domainId);
        }

        (new FlushBatchRemoteDeleteBroadcasts((int) $user->id))->handle($coalesce);

        $events = Event::dispatched(BatchRemoteDeleteUpdated::class);
        $broadcastDomainIds = [];

        $this->assertGreaterThan(1, $events->count());

        foreach ($events as $dispatched) {
            $event = $dispatched[0];
            $payload = $event->batches[0] ?? null;
            $encoded = json_encode($event->broadcastWith());

            $this->assertInstanceOf(BatchRemoteDeleteUpdated::class, $event);
            $this->assertIsArray($payload);
            $this->assertIsString($encoded);
            $this->assertLessThanOrEqual(7000, strlen($encoded));
            $this->assertSame((int) $batch->id, (int) $payload['id']);
            $this->assertTrue($payload['remote_delete']['domains_partial'] ?? false);

            foreach ($payload['remote_delete']['domains'] ?? [] as $domain) {
                $broadcastDomainIds[] = (int) ($domain['id'] ?? 0);
            }
        }

        sort($domainIds);
        sort($broadcastDomainIds);

        $this->assertSame($domainIds, $broadcastDomainIds);
    }

    public function test_admin_flush_includes_owner_name(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create(['name' => 'Wipe Owner']);
        $batch = Batch::factory()->for($user)->create([
            'deletion_status' => 'remote_failed',
            'completed_at' => now(),
        ]);
        $domain = Domain::factory()->for($user)->create([
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);
        BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_links' => 5,
            'completed_links' => 5,
            'failed_links' => 0,
            'total_chunks' => 1,
            'completed_chunks' => 1,
            'failed_chunks' => 0,
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 5,
            'remote_deleted_count' => 0,
            'remote_delete_attempts' => 5,
            'remote_delete_error' => 'failed',
            'completed_at' => now(),
        ]);

        Queue::fake();
        Event::fake([BatchRemoteDeleteUpdated::class]);

        $coalesce = app(CoalesceBatchRemoteDeleteUpdates::class);
        $coalesce->push((int) $batch->id);

        (new FlushBatchRemoteDeleteBroadcasts(null))->handle($coalesce);

        Event::assertDispatched(BatchRemoteDeleteUpdated::class, function (BatchRemoteDeleteUpdated $event): bool {
            return $event->userId === null
                && count($event->batches) === 1
                && ($event->batches[0]['owner'] ?? null) === 'Wipe Owner';
        });
    }

    /**
     * @return array{0: Category, 1: Group}
     */
    private function defaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);
        $category = Category::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
        ]);
        $group = Group::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
            'total_domains' => 0,
        ]);

        return [$category, $group];
    }
}

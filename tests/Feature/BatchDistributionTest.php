<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\ContinueDistributeBatchToDomain;
use App\Jobs\DispatchBatchDistribution;
use App\Jobs\DispatchFailedBatchDomainRetries;
use App\Jobs\DistributeBatchToDomain;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Services\RecordBatchDomainChunkResult;
use App\Support\GroupConcurrencyLimiter;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BatchDistributionTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_a_batch_dispatches_distribution_fan_out(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Send now',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated()
            ->assertJsonPath('batch.status', 'Processing');

        $batch = Batch::query()->firstOrFail();
        $this->assertNotNull($batch->started_at);

        Queue::assertPushed(
            DispatchBatchDistribution::class,
            fn (DispatchBatchDistribution $job): bool => $job->batchId === $batch->id && $job->queue === 'batch-distribution',
        );
    }

    public function test_dispatch_job_enqueues_one_job_per_domain(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $first = $this->domainFor($user, $category, $group, [
            'name' => 'one.example.test',
            'api_url' => 'https://one.example.test/api/status',
        ]);
        $second = $this->domainFor($user, $category, $group, [
            'name' => 'two.example.test',
            'api_url' => 'https://two.example.test/api/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Two domains',
            'chunksize' => 100,
            'domain_ids' => [$first->id, $second->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        // Run the fan-out job while keeping domain workers faked.
        Queue::fake([DistributeBatchToDomain::class]);
        (new DispatchBatchDistribution($batch->id))->handle();

        Queue::assertPushed(DistributeBatchToDomain::class, 2);
        Queue::assertPushed(
            DistributeBatchToDomain::class,
            fn (DistributeBatchToDomain $job): bool => $job->batchId === $batch->id && $job->domainId === $first->id,
        );
        Queue::assertPushed(
            DistributeBatchToDomain::class,
            fn (DistributeBatchToDomain $job): bool => $job->batchId === $batch->id && $job->domainId === $second->id,
        );
    }

    public function test_domain_job_posts_hidden_links_and_updates_counters(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Happy path',
            'chunksize' => 2,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        Http::preventStrayRequests();
        Http::fake([
            'https://aangankrafts.shop/api/hidden-links' => Http::response([
                'status' => true,
                'payload' => [
                    ['link_id' => 11, 'status' => 'success'],
                    ['link_id' => 12, 'status' => 'success'],
                ],
                'success' => 2,
                'failed' => 0,
                'batch_id' => $batch->id,
                'chunk_id' => 1,
            ], 201),
        ]);

        $this->bindPublicHostResolver();
        $this->runDistribute($batch->id, $domain->id);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://aangankrafts.shop/api/hidden-links'
            && $request->hasHeader('Authorization', 'Bearer secret-key')
            && $request['batch_id'] === $batch->id
            && $request['domain_id'] === $domain->id
            && $request['chunk_id'] === 1
            && count($request['payload']) === 2);

        $batchDomain = BatchDomain::query()->where('domain_id', $domain->id)->firstOrFail();
        $this->assertSame(1, $batchDomain->completed_chunks);
        $this->assertSame(2, $batchDomain->completed_links);
        $this->assertNotNull($batchDomain->completed_at);
        $this->assertNull($batchDomain->chunk_results);

        $batch->refresh();
        $this->assertSame(2, $batch->success_count);
        $this->assertSame(2, $batch->processed_count);
        $this->assertNotNull($batch->completed_at);
    }

    public function test_record_success_stores_slim_chunk_stamp_while_domain_open(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Slim stamp',
            'chunksize' => 1,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batchDomain = BatchDomain::query()->where('domain_id', $domain->id)->firstOrFail();

        app(RecordBatchDomainChunkResult::class)->recordSuccess(
            $batchDomain,
            1,
            1,
            0,
        );

        $batchDomain->refresh();
        $this->assertNull($batchDomain->completed_at);
        $this->assertSame(1, $batchDomain->chunk_results['1']['success']);
        $this->assertSame(0, $batchDomain->chunk_results['1']['failed']);
        $this->assertArrayNotHasKey('remote', $batchDomain->chunk_results['1']);
    }

    public function test_401_fails_domain_without_retrying(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Bad key',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links' => Http::response(['message' => 'Unauthorized'], 401),
        ]);
        $this->bindPublicHostResolver();
        $this->runDistribute($batch->id, $domain->id);

        $batchDomain = BatchDomain::query()->where('domain_id', $domain->id)->firstOrFail();
        $this->assertSame(1, $batchDomain->attempts);
        $this->assertSame(1, $batchDomain->failed_chunks);
        $this->assertSame(1, $batchDomain->failed_links);
        $this->assertNotNull($batchDomain->completed_at);
        $this->assertSame('Invalid API key.', $batchDomain->last_error);
        $this->assertNull($batchDomain->next_attempt_at);
        $this->assertSame(1, $batch->refresh()->failed_count);
    }

    public function test_508_persists_last_error_and_next_attempt_at(): void
    {
        Queue::fake();
        $this->freezeTime();

        config(['batch_distribution.host_pressure_backoff' => [60, 120, 300, 600]]);

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Host pressure',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links' => Http::response(['message' => 'Loop detected'], 508),
        ]);
        $this->bindPublicHostResolver();
        $this->runDistribute($batch->id, $domain->id);

        $batchDomain = BatchDomain::query()->where('domain_id', $domain->id)->firstOrFail();
        $this->assertSame(1, $batchDomain->attempts);
        $this->assertNull($batchDomain->completed_at);
        $this->assertSame('The remote host is under resource pressure. (HTTP 508)', $batchDomain->last_error);
        $this->assertNotNull($batchDomain->next_attempt_at);
        $this->assertEqualsWithDelta(
            now()->addSeconds(60)->getTimestamp(),
            $batchDomain->next_attempt_at->getTimestamp(),
            1,
        );
    }

    public function test_failed_retry_fan_out_dispatches_domain_jobs(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);

        $batch = Batch::factory()->create([
            'started_at' => now(),
            'paused_at' => null,
        ]);

        [$first, $second] = BatchDomain::factory()->count(2)->create(['batch_id' => $batch->id])->pluck('domain_id')->all();

        (new DispatchFailedBatchDomainRetries($batch->id, [$first, $second]))->handle();

        Queue::assertPushed(DistributeBatchToDomain::class, 2);
        Queue::assertPushed(
            DistributeBatchToDomain::class,
            fn (DistributeBatchToDomain $job): bool => $job->batchId === $batch->id && $job->domainId === $first,
        );
        Queue::assertPushed(
            DistributeBatchToDomain::class,
            fn (DistributeBatchToDomain $job): bool => $job->batchId === $batch->id && $job->domainId === $second,
        );
    }

    public function test_group_limiter_allows_at_most_configured_slots(): void
    {
        config(['batch_distribution.max_concurrent_per_group' => 5]);

        $limiter = app(GroupConcurrencyLimiter::class);
        $held = [];

        for ($i = 0; $i < 5; $i++) {
            $lock = $limiter->acquire('group-abc');
            $this->assertInstanceOf(Lock::class, $lock);
            $held[] = $lock;
        }

        $this->assertNull($limiter->acquire('group-abc'));
        $this->assertInstanceOf(Lock::class, $limiter->acquire('group-xyz'));

        foreach ($held as $lock) {
            $limiter->release($lock);
        }

        $this->assertInstanceOf(Lock::class, $limiter->acquire('group-abc'));
    }

    public function test_idempotent_rerun_does_not_double_count(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Idempotent',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links' => Http::response([
                'status' => true,
                'payload' => [['link_id' => 99, 'status' => 'success']],
                'success' => 1,
                'failed' => 0,
            ], 201),
        ]);
        $this->bindPublicHostResolver();

        $this->runDistribute($batch->id, $domain->id);
        $this->runDistribute($batch->id, $domain->id);

        $this->assertSame(1, $batch->refresh()->success_count);
        $this->assertSame(1, BatchDomain::query()->where('domain_id', $domain->id)->value('completed_chunks'));
        Http::assertSentCount(1);
    }

    public function test_busy_group_slot_leaves_domain_waiting_without_continue_job(): void
    {
        Queue::fake();
        config([
            'batch_distribution.max_concurrent_per_group' => 1,
        ]);

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Slot wait',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $held = app(GroupConcurrencyLimiter::class)->acquire((string) $group->id);
        $this->assertNotNull($held);

        $this->runDistribute($batch->id, $domain->id);

        Queue::assertNotPushed(ContinueDistributeBatchToDomain::class);

        $batchDomain = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domain->id)
            ->firstOrFail();

        $this->assertNull($batchDomain->completed_at);
        $this->assertSame(0, (int) $batchDomain->attempts);
        $this->assertNull($batchDomain->last_error);

        app(GroupConcurrencyLimiter::class)->release($held);
    }

    public function test_run_budget_continue_schedules_continue_job(): void
    {
        Queue::fake();
        config(['batch_distribution.run_budget_seconds' => 0]);

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Budget continue',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        Http::fake();
        $this->bindPublicHostResolver();

        $this->runDistribute($batch->id, $domain->id);

        Queue::assertPushed(ContinueDistributeBatchToDomain::class);
        Http::assertNothingSent();

        $batchDomain = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domain->id)
            ->firstOrFail();

        $this->assertNull($batchDomain->completed_at);
        $this->assertSame(0, (int) $batchDomain->attempts);
    }

    public function test_soft_failure_schedules_continue_job_and_bumps_send_attempts(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Soft retry',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links' => Http::response(['status' => false], 500),
        ]);
        $this->bindPublicHostResolver();

        $this->runDistribute($batch->id, $domain->id);

        Queue::assertPushed(ContinueDistributeBatchToDomain::class);

        $batchDomain = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domain->id)
            ->firstOrFail();

        $this->assertSame(1, (int) $batchDomain->attempts);
        $this->assertNull($batchDomain->completed_at);
        $this->assertNotNull($batchDomain->next_attempt_at);
    }

    public function test_continue_job_dispatches_distribute_job(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);

        $batch = Batch::factory()->create(['started_at' => now()]);
        $row = BatchDomain::factory()->create(['batch_id' => $batch->id]);

        (new ContinueDistributeBatchToDomain($batch->id, $row->domain_id))->handle();

        Queue::assertPushed(
            DistributeBatchToDomain::class,
            fn (DistributeBatchToDomain $job): bool => $job->batchId === $batch->id && $job->domainId === $row->domain_id,
        );
    }

    public function test_continue_job_is_not_unique(): void
    {
        $job = new ContinueDistributeBatchToDomain(1, 2);

        $this->assertNotInstanceOf(ShouldBeUnique::class, $job);
    }

    private function runDistribute(int $batchId, int $domainId): void
    {
        (new DistributeBatchToDomain($batchId, $domainId))->handle(
            app(HostResolver::class),
            app(GroupConcurrencyLimiter::class),
            app(RecordBatchDomainChunkResult::class),
            app(RemoteBatchIdCollision::class),
        );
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

    /**
     * @param  array<string, mixed>  $extra
     */
    private function domainFor(User $user, Category $category, Group $group, array $extra = []): Domain
    {
        return Domain::factory()->for($user)->create([
            'name' => 'aangankrafts.shop',
            'api_url' => 'https://aangankrafts.shop/api/status',
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
            ...$extra,
        ]);
    }

    private function bindPublicHostResolver(): void
    {
        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function addresses(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }
}

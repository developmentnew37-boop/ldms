<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\ContinueDistributeWpBatchToDomain;
use App\Jobs\DispatchWpBatchDistribution;
use App\Jobs\DistributeWpBatchToDomain;
use App\Models\User;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Services\RecordWpBatchDomainChunkResult;
use App\Support\GroupConcurrencyLimiter;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WpBatchDistributionTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_a_wp_batch_dispatches_distribution_fan_out(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Send now',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated()
            ->assertJsonPath('batch.status', 'Processing');

        $batch = WpBatch::query()->firstOrFail();
        $this->assertNotNull($batch->started_at);

        Queue::assertPushed(
            DispatchWpBatchDistribution::class,
            fn (DispatchWpBatchDistribution $job): bool => $job->batchId === $batch->id && $job->queue === 'wp-distribution',
        );
    }

    public function test_dispatch_job_enqueues_one_job_per_domain(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $first = $this->domainFor($user, $category, $group, [
            'name' => 'one.example.test',
            'api_url' => 'https://one.example.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);
        $second = $this->domainFor($user, $category, $group, [
            'name' => 'two.example.test',
            'api_url' => 'https://two.example.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Two domains',
            'chunksize' => 100,
            'domain_ids' => [$first->id, $second->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        Queue::fake([DistributeWpBatchToDomain::class]);
        (new DispatchWpBatchDistribution($batch->id))->handle();

        Queue::assertPushed(DistributeWpBatchToDomain::class, 2);
        Queue::assertPushed(
            DistributeWpBatchToDomain::class,
            fn (DistributeWpBatchToDomain $job): bool => $job->batchId === $batch->id && $job->domainId === $first->id,
        );
        Queue::assertPushed(
            DistributeWpBatchToDomain::class,
            fn (DistributeWpBatchToDomain $job): bool => $job->batchId === $batch->id && $job->domainId === $second->id,
        );
    }

    public function test_domain_job_posts_wp_hidden_links_and_accepts_http_200(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Happy path',
            'chunksize' => 2,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        Http::preventStrayRequests();
        Http::fake([
            'https://edustra.edu.pl/wp-json/pbn-hidden-link-manager/v1/hidden-links' => Http::response([
                'status' => true,
                'payload' => [
                    ['link_id' => 11, 'status' => 'success'],
                    ['link_id' => 12, 'status' => 'success'],
                ],
                'success' => 2,
                'failed' => 0,
                'batch_id' => $batch->id,
                'chunk_id' => 1,
            ], 200),
        ]);

        $this->bindPublicHostResolver();
        $this->runDistribute($batch->id, $domain->id);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://edustra.edu.pl/wp-json/pbn-hidden-link-manager/v1/hidden-links'
            && $request->hasHeader('Authorization', 'Bearer secret-key')
            && $request['batch_id'] === $batch->id
            && $request['domain_id'] === $domain->id
            && $request['chunk_id'] === 1
            && count($request['payload']) === 2);

        $batchDomain = WpBatchDomain::query()->where('wp_domain_id', $domain->id)->firstOrFail();
        $this->assertSame(1, $batchDomain->completed_chunks);
        $this->assertSame(2, $batchDomain->completed_links);
        $this->assertNotNull($batchDomain->completed_at);
        $this->assertNull($batchDomain->chunk_results);

        $batch->refresh();
        $this->assertSame(2, $batch->success_count);
        $this->assertSame(2, $batch->processed_count);
        $this->assertNotNull($batch->completed_at);
        $this->assertDatabaseCount('batches', 0);
        $this->assertDatabaseCount('links', 0);
    }

    public function test_domain_job_accepts_http_201_with_status_true(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Created status',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        Http::preventStrayRequests();
        Http::fake([
            'https://edustra.edu.pl/wp-json/pbn-hidden-link-manager/v1/hidden-links' => Http::response([
                'status' => true,
                'payload' => [['link_id' => 21, 'status' => 'success']],
                'success' => 1,
                'failed' => 0,
            ], 201),
        ]);
        $this->bindPublicHostResolver();
        $this->runDistribute($batch->id, $domain->id);

        $this->assertSame(1, $batch->refresh()->success_count);
        $this->assertNotNull(WpBatchDomain::query()->where('wp_domain_id', $domain->id)->value('completed_at'));
    }

    public function test_http_200_without_status_true_is_a_soft_failure(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Unconfirmed chunk',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        Http::preventStrayRequests();
        Http::fake([
            'https://edustra.edu.pl/wp-json/pbn-hidden-link-manager/v1/hidden-links' => Http::response([
                'status' => false,
            ], 200),
        ]);
        $this->bindPublicHostResolver();
        $this->runDistribute($batch->id, $domain->id);

        Queue::assertPushed(ContinueDistributeWpBatchToDomain::class);

        $batchDomain = WpBatchDomain::query()->where('wp_domain_id', $domain->id)->firstOrFail();
        $this->assertSame(1, (int) $batchDomain->attempts);
        $this->assertNull($batchDomain->completed_at);
        $this->assertSame(0, $batch->refresh()->success_count);
    }

    public function test_record_success_stores_slim_chunk_stamp_while_domain_open(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Slim stamp',
            'chunksize' => 1,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batchDomain = WpBatchDomain::query()->where('wp_domain_id', $domain->id)->firstOrFail();

        app(RecordWpBatchDomainChunkResult::class)->recordSuccess(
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

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Bad key',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        Http::fake([
            'https://edustra.edu.pl/wp-json/pbn-hidden-link-manager/v1/hidden-links' => Http::response(['message' => 'Unauthorized'], 401),
        ]);
        $this->bindPublicHostResolver();
        $this->runDistribute($batch->id, $domain->id);

        $batchDomain = WpBatchDomain::query()->where('wp_domain_id', $domain->id)->firstOrFail();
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

        config(['wp_distribution.host_pressure_backoff' => [60, 120, 300, 600]]);

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Host pressure',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        Http::fake([
            'https://edustra.edu.pl/wp-json/pbn-hidden-link-manager/v1/hidden-links' => Http::response(['message' => 'Loop detected'], 508),
        ]);
        $this->bindPublicHostResolver();
        $this->runDistribute($batch->id, $domain->id);

        $batchDomain = WpBatchDomain::query()->where('wp_domain_id', $domain->id)->firstOrFail();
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

    public function test_409_fails_domain_as_remote_id_collision(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Remote collision',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        Http::fake([
            'https://edustra.edu.pl/wp-json/pbn-hidden-link-manager/v1/hidden-links' => Http::response(['message' => 'batch_id already exists'], 409),
        ]);
        $this->bindPublicHostResolver();
        $this->runDistribute($batch->id, $domain->id);

        $batchDomain = WpBatchDomain::query()->where('wp_domain_id', $domain->id)->firstOrFail();
        $this->assertSame(RemoteBatchIdCollision::REMOTE_MESSAGE, $batchDomain->last_error);
        $this->assertNotNull($batchDomain->completed_at);
        $this->assertSame(1, $batch->refresh()->failed_count);
    }

    public function test_idempotent_rerun_does_not_double_count(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Idempotent',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        Http::fake([
            'https://edustra.edu.pl/wp-json/pbn-hidden-link-manager/v1/hidden-links' => Http::response([
                'status' => true,
                'payload' => [['link_id' => 99, 'status' => 'success']],
                'success' => 1,
                'failed' => 0,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        $this->runDistribute($batch->id, $domain->id);
        $this->runDistribute($batch->id, $domain->id);

        $this->assertSame(1, $batch->refresh()->success_count);
        $this->assertSame(1, WpBatchDomain::query()->where('wp_domain_id', $domain->id)->value('completed_chunks'));
        Http::assertSentCount(1);
    }

    public function test_busy_group_slot_leaves_domain_waiting_without_continue_job(): void
    {
        Queue::fake();
        config([
            'wp_distribution.max_concurrent_per_group' => 1,
        ]);

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Slot wait',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $held = app(GroupConcurrencyLimiter::class)->acquire('wp:'.$group->id, 1);
        $this->assertNotNull($held);

        $this->runDistribute($batch->id, $domain->id);

        Queue::assertNotPushed(ContinueDistributeWpBatchToDomain::class);

        $batchDomain = WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $domain->id)
            ->firstOrFail();

        $this->assertNull($batchDomain->completed_at);
        $this->assertSame(0, (int) $batchDomain->attempts);
        $this->assertNull($batchDomain->last_error);

        app(GroupConcurrencyLimiter::class)->release($held);
    }

    public function test_run_budget_continue_schedules_continue_job(): void
    {
        Queue::fake();
        config(['wp_distribution.run_budget_seconds' => 0]);

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Budget continue',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        Http::fake();
        $this->bindPublicHostResolver();

        $this->runDistribute($batch->id, $domain->id);

        Queue::assertPushed(ContinueDistributeWpBatchToDomain::class);
        Http::assertNothingSent();

        $batchDomain = WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $domain->id)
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

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Soft retry',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        Http::fake([
            'https://edustra.edu.pl/wp-json/pbn-hidden-link-manager/v1/hidden-links' => Http::response(['status' => false], 500),
        ]);
        $this->bindPublicHostResolver();

        $this->runDistribute($batch->id, $domain->id);

        Queue::assertPushed(ContinueDistributeWpBatchToDomain::class);

        $batchDomain = WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $domain->id)
            ->firstOrFail();

        $this->assertSame(1, (int) $batchDomain->attempts);
        $this->assertNull($batchDomain->completed_at);
        $this->assertNotNull($batchDomain->next_attempt_at);
    }

    public function test_paused_batch_does_not_post_chunks(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Paused send',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batch->forceFill(['paused_at' => now()])->save();

        Http::fake();
        $this->bindPublicHostResolver();
        $this->runDistribute($batch->id, $domain->id);

        Http::assertNothingSent();
        $this->assertNull(WpBatchDomain::query()->where('wp_domain_id', $domain->id)->value('completed_at'));
    }

    public function test_continue_job_dispatches_distribute_job(): void
    {
        Queue::fake([DistributeWpBatchToDomain::class]);

        $batch = WpBatch::factory()->create(['started_at' => now()]);
        $row = WpBatchDomain::factory()->create(['wp_batch_id' => $batch->id]);

        (new ContinueDistributeWpBatchToDomain($batch->id, $row->wp_domain_id))->handle();

        Queue::assertPushed(
            DistributeWpBatchToDomain::class,
            fn (DistributeWpBatchToDomain $job): bool => $job->batchId === $batch->id && $job->domainId === $row->wp_domain_id,
        );
    }

    public function test_continue_job_is_not_unique(): void
    {
        $job = new ContinueDistributeWpBatchToDomain(1, 2);

        $this->assertNotInstanceOf(ShouldBeUnique::class, $job);
    }

    public function test_distribute_job_unique_id_is_workspace_prefixed(): void
    {
        $job = new DistributeWpBatchToDomain(4, 7);

        $this->assertSame('wp:4:7', $job->uniqueId());
        $this->assertSame('wp-distribution', $job->queue);
    }

    private function runDistribute(int $batchId, int $domainId): void
    {
        (new DistributeWpBatchToDomain($batchId, $domainId))->handle(
            app(HostResolver::class),
            app(GroupConcurrencyLimiter::class),
            app(RecordWpBatchDomainChunkResult::class),
            app(RemoteBatchIdCollision::class),
        );
    }

    /**
     * @return array{0: WpCategory, 1: WpGroup}
     */
    private function defaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);
        $category = WpCategory::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
        ]);
        $group = WpGroup::factory()->for($owner)->create([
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
    private function domainFor(User $user, WpCategory $category, WpGroup $group, array $extra = []): WpDomain
    {
        return WpDomain::factory()->for($user)->create([
            'name' => 'edustra.edu.pl',
            'api_url' => 'https://edustra.edu.pl/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'secret-key',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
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

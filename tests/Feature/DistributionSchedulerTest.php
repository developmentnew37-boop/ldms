<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\ContinueDistributeBatchToDomain;
use App\Jobs\ContinueDistributeCampaignToSite;
use App\Jobs\DispatchBatchDistribution;
use App\Jobs\DispatchCampaignDistribution;
use App\Jobs\DispatchFailedCampaignSiteRetries;
use App\Jobs\DispatchFailedWpBatchDomainRetries;
use App\Jobs\DispatchWpBatchDistribution;
use App\Jobs\DistributeBatchToDomain;
use App\Jobs\DistributeCampaignToSite;
use App\Jobs\DistributeWpBatchToDomain;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\Campaign;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\CampaignSite;
use App\Models\Domain;
use App\Models\Group;
use App\Models\Link;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Services\RetryPartialBatchWork;
use App\Services\RetryPartialCampaignWork;
use App\Services\RetryPartialWpBatchWork;
use App\Support\DistributionScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class DistributionSchedulerTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->group = Group::factory()->create();
        config(['batch_distribution.max_concurrent_per_group' => 2]);
        Http::preventStrayRequests();
        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function addresses(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    public function test_dispatch_queues_only_as_many_domains_as_the_group_allows(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        $batch = $this->batchWithDomains(6);

        (new DispatchBatchDistribution($batch->id))->handle();
        (new DispatchBatchDistribution($batch->id))->handle();

        Queue::assertPushed(DistributeBatchToDomain::class, 2);
        $this->assertSame(2, $this->claimedCount());
    }

    public function test_finished_domain_hands_its_slot_to_the_next_domain(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        $batch = $this->batchWithDomains(3);
        DistributionScheduler::forBatches()->fillForParent($batch->id);

        $this->runJob($this->pushed()[0]);

        Queue::assertPushed(DistributeBatchToDomain::class, 3);
        $this->assertSame(2, $this->claimedCount());
        $this->assertSame(1, BatchDomain::query()->whereNotNull('completed_at')->count());
    }

    public function test_whole_batch_completes_on_the_sync_driver(): void
    {
        $batch = $this->batchWithDomains(7);

        DispatchBatchDistribution::dispatch($batch->id);

        $this->assertNotNull($batch->refresh()->completed_at);
        $this->assertSame(0, $this->claimedCount());
    }

    public function test_slots_rotate_between_batches(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        config(['batch_distribution.max_concurrent_per_group' => 1]);
        $first = $this->batchWithDomains(3);
        $second = $this->batchWithDomains(3);
        DistributionScheduler::forBatches()->fillForParent($first->id);

        $this->runJob($this->pushed()[0]);
        $this->runJob($this->pushed()[1]);

        $this->assertSame(
            [$first->id, $second->id, $first->id],
            array_map(fn (DistributeBatchToDomain $job): int => $job->batchId, $this->pushed()),
        );
    }

    public function test_job_for_a_paused_batch_releases_its_slot(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        config(['batch_distribution.max_concurrent_per_group' => 1]);
        $first = $this->batchWithDomains(1);
        $second = $this->batchWithDomains(1);
        DistributionScheduler::forBatches()->fillForParent($first->id);
        $first->forceFill(['paused_at' => now()])->save();

        $this->runJob($this->pushed()[0]);

        $this->assertSame($second->id, $this->pushed()[1]->batchId);
        $this->assertSame(1, $this->claimedCount());
    }

    public function test_job_for_a_deleted_batch_releases_its_slot(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        config(['batch_distribution.max_concurrent_per_group' => 1]);
        $first = $this->batchWithDomains(1);
        $second = $this->batchWithDomains(1);
        DistributionScheduler::forBatches()->fillForParent($first->id);
        $first->delete();

        $this->runJob($this->pushed()[0]);

        $this->assertSame($second->id, $this->pushed()[1]->batchId);
    }

    public function test_exhausted_domain_fails_and_releases_its_slot(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        config(['batch_distribution.max_concurrent_per_group' => 1]);
        $batch = $this->batchWithDomains(2);
        DistributionScheduler::forBatches()->fillForParent($batch->id);
        $row = BatchDomain::query()->whereNotNull('distribution_claim_token')->firstOrFail();
        $row->forceFill(['attempts' => 5])->save();

        $this->runJob($this->pushed()[0]);

        $this->assertNotNull($row->refresh()->completed_at);
        Queue::assertPushed(DistributeBatchToDomain::class, 2);
        $this->assertSame(1, $this->claimedCount());
    }

    public function test_permanently_failed_job_releases_its_slot(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        config(['batch_distribution.max_concurrent_per_group' => 1]);
        $batch = $this->batchWithDomains(2);
        DistributionScheduler::forBatches()->fillForParent($batch->id);

        $this->pushed()[0]->failed(null);

        Queue::assertPushed(DistributeBatchToDomain::class, 2);
        $this->assertSame(1, BatchDomain::query()->whereNotNull('completed_at')->count());
        $this->assertSame(1, $this->claimedCount());
    }

    public function test_exception_keeps_the_claim_for_the_queue_retry(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        $batch = $this->batchWithDomains(1);
        DistributionScheduler::forBatches()->fillForParent($batch->id);
        $job = $this->pushed()[0];
        $shouldThrow = true;
        BatchDomain::updating(function () use (&$shouldThrow): void {
            if ($shouldThrow) {
                throw new RuntimeException('Database hiccup.');
            }
        });

        try {
            $this->runJob($job);
            $this->fail('The exception should reach the queue.');
        } catch (RuntimeException) {
            $this->assertSame(1, $this->claimedCount());
        }

        $shouldThrow = false;
        $this->runJob($job);

        $this->assertNotNull($batch->refresh()->completed_at);
        $this->assertSame(0, $this->claimedCount());
    }

    public function test_domain_in_backoff_waits_and_gives_up_its_slot(): void
    {
        Queue::fake([DistributeBatchToDomain::class, ContinueDistributeBatchToDomain::class]);
        $this->freezeTime();
        config(['batch_distribution.max_concurrent_per_group' => 1]);
        $batch = $this->batchWithDomains(2);
        Link::factory()->create(['batch_id' => $batch->id]);
        Http::fake(['*/hidden-links' => Http::response([], 500)]);
        DistributionScheduler::forBatches()->fillForParent($batch->id);

        $this->runJob($this->pushed()[0]);

        Queue::assertPushed(ContinueDistributeBatchToDomain::class);
        Queue::assertPushed(DistributeBatchToDomain::class, 2);
        $this->assertNotSame($this->pushed()[0]->domainId, $this->pushed()[1]->domainId);
    }

    public function test_wake_respects_backoff_on_a_real_queue(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        $this->freezeTime();
        config(['queue.connections.sync.driver' => 'redis']);
        $batch = $this->batchWithDomains(1);
        $row = BatchDomain::query()->firstOrFail();
        $row->forceFill(['next_attempt_at' => now()->addMinute()])->save();
        $wake = new ContinueDistributeBatchToDomain($batch->id, $row->domain_id);

        $wake->handle();
        Queue::assertNothingPushed();

        $this->travel(1)->minutes();
        $wake->handle();
        Queue::assertPushed(DistributeBatchToDomain::class, 1);
    }

    public function test_run_budget_continue_requeues_the_same_domain(): void
    {
        Queue::fake([DistributeBatchToDomain::class, ContinueDistributeBatchToDomain::class]);
        config(['batch_distribution.run_budget_seconds' => 0]);
        $batch = $this->batchWithDomains(1);
        DistributionScheduler::forBatches()->fillForParent($batch->id);

        $this->runJob($this->pushed()[0]);
        Queue::assertPushed(DistributeBatchToDomain::class, 1);

        Queue::pushed(ContinueDistributeBatchToDomain::class)->first()->handle();
        Queue::assertPushed(DistributeBatchToDomain::class, 2);
    }

    public function test_recovery_replaces_a_lost_job_and_ignores_the_stale_one(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        $this->freezeTime();
        $batch = $this->batchWithDomains(1);
        DistributionScheduler::forBatches()->fillForParent($batch->id);
        $stale = $this->pushed()[0];

        $this->travel(14)->minutes();
        $this->artisan('distribution:recover')->assertSuccessful();
        Queue::assertPushed(DistributeBatchToDomain::class, 1);

        $this->travel(2)->minutes();
        $this->artisan('distribution:recover')->assertSuccessful();
        Queue::assertPushed(DistributeBatchToDomain::class, 2);

        $this->runJob($stale);
        $stale->failed(null);

        $row = BatchDomain::query()->firstOrFail();
        $this->assertNull($row->completed_at);
        $this->assertSame(0, $row->attempts);
        $this->assertSame(1, $this->claimedCount());
    }

    public function test_recovery_counts_an_interrupted_run_as_an_attempt(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        $this->freezeTime();
        $batch = $this->batchWithDomains(1);
        $scheduler = DistributionScheduler::forBatches();
        $scheduler->fillForParent($batch->id);
        $row = BatchDomain::query()->firstOrFail();
        $scheduler->start($row->id, $this->pushed()[0]->claimToken);

        $this->travel(16)->minutes();
        $scheduler->recover();

        $this->assertSame(1, $row->refresh()->attempts);

        $row->forceFill(['attempts' => 4])->save();
        $scheduler->start($row->id, $this->pushed()[1]->claimToken);
        $this->travel(16)->minutes();
        $scheduler->recover();

        $this->assertNotNull($row->refresh()->completed_at);
        $this->assertSame(0, $this->claimedCount());
    }

    public function test_recovery_skips_paused_and_unstarted_batches(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        $this->batchWithDomains(1)->forceFill(['paused_at' => now()])->save();
        $this->batchWithDomains(1)->forceFill(['started_at' => null])->save();

        $this->artisan('distribution:recover')->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_remaining_domains_continue_while_another_is_being_removed(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);
        $batch = $this->batchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();

        $this->artisan('distribution:recover')->assertSuccessful();

        Queue::assertPushed(DistributeBatchToDomain::class, 1);
    }

    public function test_wp_batches_and_campaigns_use_the_same_limit(): void
    {
        Queue::fake([DistributeWpBatchToDomain::class, DistributeCampaignToSite::class]);
        config([
            'wp_distribution.max_concurrent_per_group' => 1,
            'campaign_distribution.max_concurrent_per_group' => 1,
        ]);

        $wpBatch = WpBatch::factory()->create(['started_at' => now()]);
        $wpGroup = WpGroup::factory()->create();
        foreach (range(1, 3) as $ignored) {
            WpBatchDomain::factory()->create([
                'wp_batch_id' => $wpBatch->id,
                'wp_domain_id' => WpDomain::factory()->create(['wp_group_id' => $wpGroup->id])->id,
            ]);
        }

        (new DispatchWpBatchDistribution($wpBatch->id))->handle();
        (new DispatchFailedWpBatchDomainRetries($wpBatch->id, []))->handle();
        Queue::assertPushed(DistributeWpBatchToDomain::class, 1);
        app()->call([Queue::pushed(DistributeWpBatchToDomain::class)->first(), 'handle']);
        Queue::assertPushed(DistributeWpBatchToDomain::class, 2);

        $campaign = Campaign::factory()->create(['started_at' => now()]);
        $group = CampaignGroup::factory()->create();
        foreach (range(1, 3) as $ignored) {
            CampaignSite::factory()->create([
                'campaign_id' => $campaign->id,
                'campaign_domain_id' => CampaignDomain::factory()->create(['campaign_group_id' => $group->id])->id,
            ]);
        }

        (new DispatchCampaignDistribution($campaign->id))->handle();
        (new DispatchFailedCampaignSiteRetries($campaign->id, []))->handle();
        Queue::assertPushed(DistributeCampaignToSite::class, 1);
        $job = Queue::pushed(DistributeCampaignToSite::class)->first();
        app()->call([$job, 'handle']);
        Queue::assertPushed(DistributeCampaignToSite::class, 2);
        Queue::pushed(DistributeCampaignToSite::class)->last()->failed(null);
        (new ContinueDistributeCampaignToSite($campaign->id, CampaignSite::query()->whereNull('completed_at')->value('id')))->handle();
        Queue::assertPushed(DistributeCampaignToSite::class, 3);
    }

    public function test_auto_retry_waits_while_domains_are_backlogged(): void
    {
        Queue::fake();
        config([
            'ldms.auto_retry_max_pending_jobs' => 1,
            'wp_auto_retry.max_pending_jobs' => 1,
            'campaign_auto_retry.max_pending_jobs' => 1,
        ]);
        $this->batchWithDomains(2);
        WpBatchDomain::factory()->count(2)->create(['wp_batch_id' => WpBatch::factory()->create(['started_at' => now()])->id]);
        CampaignSite::factory()->count(2)->create(['campaign_id' => Campaign::factory()->create(['started_at' => now()])->id]);

        $this->assertSame('distribution_busy', app(RetryPartialBatchWork::class)->handle(true)['status']);
        $this->assertSame('distribution_busy', app(RetryPartialWpBatchWork::class)->handle(true)['status']);
        $this->assertSame('distribution_busy', app(RetryPartialCampaignWork::class)->handle(true)['status']);
    }

    private function batchWithDomains(int $count): Batch
    {
        $batch = Batch::factory()->create(['started_at' => now(), 'total_domains' => $count]);

        for ($i = 0; $i < $count; $i++) {
            BatchDomain::factory()->create([
                'batch_id' => $batch->id,
                'domain_id' => Domain::factory()->create(['group_id' => $this->group->id])->id,
            ]);
        }

        return $batch;
    }

    /**
     * @return list<DistributeBatchToDomain>
     */
    private function pushed(): array
    {
        return Queue::pushed(DistributeBatchToDomain::class)->values()->all();
    }

    private function runJob(DistributeBatchToDomain $job): void
    {
        app()->call([$job, 'handle']);
    }

    private function claimedCount(): int
    {
        return DB::table('batch_domains')->whereNotNull('distribution_claim_token')->count();
    }
}

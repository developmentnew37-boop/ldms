<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\DispatchCampaignDistribution;
use App\Jobs\DistributeBatchToDomain;
use App\Jobs\DistributeCampaignToSite;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\Campaign;
use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\CampaignSite;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Services\CampaignLinkAssignment;
use App\Services\RecordBatchDomainChunkResult;
use App\Services\RecordCampaignSiteChunkResult;
use App\Support\GroupConcurrencyLimiter;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignDistributionTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_a_campaign_dispatches_distribution_fan_out(): void
    {
        Queue::fake();

        [$category, $group] = $this->campaignDefaults();
        $user = User::factory()->create();
        $domain = $this->campaignDomainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Send now',
            'chunksize' => 100,
            'links_per_site' => 1,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $campaign = Campaign::query()->firstOrFail();

        Queue::assertPushed(
            DispatchCampaignDistribution::class,
            fn (DispatchCampaignDistribution $job): bool => $job->campaignId === $campaign->id && $job->queue === 'campaign-distribution',
        );
    }

    public function test_campaign_job_posts_only_assigned_links(): void
    {
        Queue::fake();

        [$category, $group] = $this->campaignDefaults();
        $user = User::factory()->create();
        $first = $this->campaignDomainFor($user, $category, $group, [
            'name' => 'one.example.test',
            'api_url' => 'https://one.example.test/api/status',
        ]);
        $second = $this->campaignDomainFor($user, $category, $group, [
            'name' => 'two.example.test',
            'api_url' => 'https://two.example.test/api/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Assigned only',
            'chunksize' => 100,
            'links_per_site' => 2,
            'domain_ids' => [$first->id, $second->id],
            'keywords' => "alpha\nbeta\ngamma",
            'urls' => "https://example.test/a\nhttps://example.test/b\nhttps://example.test/c",
        ])->assertCreated();

        $campaign = Campaign::query()->firstOrFail();
        $site = CampaignSite::query()->where('campaign_domain_id', $second->id)->firstOrFail();

        Http::preventStrayRequests();
        Http::fake([
            'https://two.example.test/api/hidden-links' => Http::response([
                'status' => true,
                'payload' => [
                    ['link_id' => 21, 'status' => 'success'],
                    ['link_id' => 22, 'status' => 'success'],
                ],
                'success' => 2,
                'failed' => 0,
            ], 201),
        ]);

        $this->bindPublicHostResolver();
        $this->runCampaignDistribute($campaign->id, $site->id);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://two.example.test/api/hidden-links'
            && $request['batch_id'] === $campaign->id
            && $request['domain_id'] === $second->id
            && count($request['payload']) === 2
            && $request['payload'][0]['url'] === 'https://example.test/c'
            && $request['payload'][1]['url'] === 'https://example.test/a');

        $site->refresh();
        $campaign->refresh();
        $this->assertSame(2, $site->completed_links);
        $this->assertSame(2, $campaign->success_count);
        $this->assertSame(2, $campaign->processed_count);
    }

    public function test_inflated_remote_chunk_counts_stay_within_assigned_links(): void
    {
        Queue::fake();

        [$campaign, $site] = $this->storedTwoLinkCampaign();

        Http::preventStrayRequests();
        Http::fake([
            'https://campaign.example.test/api/hidden-links' => Http::response([
                'status' => true,
                'payload' => [
                    ['link_id' => 1, 'status' => 'success'],
                ],
                'success' => 99,
                'failed' => 99,
            ], 201),
        ]);

        $this->bindPublicHostResolver();
        $this->runCampaignDistribute($campaign->id, $site->id);

        $site->refresh();
        $campaign->refresh();
        $this->assertSame(2, $site->completed_links);
        $this->assertSame(0, $site->failed_links);
        $this->assertLessThanOrEqual((int) $site->total_links, $site->completed_links + $site->failed_links);
        $this->assertSame(2, $campaign->processed_count);
        $this->assertSame(2, $campaign->success_count);
    }

    public function test_under_reported_remote_chunk_counts_still_reach_assigned_delivery_total(): void
    {
        Queue::fake();

        [$campaign, $site] = $this->storedTwoLinkCampaign();

        Http::preventStrayRequests();
        Http::fake([
            'https://campaign.example.test/api/hidden-links' => Http::response([
                'status' => true,
                'success' => 0,
                'failed' => 0,
            ], 201),
        ]);

        $this->bindPublicHostResolver();
        $this->runCampaignDistribute($campaign->id, $site->id);

        $site->refresh();
        $campaign->refresh();
        $this->assertSame(0, $site->completed_links);
        $this->assertSame(2, $site->failed_links);
        $this->assertSame(2, $campaign->processed_count);
        $this->assertSame(2, $campaign->failed_count);
        $this->assertSame((int) $site->total_links, $campaign->processed_count);
    }

    public function test_incomplete_remote_payload_falls_back_to_remote_chunk_counts_then_clamps(): void
    {
        Queue::fake();

        [$campaign, $site] = $this->storedTwoLinkCampaign();

        Http::preventStrayRequests();
        Http::fake([
            'https://campaign.example.test/api/hidden-links' => Http::response([
                'status' => true,
                'payload' => [
                    ['link_id' => 1, 'status' => 'success'],
                ],
                'success' => 1,
                'failed' => 5,
            ], 201),
        ]);

        $this->bindPublicHostResolver();
        $this->runCampaignDistribute($campaign->id, $site->id);

        $site->refresh();
        $campaign->refresh();
        $this->assertSame(1, $site->completed_links);
        $this->assertSame(1, $site->failed_links);
        $this->assertSame(2, $campaign->processed_count);
        $this->assertSame(1, $campaign->success_count);
        $this->assertSame(1, $campaign->failed_count);
    }

    public function test_campaign_progress_uses_assigned_link_totals(): void
    {
        Queue::fake();

        [$category, $group] = $this->campaignDefaults();
        $user = User::factory()->create();
        $first = $this->campaignDomainFor($user, $category, $group, [
            'name' => 'one.example.test',
            'api_url' => 'https://one.example.test/api/status',
        ]);
        $second = $this->campaignDomainFor($user, $category, $group, [
            'name' => 'two.example.test',
            'api_url' => 'https://two.example.test/api/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Assigned progress',
            'chunksize' => 100,
            'links_per_site' => 2,
            'domain_ids' => [$first->id, $second->id],
            'keywords' => "alpha\nbeta\ngamma",
            'urls' => "https://example.test/a\nhttps://example.test/b\nhttps://example.test/c",
        ])->assertCreated()
            ->assertJsonPath('campaign.delivery_total', 4)
            ->assertJsonPath('campaign.remaining_count', 4);
    }

    public function test_same_host_same_id_blocks_campaign_distribution(): void
    {
        Queue::fake();

        $user = User::factory()->create(['role' => 'super_admin']);
        [$campaignCategory, $campaignGroup] = $this->campaignDefaults();
        [$category, $group] = $this->batchDefaults();
        $campaignDomain = $this->campaignDomainFor($user, $campaignCategory, $campaignGroup, [
            'name' => 'shared.example.test',
            'api_url' => 'https://shared.example.test/api/status',
        ]);
        $batchDomain = $this->batchDomainFor($user, $category, $group, [
            'name' => 'shared.example.test',
            'api_url' => 'https://shared.example.test/api/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Blocked campaign',
            'chunksize' => 100,
            'links_per_site' => 1,
            'domain_ids' => [$campaignDomain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $campaign = Campaign::query()->firstOrFail();
        $this->insertBatchWithId((int) $campaign->id, $user);
        BatchDomain::query()->create([
            'batch_id' => $campaign->id,
            'domain_id' => $batchDomain->id,
            'user_id' => $user->id,
            'total_chunks' => 1,
            'total_links' => 1,
        ]);

        Http::preventStrayRequests();
        Http::fake();
        $this->bindPublicHostResolver();

        $site = CampaignSite::query()->firstOrFail();
        $this->runCampaignDistribute($campaign->id, $site->id);

        Http::assertNothingSent();
        $site->refresh();
        $this->assertSame(RemoteBatchIdCollision::MESSAGE, $site->last_error);
        $this->assertNotNull($site->completed_at);
    }

    public function test_same_host_same_id_blocks_later_link_batch_distribution(): void
    {
        Queue::fake();

        $user = User::factory()->create(['role' => 'super_admin']);
        [$campaignCategory, $campaignGroup] = $this->campaignDefaults();
        [$category, $group] = $this->batchDefaults();
        $campaignDomain = $this->campaignDomainFor($user, $campaignCategory, $campaignGroup, [
            'name' => 'shared.example.test',
            'api_url' => 'https://shared.example.test/api/status',
        ]);
        $batchDomain = $this->batchDomainFor($user, $category, $group, [
            'name' => 'shared.example.test',
            'api_url' => 'https://shared.example.test/api/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Blocked batch',
            'chunksize' => 100,
            'domain_ids' => [$batchDomain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $this->insertCampaignWithId((int) $batch->id, $user);
        CampaignSite::query()->create([
            'campaign_id' => $batch->id,
            'campaign_domain_id' => $campaignDomain->id,
            'user_id' => $user->id,
            'total_chunks' => 1,
            'total_links' => 1,
        ]);

        Http::preventStrayRequests();
        Http::fake();
        $this->bindPublicHostResolver();
        $this->runBatchDistribute($batch->id, $batchDomain->id);

        Http::assertNothingSent();
        $row = BatchDomain::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame(RemoteBatchIdCollision::MESSAGE, $row->last_error);
        $this->assertNotNull($row->completed_at);
    }

    public function test_link_batch_distribution_still_posts_the_full_link_list_when_no_collision_exists(): void
    {
        Queue::fake();

        [$category, $group] = $this->batchDefaults();
        $user = User::factory()->create();
        $first = $this->batchDomainFor($user, $category, $group, [
            'name' => 'one.example.test',
            'api_url' => 'https://one.example.test/api/status',
        ]);
        $second = $this->batchDomainFor($user, $category, $group, [
            'name' => 'two.example.test',
            'api_url' => 'https://two.example.test/api/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Full list',
            'chunksize' => 100,
            'domain_ids' => [$first->id, $second->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        Http::preventStrayRequests();
        Http::fake([
            'https://one.example.test/api/hidden-links' => Http::response([
                'status' => true,
                'payload' => [
                    ['link_id' => 1, 'status' => 'success'],
                    ['link_id' => 2, 'status' => 'success'],
                ],
                'success' => 2,
                'failed' => 0,
            ], 201),
            'https://two.example.test/api/hidden-links' => Http::response([
                'status' => true,
                'payload' => [
                    ['link_id' => 3, 'status' => 'success'],
                    ['link_id' => 4, 'status' => 'success'],
                ],
                'success' => 2,
                'failed' => 0,
            ], 201),
        ]);

        $this->bindPublicHostResolver();
        $this->runBatchDistribute($batch->id, $first->id);
        $this->runBatchDistribute($batch->id, $second->id);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://one.example.test/api/hidden-links' && count($request['payload']) === 2);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://two.example.test/api/hidden-links' && count($request['payload']) === 2);
    }

    /**
     * @return array{0: Campaign, 1: CampaignSite}
     */
    private function storedTwoLinkCampaign(): array
    {
        [$category, $group] = $this->campaignDefaults();
        $user = User::factory()->create();
        $domain = $this->campaignDomainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Clamp campaign',
            'chunksize' => 100,
            'links_per_site' => 2,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $campaign = Campaign::query()->firstOrFail();
        $site = CampaignSite::query()->where('campaign_id', $campaign->id)->firstOrFail();

        return [$campaign, $site];
    }

    private function runCampaignDistribute(int $campaignId, int $siteId): void
    {
        (new DistributeCampaignToSite($campaignId, $siteId))->handle(
            app(HostResolver::class),
            app(GroupConcurrencyLimiter::class),
            app(RecordCampaignSiteChunkResult::class),
            app(RemoteBatchIdCollision::class),
            app(CampaignLinkAssignment::class),
        );
    }

    private function runBatchDistribute(int $batchId, int $domainId): void
    {
        (new DistributeBatchToDomain($batchId, $domainId))->handle(
            app(HostResolver::class),
            app(GroupConcurrencyLimiter::class),
            app(RecordBatchDomainChunkResult::class),
            app(RemoteBatchIdCollision::class),
        );
    }

    private function insertBatchWithId(int $id, User $user): void
    {
        DB::insert(
            'insert into batches (id, name, slug, chunksize, total_links, total_domains, processed_count, success_count, failed_count, user_id, created_at, updated_at) overriding system value values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, 'Existing batch', 'existing-batch-'.$id, 100, 1, 1, 0, 0, 0, $user->id, now(), now()],
        );
    }

    private function insertCampaignWithId(int $id, User $user): void
    {
        DB::insert(
            'insert into campaigns (id, name, slug, chunksize, links_per_site, total_links, total_domains, processed_count, success_count, failed_count, user_id, created_at, updated_at) overriding system value values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, 'Existing campaign', 'existing-campaign-'.$id, 100, 1, 1, 1, 0, 0, 0, $user->id, now(), now()],
        );
    }

    /**
     * @return array{0: CampaignCategory, 1: CampaignGroup}
     */
    private function campaignDefaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);

        return [
            CampaignCategory::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'campaign-default',
                'is_default' => true,
                'description' => null,
            ]),
            CampaignGroup::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'campaign-default',
                'is_default' => true,
                'description' => null,
                'total_domains' => 0,
            ]),
        ];
    }

    /**
     * @return array{0: Category, 1: Group}
     */
    private function batchDefaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);

        return [
            Category::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'default',
                'is_default' => true,
                'description' => null,
            ]),
            Group::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'default',
                'is_default' => true,
                'description' => null,
                'total_domains' => 0,
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function campaignDomainFor(User $user, CampaignCategory $category, CampaignGroup $group, array $extra = []): CampaignDomain
    {
        return CampaignDomain::factory()->for($user)->create([
            'name' => 'campaign.example.test',
            'api_url' => 'https://campaign.example.test/api/status',
            'api_key' => 'campaign-secret',
            'campaign_category_id' => $category->id,
            'campaign_group_id' => $group->id,
            'notes' => null,
            ...$extra,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function batchDomainFor(User $user, Category $category, Group $group, array $extra = []): Domain
    {
        return Domain::factory()->for($user)->create([
            'name' => 'batch.example.test',
            'api_url' => 'https://batch.example.test/api/status',
            'api_key' => 'batch-secret',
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

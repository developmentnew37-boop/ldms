<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\AutoRetryPartialBatches;
use App\Jobs\AutoRetryPartialCampaigns;
use App\Jobs\DispatchFailedCampaignSiteRetries;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\Campaign;
use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\CampaignLink;
use App\Models\CampaignSite;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\Link;
use App\Models\User;
use App\Services\RetryPartialBatchWork;
use App\Services\RetryPartialCampaignWork;
use App\Support\DomainHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class AutoRetryPartialCampaignsTest extends TestCase
{
    use RefreshDatabase;

    public function test_campaign_auto_retry_retries_failed_campaigns_and_leaves_link_batches_alone(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::preventStrayRequests();
        $this->bindPublicHostResolver();
        Queue::fake([DispatchFailedCampaignSiteRetries::class]);

        [$campaign, $campaignDomain] = $this->failedCampaign();
        [$batch] = $this->failedBatch();
        $this->fakeCampaignStatus($campaignDomain, true);

        $summary = app(RetryPartialCampaignWork::class)->handle(false);

        $this->assertSame('started', $summary['status']);
        $this->assertSame(1, $summary['campaigns_considered']);
        $this->assertSame(1, $summary['distribution_retried']);
        $this->assertNotNull($campaign->fresh()->last_auto_retried_at);
        $this->assertNull($batch->fresh()->last_auto_retried_at);
        Queue::assertPushed(DispatchFailedCampaignSiteRetries::class, function (DispatchFailedCampaignSiteRetries $job) use ($campaign): bool {
            return $job->campaignId === (int) $campaign->id;
        });
    }

    public function test_link_batch_auto_retry_does_not_retry_campaigns(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::preventStrayRequests();
        $this->bindPublicHostResolver();
        Queue::fake();

        [$campaign] = $this->failedCampaign();
        [$batch, $domain] = $this->failedBatch();
        Http::fake([
            DomainHost::statusUrl($domain->name) => Http::response(['status' => true], 200),
        ]);

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame(1, $summary['batches_considered']);
        $this->assertNotNull($batch->fresh()->last_auto_retried_at);
        $this->assertNull($campaign->fresh()->last_auto_retried_at);
    }

    public function test_scheduled_campaign_command_dispatches_only_the_campaign_job(): void
    {
        Queue::fake([AutoRetryPartialCampaigns::class, AutoRetryPartialBatches::class]);

        $this->artisan('campaigns:auto-retry-partial')
            ->assertSuccessful();

        Queue::assertPushed(AutoRetryPartialCampaigns::class, 1);
        Queue::assertNotPushed(AutoRetryPartialBatches::class);
    }

    public function test_admin_can_start_campaign_auto_retry_from_the_campaigns_page(): void
    {
        Queue::fake([AutoRetryPartialCampaigns::class, AutoRetryPartialBatches::class]);
        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin)
            ->get(route('admin.campaigns.index'))
            ->assertOk()
            ->assertSee(route('admin.campaigns.auto-retry-partial'), false)
            ->assertDontSee(route('admin.batches.auto-retry-partial'), false);

        $this->actingAs($admin)
            ->post(route('admin.campaigns.auto-retry-partial'))
            ->assertRedirect(route('admin.campaigns.index'));

        Queue::assertPushed(AutoRetryPartialCampaigns::class, function (AutoRetryPartialCampaigns $job): bool {
            return $job->manual === true;
        });
        Queue::assertNotPushed(AutoRetryPartialBatches::class);
    }

    /**
     * @return array{0: Campaign, 1: CampaignDomain}
     */
    private function failedCampaign(): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        [$category, $group] = $this->campaignDefaults();
        $domain = CampaignDomain::factory()->for($user)->create([
            'name' => 'campaign-failed.example.test',
            'api_url' => DomainHost::statusUrl('campaign-failed.example.test'),
            'api_key' => 'campaign-secret',
            'campaign_category_id' => $category->id,
            'campaign_group_id' => $group->id,
            'notes' => null,
            'connection_status' => CampaignDomain::CONNECTION_CONNECTED,
        ]);
        $domain->forceFill([
            'last_checked_at' => now(),
            'check_generation' => 1,
        ])->save();

        $campaign = Campaign::factory()->for($user)->create([
            'links_per_site' => 1,
            'total_links' => 1,
            'total_domains' => 1,
            'processed_count' => 1,
            'success_count' => 0,
            'failed_count' => 1,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
        ]);
        $site = CampaignSite::factory()->create([
            'campaign_id' => $campaign->id,
            'campaign_domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_chunks' => 1,
            'completed_chunks' => 0,
            'failed_chunks' => 1,
            'total_links' => 1,
            'completed_links' => 0,
            'failed_links' => 1,
            'failed_links_chunks_data' => [
                '1' => ['reason' => 'The remote host timed out.', 'http_status' => 504],
            ],
            'completed_at' => now(),
        ]);
        CampaignLink::factory()->for($user)->create([
            'campaign_id' => $campaign->id,
            'assigned_sites' => [
                ['site_id' => (int) $site->id, 'position' => 1, 'chunk_id' => 1],
            ],
        ]);

        return [$campaign->fresh(), $domain];
    }

    /**
     * @return array{0: Batch, 1: Domain}
     */
    private function failedBatch(): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        [$category, $group] = $this->batchDefaults();
        $domain = Domain::factory()->for($user)->create([
            'name' => 'batch-failed.example.test',
            'api_url' => DomainHost::statusUrl('batch-failed.example.test'),
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
            'connection_status' => Domain::CONNECTION_CONNECTED,
        ]);
        $domain->forceFill([
            'last_checked_at' => now(),
            'check_generation' => 1,
        ])->save();
        $batch = Batch::factory()->for($user)->create([
            'total_links' => 1,
            'total_domains' => 1,
            'processed_count' => 1,
            'success_count' => 0,
            'failed_count' => 1,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
        ]);
        Link::factory()->for($user)->create([
            'batch_id' => $batch->id,
            'chunk_id' => 1,
        ]);
        BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_chunks' => 1,
            'completed_chunks' => 0,
            'failed_chunks' => 1,
            'total_links' => 1,
            'completed_links' => 0,
            'failed_links' => 1,
            'failed_links_chunks_data' => [
                '1' => ['reason' => 'The remote host timed out.', 'http_status' => 504],
            ],
            'completed_at' => now(),
        ]);

        return [$batch->fresh(), $domain];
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

    private function fakeCampaignStatus(CampaignDomain $domain, bool $connected): void
    {
        Http::fake([
            DomainHost::statusUrl($domain->name) => Http::response(['status' => $connected], $connected ? 200 : 503),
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

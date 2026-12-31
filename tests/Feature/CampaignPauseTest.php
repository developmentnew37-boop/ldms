<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\DispatchCampaignDistribution;
use App\Jobs\DispatchFailedCampaignSiteRetries;
use App\Jobs\DistributeCampaignToSite;
use App\Jobs\FlushCampaignProgressBroadcasts;
use App\Models\Campaign;
use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\CampaignSite;
use App\Models\User;
use App\Services\CampaignLinkAssignment;
use App\Services\RecordCampaignSiteChunkResult;
use App\Support\GroupConcurrencyLimiter;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignPauseTest extends TestCase
{
    use RefreshDatabase;

    public function test_pause_sets_paused_at_and_schedules_progress_flush(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $campaign = Campaign::factory()->for($user)->create([
            'started_at' => now(),
            'completed_at' => null,
            'paused_at' => null,
            'total_links' => 2,
            'total_domains' => 1,
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.campaigns.pause', $campaign))
            ->assertOk()
            ->assertJsonPath('message', 'Distribution paused.')
            ->assertJsonPath('campaign.status', 'Paused')
            ->assertJsonPath('campaign.is_paused', true)
            ->assertJsonPath('campaign.can_pause', false)
            ->assertJsonPath('campaign.can_resume', true);

        $this->assertNotNull($campaign->refresh()->paused_at);
        Queue::assertPushedOn('campaign-broadcasts', FlushCampaignProgressBroadcasts::class);
    }

    public function test_cannot_pause_completed_campaign(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $campaign = Campaign::factory()->for($user)->create([
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.campaigns.pause', $campaign))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Completed campaigns cannot be paused.');

        $this->assertNull($campaign->refresh()->paused_at);
    }

    public function test_resume_clears_pause_and_dispatches_incomplete_site_jobs(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $open = $this->domainFor($user, $category, $group, [
            'name' => 'open.example.test',
            'api_url' => 'https://open.example.test/api/status',
        ]);
        $done = $this->domainFor($user, $category, $group, [
            'name' => 'done.example.test',
            'api_url' => 'https://done.example.test/api/status',
        ]);

        $campaign = Campaign::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
            'total_domains' => 2,
            'total_links' => 1,
        ]);

        $openSite = CampaignSite::factory()->create([
            'campaign_id' => $campaign->id,
            'campaign_domain_id' => $open->id,
            'user_id' => $user->id,
            'completed_at' => null,
        ]);
        CampaignSite::factory()->create([
            'campaign_id' => $campaign->id,
            'campaign_domain_id' => $done->id,
            'user_id' => $user->id,
            'completed_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.campaigns.resume', $campaign))
            ->assertOk()
            ->assertJsonPath('message', 'Distribution resumed.')
            ->assertJsonPath('campaign.is_paused', false)
            ->assertJsonPath('campaign.can_pause', true)
            ->assertJsonPath('campaign.can_resume', false);

        $this->assertNull($campaign->refresh()->paused_at);

        Queue::assertPushed(DistributeCampaignToSite::class, 1);
        Queue::assertPushed(
            DistributeCampaignToSite::class,
            fn (DistributeCampaignToSite $job): bool => $job->campaignId === $campaign->id && $job->siteId === $openSite->id,
        );
        Queue::assertPushedOn('campaign-broadcasts', FlushCampaignProgressBroadcasts::class);
    }

    public function test_resume_without_started_at_dispatches_fan_out(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $campaign = Campaign::factory()->for($user)->create([
            'started_at' => null,
            'paused_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.campaigns.resume', $campaign))
            ->assertOk();

        Queue::assertPushed(
            DispatchCampaignDistribution::class,
            fn (DispatchCampaignDistribution $job): bool => $job->campaignId === $campaign->id,
        );
    }

    public function test_distribute_job_returns_without_posting_when_paused(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $campaign = Campaign::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
            'total_links' => 1,
            'total_domains' => 1,
        ]);
        $site = CampaignSite::factory()->create([
            'campaign_id' => $campaign->id,
            'campaign_domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_links' => 1,
            'total_chunks' => 1,
        ]);

        Http::preventStrayRequests();
        Http::fake();

        (new DistributeCampaignToSite($campaign->id, $site->id))->handle(
            app(HostResolver::class),
            app(GroupConcurrencyLimiter::class),
            app(RecordCampaignSiteChunkResult::class),
            app(RemoteBatchIdCollision::class),
            app(CampaignLinkAssignment::class),
        );

        Http::assertNothingSent();
        $this->assertNull($site->refresh()->completed_at);
    }

    public function test_retry_failed_domains_reopens_hard_failed_chunks_and_queues_fan_out(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Manual retry',
            'chunksize' => 100,
            'links_per_site' => 1,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $campaign = Campaign::query()->firstOrFail();
        $site = CampaignSite::query()->where('campaign_id', $campaign->id)->firstOrFail();
        $site->forceFill([
            'failed_chunks' => 1,
            'failed_links' => 1,
            'attempts' => 3,
            'last_error' => 'Invalid API key.',
            'completed_at' => now(),
            'failed_links_chunks_data' => [
                '1' => ['reason' => 'Invalid API key.', 'http_status' => 401],
            ],
        ])->save();
        $campaign->forceFill([
            'failed_count' => 1,
            'processed_count' => 1,
            'completed_at' => now(),
        ])->save();

        $this->actingAs($user)
            ->from(route('admin.campaigns.analysis', $campaign))
            ->post(route('admin.campaigns.retry-failed', $campaign), [
                'q' => '',
                'status' => 'all',
                'per_page' => 25,
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.message', 'Queued retry for 1 failed domain(s).');

        $site->refresh();
        $this->assertNull($site->completed_at);
        $this->assertSame(0, $site->attempts);
        $this->assertSame(0, $site->failed_chunks);
        $this->assertSame(0, $site->failed_links);
        $this->assertNull($site->failed_links_chunks_data);
        $this->assertNull($site->last_error);

        $campaign->refresh();
        $this->assertSame(0, $campaign->failed_count);
        $this->assertSame(0, $campaign->processed_count);
        $this->assertNull($campaign->completed_at);

        Queue::assertPushed(
            DispatchFailedCampaignSiteRetries::class,
            fn (DispatchFailedCampaignSiteRetries $job): bool => $job->campaignId === $campaign->id
                && $job->siteIds === [$site->id],
        );
    }

    public function test_paused_campaign_cannot_retry_failed_domains(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $campaign = Campaign::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
            'processed_count' => 1,
            'success_count' => 0,
            'failed_count' => 1,
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.campaigns.retry-failed', $campaign))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Resume distribution before retrying failed domains.');
    }

    /**
     * @return array{0: CampaignCategory, 1: CampaignGroup}
     */
    private function defaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);
        $category = CampaignCategory::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
        ]);
        $group = CampaignGroup::factory()->for($owner)->create([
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
    private function domainFor(User $user, CampaignCategory $category, CampaignGroup $group, array $extra = []): CampaignDomain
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
}

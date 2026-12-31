<?php

namespace Tests\Feature;

use App\Jobs\DispatchCampaignDistribution;
use App\Models\Campaign;
use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\CampaignLink;
use App\Models\CampaignSite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.campaigns.index'))
            ->assertRedirect(route('login'));
    }

    public function test_campaign_index_renders_workspace(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.campaigns.index'))
            ->assertOk()
            ->assertSeeText('Campaigns')
            ->assertSeeText('No campaigns yet')
            ->assertSeeText('New campaign')
            ->assertSee('campaignForm()', false)
            ->assertSee(route('admin.campaigns.store'), false);
    }

    public function test_creating_a_campaign_stores_per_site_assignments_and_chunk_ids(): void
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

        $response = $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Spring campaign',
            'chunksize' => 2,
            'links_per_site' => 2,
            'description' => 'Split links',
            'domain_ids' => [$first->id, $second->id],
            'keywords' => "alpha\nbeta\ngamma",
            'urls' => "https://example.test/a\nhttps://example.test/b\nhttps://example.test/c",
        ]);

        $response->assertCreated()
            ->assertJsonPath('message', 'Campaign created.')
            ->assertJsonPath('campaign.name', 'Spring campaign')
            ->assertJsonPath('campaign.links_per_site', 2)
            ->assertJsonPath('campaign.total_links', 3)
            ->assertJsonPath('campaign.total_domains', 2)
            ->assertJsonPath('campaign.delivery_total', 4)
            ->assertJsonPath('campaign.status', 'Processing');

        $campaign = Campaign::query()->firstOrFail();
        $this->assertSame(2, $campaign->links_per_site);
        $this->assertSame(3, CampaignLink::query()->count());
        $this->assertSame(2, CampaignSite::query()->count());

        $sites = CampaignSite::query()->orderBy('id')->get();
        $this->assertSame(2, (int) $sites[0]->total_links);
        $this->assertSame(2, (int) $sites[1]->total_links);
        $this->assertSame(1, (int) $sites[0]->total_chunks);
        $this->assertSame(1, (int) $sites[1]->total_chunks);

        $links = CampaignLink::query()->orderBy('id')->get();
        $assignmentCount = 0;
        $siteChunkIds = [(int) $sites[0]->id => [], (int) $sites[1]->id => []];
        $sitePositions = [(int) $sites[0]->id => [], (int) $sites[1]->id => []];

        foreach ($links as $link) {
            $assignedSites = $link->assigned_sites;
            $this->assertIsArray($assignedSites);
            $assignmentCount += count($assignedSites);

            foreach ($assignedSites as $entry) {
                $this->assertIsInt($entry['site_id']);
                $this->assertIsInt($entry['position']);
                $this->assertIsInt($entry['chunk_id']);
                $siteChunkIds[$entry['site_id']][] = $entry;
                $sitePositions[$entry['site_id']][] = $entry;
            }
        }

        $this->assertSame(4, $assignmentCount);

        usort($siteChunkIds[(int) $sites[0]->id], fn (array $left, array $right): int => $left['position'] <=> $right['position']);
        usort($sitePositions[(int) $sites[1]->id], fn (array $left, array $right): int => $left['position'] <=> $right['position']);

        $this->assertSame([1, 1], array_map(fn (array $entry): int => $entry['chunk_id'], $siteChunkIds[(int) $sites[0]->id]));
        $this->assertSame([1, 2], array_map(fn (array $entry): int => $entry['position'], $sitePositions[(int) $sites[1]->id]));

        Queue::assertPushed(DispatchCampaignDistribution::class, fn (DispatchCampaignDistribution $job): bool => $job->campaignId === $campaign->id);
    }

    public function test_local_domain_detach_removes_site_id_from_remaining_link_json(): void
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

        $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Detach campaign',
            'chunksize' => 2,
            'links_per_site' => 2,
            'domain_ids' => [$first->id, $second->id],
            'keywords' => "alpha\nbeta\ngamma",
            'urls' => "https://example.test/a\nhttps://example.test/b\nhttps://example.test/c",
        ])->assertCreated();

        $campaign = Campaign::query()->firstOrFail();
        $removedSite = CampaignSite::query()->where('campaign_domain_id', $first->id)->firstOrFail();
        $keptSite = CampaignSite::query()->where('campaign_domain_id', $second->id)->firstOrFail();

        $campaign->forceFill([
            'completed_at' => now(),
            'processed_count' => 2,
            'success_count' => 2,
        ])->save();
        CampaignSite::query()->where('campaign_id', $campaign->id)->update([
            'completed_links' => 2,
            'failed_links' => 0,
            'completed_at' => now(),
        ]);

        $this->actingAs($user)
            ->from(route('admin.campaigns.analysis', $campaign))
            ->post(route('admin.campaigns.remove-domains', $campaign), [
                'domain_ids' => [$first->id],
                'removal_mode' => 'local',
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('campaign_sites', ['id' => $removedSite->id]);
        $this->assertDatabaseHas('campaign_sites', ['id' => $keptSite->id]);

        foreach (CampaignLink::query()->where('campaign_id', $campaign->id)->get() as $link) {
            $siteIds = array_map(
                fn (array $entry): int => (int) $entry['site_id'],
                $link->assigned_sites,
            );

            $this->assertNotContains((int) $removedSite->id, $siteIds);
        }
    }

    public function test_links_per_site_below_one_returns_422(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Broken campaign',
            'chunksize' => 100,
            'links_per_site' => 0,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.links_per_site.0', 'Links per site must be at least 1.');
    }

    public function test_other_user_cannot_pause_destroy_or_retry_a_campaign(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $campaign = Campaign::factory()->for($owner)->create([
            'started_at' => now(),
            'completed_at' => null,
            'paused_at' => null,
        ]);

        $this->actingAs($other)
            ->postJson(route('admin.campaigns.pause', $campaign))
            ->assertNotFound();

        $this->actingAs($other)
            ->deleteJson(route('admin.campaigns.destroy', $campaign), ['mode' => 'local'])
            ->assertNotFound();

        $this->actingAs($other)
            ->postJson(route('admin.campaigns.retry-failed', $campaign))
            ->assertNotFound();

        $this->assertNull($campaign->refresh()->paused_at);
        $this->assertDatabaseHas('campaigns', ['id' => $campaign->id]);
    }

    public function test_store_rejects_another_users_campaign_domains(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($other)->postJson(route('admin.campaigns.store'), [
            'name' => 'Stolen domains',
            'chunksize' => 100,
            'links_per_site' => 1,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.domain_ids.0', 'Choose domains you can use.');

        $this->assertDatabaseCount('campaigns', 0);
    }

    public function test_campaign_pages_do_not_list_link_batches(): void
    {
        Queue::fake();

        $user = User::factory()->create(['role' => 'super_admin']);
        [$campaignCategory, $campaignGroup] = $this->defaults();
        $this->domainFor($user, $campaignCategory, $campaignGroup);

        $this->actingAs($user)
            ->get(route('admin.campaigns.index'))
            ->assertOk()
            ->assertDontSee('Links Batch')
            ->assertSee('campaign-domains', false);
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

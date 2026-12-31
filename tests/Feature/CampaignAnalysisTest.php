<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Campaign;
use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignAnalysisTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_campaign_analysis(): void
    {
        $campaign = Campaign::factory()->create();

        $this->get(route('admin.campaigns.analysis', $campaign))
            ->assertRedirect(route('login'));
    }

    public function test_campaign_analysis_shows_assigned_link_progress(): void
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
            'name' => 'Assigned analysis',
            'chunksize' => 100,
            'links_per_site' => 2,
            'domain_ids' => [$first->id, $second->id],
            'keywords' => "alpha\nbeta\ngamma",
            'urls' => "https://example.test/a\nhttps://example.test/b\nhttps://example.test/c",
        ])->assertCreated();

        $campaign = Campaign::query()->firstOrFail();

        $this->actingAs($user)
            ->get(route('admin.campaigns.analysis', $campaign))
            ->assertOk()
            ->assertSeeText('Assigned analysis')
            ->assertSeeText('Domain results')
            ->assertSeeText('one.example.test')
            ->assertSeeText('two.example.test')
            ->assertSeeText('4')
            ->assertSeeText('2 per site')
            ->assertDontSeeText('3 links × 2 domains')
            ->assertSee('campaignAnalysis(', false)
            ->assertDontSee('admin.batches', false);
    }

    public function test_other_user_cannot_open_campaign_analysis(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $campaign = Campaign::factory()->for($owner)->create();

        $this->actingAs($other)
            ->get(route('admin.campaigns.analysis', $campaign))
            ->assertNotFound();
    }

    public function test_campaign_analysis_lists_and_filters_client_links(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $keywords = [];
        $urls = [];

        for ($i = 1; $i <= 12; $i++) {
            $keywords[] = sprintf('keyword-%02d', $i);
            $urls[] = sprintf('https://example.test/link-%02d', $i);
        }

        $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Links analysis',
            'chunksize' => 10,
            'links_per_site' => 2,
            'domain_ids' => [$domain->id],
            'keywords' => implode("\n", $keywords),
            'urls' => implode("\n", $urls),
        ])->assertCreated();

        $campaign = Campaign::query()->firstOrFail();

        $this->actingAs($user)
            ->get(route('admin.campaigns.analysis', [
                'campaign' => $campaign,
                'tab' => 'links',
                'links_per_page' => 10,
            ]))
            ->assertOk()
            ->assertSeeText('Links in this campaign')
            ->assertSee('keyword-01')
            ->assertSee('maxlength="1000"', false)
            ->assertDontSee('keyword-12');

        $this->actingAs($user)
            ->getJson(route('admin.campaigns.analysis.links', [
                'campaign' => $campaign,
                'links_q' => 'keyword-12',
            ]))
            ->assertOk()
            ->assertJsonPath('links.0.keyword', 'keyword-12')
            ->assertJsonPath('links.0.url', 'https://example.test/link-12')
            ->assertJsonMissingPath('links.0.assigned_sites');
    }

    public function test_owner_can_load_campaign_analysis_domains_json(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'name' => 'analysis-json.example.test',
            'api_url' => 'https://analysis-json.example.test/api/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Domains json',
            'chunksize' => 100,
            'links_per_site' => 1,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $campaign = Campaign::query()->firstOrFail();

        $this->actingAs($user)
            ->getJson(route('admin.campaigns.analysis.domains', $campaign))
            ->assertOk()
            ->assertJsonPath('domains.0.name', 'analysis-json.example.test')
            ->assertJsonPath('meta.q', '')
            ->assertJsonPath('meta.status', 'all')
            ->assertJsonPath('meta.per_page', 25);
    }

    public function test_other_user_cannot_load_campaign_analysis_domains_json(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $campaign = Campaign::factory()->for($owner)->create();

        $this->actingAs($other)
            ->getJson(route('admin.campaigns.analysis.domains', $campaign))
            ->assertNotFound();
    }

    public function test_link_batch_analysis_stays_unchanged(): void
    {
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'name' => 'Unchanged batch analysis',
            'total_links' => 2,
            'total_domains' => 3,
        ]);

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', $batch))
            ->assertOk()
            ->assertSeeText('Unchanged batch analysis')
            ->assertSeeText('2 links × 3 domains')
            ->assertSee('batchAnalysis(', false)
            ->assertDontSee('admin.campaigns', false);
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

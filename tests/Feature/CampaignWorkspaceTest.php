<?php

namespace Tests\Feature;

use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_campaign_pages_submit_to_campaign_routes(): void
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        $this->campaignDefaults($user);

        $this->actingAs($user)->get(route('admin.campaign-domains.index'))
            ->assertOk()
            ->assertSee('action="'.route('admin.campaign-domains.store').'"', false)
            ->assertSee('data-destroy="'.url('/admin/campaign-domains').'"', false)
            ->assertDontSee('action="'.route('admin.domains.store').'"', false)
            ->assertSee(route('admin.campaign-domains.index'), false);

        $this->actingAs($user)->get(route('admin.campaign-categories.index'))
            ->assertOk()
            ->assertSee('action="'.route('admin.campaign-categories.store').'"', false)
            ->assertSee('data-destroy="'.url('/admin/campaign-categories').'"', false)
            ->assertDontSee('action="'.route('admin.categories.store').'"', false);

        $this->actingAs($user)->get(route('admin.campaign-groups.index'))
            ->assertOk()
            ->assertSee('action="'.route('admin.campaign-groups.store').'"', false)
            ->assertSee('data-destroy="'.url('/admin/campaign-groups').'"', false)
            ->assertDontSee('action="'.route('admin.groups.store').'"', false);
    }

    public function test_campaign_catalog_pages_use_campaign_titles(): void
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        $this->campaignDefaults($user);

        $this->actingAs($user)->get(route('admin.campaign-domains.index'))
            ->assertOk()
            ->assertSeeText('Campaign domains');

        $this->actingAs($user)->get(route('admin.campaign-categories.index'))
            ->assertOk()
            ->assertSeeText('Campaign categories');

        $this->actingAs($user)->get(route('admin.campaign-groups.index'))
            ->assertOk()
            ->assertSeeText('Campaign groups');

        $this->actingAs($user)->get(route('admin.domains.index'))
            ->assertOk()
            ->assertSee('<title>Domains — LDMS</title>', false)
            ->assertSee('<h1 class="text-3xl font-semibold tracking-tight text-ink">Domains</h1>', false);
    }

    public function test_campaign_domains_delete_dialog_says_campaign_instead_of_batch(): void
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        $this->campaignDefaults($user);

        $this->actingAs($user)->get(route('admin.campaign-domains.index'))
            ->assertOk()
            ->assertSee('Domains used by a campaign cannot be deleted.')
            ->assertDontSee('Domains used by a batch cannot be deleted.');

        $this->actingAs($user)->get(route('admin.domains.index'))
            ->assertOk()
            ->assertSee('Domains used by a batch cannot be deleted.')
            ->assertDontSee('Domains used by a campaign cannot be deleted.');
    }

    public function test_campaign_records_stay_invisible_on_link_batch_pages(): void
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        [$campaignCategory, $campaignGroup] = $this->campaignDefaults($user);
        [$category, $group] = $this->linkBatchDefaults($user);

        CampaignCategory::factory()->for($user)->create([
            'name' => 'Campaign Only Category',
            'slug' => 'campaign-only-category',
        ]);
        CampaignGroup::factory()->for($user)->create([
            'name' => 'Campaign Only Group',
            'slug' => 'campaign-only-group',
            'total_domains' => 0,
        ]);
        CampaignDomain::factory()->for($user)->create([
            'name' => 'campaign-only.example.test',
            'api_url' => 'https://campaign-only.example.test/api/status',
            'campaign_category_id' => $campaignCategory->id,
            'campaign_group_id' => $campaignGroup->id,
        ]);
        Domain::factory()->for($user)->create([
            'name' => 'batch-only.example.test',
            'api_url' => 'https://batch-only.example.test/api/status',
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);

        $this->actingAs($user)->get(route('admin.domains.index'))
            ->assertOk()
            ->assertSee('batch-only.example.test')
            ->assertDontSee('campaign-only.example.test');

        $this->actingAs($user)->get(route('admin.categories.index'))
            ->assertOk()
            ->assertDontSee('Campaign Only Category');

        $this->actingAs($user)->get(route('admin.groups.index'))
            ->assertOk()
            ->assertDontSee('Campaign Only Group');

        $this->actingAs($user)->getJson(route('admin.domains.index'))
            ->assertOk()
            ->assertJsonFragment(['name' => 'batch-only.example.test'])
            ->assertJsonMissing(['name' => 'campaign-only.example.test']);
    }

    public function test_the_same_host_can_exist_in_both_workspaces(): void
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        [$campaignCategory, $campaignGroup] = $this->campaignDefaults($user);
        [$category, $group] = $this->linkBatchDefaults($user);

        Domain::factory()->for($user)->create([
            'name' => 'shared-host.example.test',
            'api_url' => 'https://shared-host.example.test/api/status',
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);
        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.campaign-domains.store'), [
            'name' => 'shared-host.example.test',
            'api_key' => 'campaign-key',
            'category_id' => $campaignCategory->id,
            'group_id' => $campaignGroup->id,
        ])->assertCreated()
            ->assertJsonPath('domain.name', 'shared-host.example.test');

        $this->assertDatabaseHas('domains', ['name' => 'shared-host.example.test']);
        $this->assertDatabaseHas('campaign_domains', ['name' => 'shared-host.example.test']);
        $this->assertDatabaseCount('domains', 1);
        $this->assertDatabaseCount('campaign_domains', 1);
    }

    /**
     * @return array{0: CampaignCategory, 1: CampaignGroup}
     */
    private function campaignDefaults(User $owner): array
    {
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
     * @return array{0: Category, 1: Group}
     */
    private function linkBatchDefaults(User $owner): array
    {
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

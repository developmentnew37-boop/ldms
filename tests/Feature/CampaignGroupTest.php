<?php

namespace Tests\Feature;

use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampaignGroupTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.campaign-groups.index'))
            ->assertRedirect(route('login'));
    }

    public function test_signed_in_user_creates_a_campaign_group(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.campaign-groups.store'), [
            'name' => 'City desks',
            'description' => 'Local papers',
        ])->assertCreated()
            ->assertJsonPath('message', 'Group created.')
            ->assertJsonPath('group.name', 'City desks')
            ->assertJsonPath('group.slug', 'city-desks');

        $this->assertDatabaseHas('campaign_groups', [
            'name' => 'City desks',
            'slug' => 'city-desks',
            'user_id' => $user->id,
        ]);
        $this->assertDatabaseCount('groups', 0);
    }

    public function test_the_same_group_name_can_exist_in_both_workspaces(): void
    {
        $user = User::factory()->create();
        Group::factory()->for($user)->create([
            'name' => 'City desks',
            'slug' => 'city-desks',
        ]);

        $this->actingAs($user)->postJson(route('admin.campaign-groups.store'), [
            'name' => 'City desks',
        ])->assertCreated();

        $this->assertDatabaseHas('groups', ['slug' => 'city-desks']);
        $this->assertDatabaseHas('campaign_groups', ['slug' => 'city-desks']);
    }

    public function test_deleting_a_campaign_group_in_use_reassigns_campaign_domains(): void
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        $category = CampaignCategory::factory()->for($user)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
        ]);
        $default = CampaignGroup::factory()->for($user)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'total_domains' => 0,
        ]);
        $group = CampaignGroup::factory()->for($user)->create([
            'name' => 'City desks',
            'slug' => 'city-desks',
            'total_domains' => 1,
        ]);
        CampaignDomain::factory()->for($user)->create([
            'campaign_category_id' => $category->id,
            'campaign_group_id' => $group->id,
        ]);

        $this->actingAs($user)->deleteJson(route('admin.campaign-groups.destroy', $group), [
            'reassign' => true,
        ])->assertOk();

        $this->assertDatabaseMissing('campaign_groups', ['id' => $group->id]);
        $this->assertDatabaseHas('campaign_domains', [
            'campaign_group_id' => $default->id,
        ]);
        $this->assertSame(1, $default->refresh()->total_domains);
        $this->assertDatabaseCount('groups', 0);
    }
}

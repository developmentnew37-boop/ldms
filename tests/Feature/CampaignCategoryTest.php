<?php

namespace Tests\Feature;

use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampaignCategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.campaign-categories.index'))
            ->assertRedirect(route('login'));
    }

    public function test_signed_in_user_creates_a_campaign_category(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.campaign-categories.store'), [
            'name' => 'News',
            'description' => 'Daily papers',
        ])->assertCreated()
            ->assertJsonPath('message', 'Category created.')
            ->assertJsonPath('category.name', 'News')
            ->assertJsonPath('category.slug', 'news');

        $this->assertDatabaseHas('campaign_categories', [
            'name' => 'News',
            'slug' => 'news',
            'user_id' => $user->id,
        ]);
        $this->assertDatabaseCount('categories', 0);
    }

    public function test_the_same_category_name_can_exist_in_both_workspaces(): void
    {
        $user = User::factory()->create();
        Category::factory()->for($user)->create([
            'name' => 'News',
            'slug' => 'news',
        ]);

        $this->actingAs($user)->postJson(route('admin.campaign-categories.store'), [
            'name' => 'News',
        ])->assertCreated();

        $this->assertDatabaseHas('categories', ['slug' => 'news']);
        $this->assertDatabaseHas('campaign_categories', ['slug' => 'news']);
    }

    public function test_deleting_a_campaign_category_in_use_requires_reassign(): void
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        $default = CampaignCategory::factory()->for($user)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
        ]);
        $group = CampaignGroup::factory()->for($user)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'total_domains' => 1,
        ]);
        $category = CampaignCategory::factory()->for($user)->create([
            'name' => 'News',
            'slug' => 'news',
        ]);
        CampaignDomain::factory()->for($user)->create([
            'campaign_category_id' => $category->id,
            'campaign_group_id' => $group->id,
        ]);

        $this->actingAs($user)->deleteJson(route('admin.campaign-categories.destroy', $category))
            ->assertUnprocessable()
            ->assertJsonPath('requires_reassign', true);

        $this->actingAs($user)->deleteJson(route('admin.campaign-categories.destroy', $category), [
            'reassign' => true,
        ])->assertOk();

        $this->assertDatabaseMissing('campaign_categories', ['id' => $category->id]);
        $this->assertDatabaseHas('campaign_domains', [
            'campaign_category_id' => $default->id,
        ]);
        $this->assertDatabaseCount('categories', 0);
    }
}

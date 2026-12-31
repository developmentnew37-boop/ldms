<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WpCategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.wp-categories.index'))
            ->assertRedirect(route('login'));
    }

    public function test_signed_in_user_creates_a_wp_category(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.wp-categories.store'), [
            'name' => 'News',
            'description' => 'Daily papers',
        ])->assertCreated()
            ->assertJsonPath('message', 'Category created.')
            ->assertJsonPath('category.name', 'News')
            ->assertJsonPath('category.slug', 'news');

        $this->assertDatabaseHas('wp_categories', [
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

        $this->actingAs($user)->postJson(route('admin.wp-categories.store'), [
            'name' => 'News',
        ])->assertCreated();

        $this->assertDatabaseHas('categories', ['slug' => 'news']);
        $this->assertDatabaseHas('wp_categories', ['slug' => 'news']);
    }

    public function test_deleting_a_wp_category_in_use_requires_reassign(): void
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        $default = WpCategory::factory()->for($user)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
        ]);
        $group = WpGroup::factory()->for($user)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'total_domains' => 1,
        ]);
        $category = WpCategory::factory()->for($user)->create([
            'name' => 'News',
            'slug' => 'news',
        ]);
        WpDomain::factory()->for($user)->create([
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
        ]);

        $this->actingAs($user)->deleteJson(route('admin.wp-categories.destroy', $category))
            ->assertUnprocessable()
            ->assertJsonPath('requires_reassign', true);

        $this->actingAs($user)->deleteJson(route('admin.wp-categories.destroy', $category), [
            'reassign' => true,
        ])->assertOk();

        $this->assertDatabaseMissing('wp_categories', ['id' => $category->id]);
        $this->assertDatabaseHas('wp_domains', [
            'wp_category_id' => $default->id,
        ]);
        $this->assertDatabaseCount('categories', 0);
    }
}

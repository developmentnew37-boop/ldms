<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.categories.index'))
            ->assertRedirect(route('login'));
    }

    public function test_guest_json_post_returns_401(): void
    {
        $this->postJson(route('admin.categories.store'), [
            'name' => 'News',
        ])->assertUnauthorized();
    }

    public function test_signed_in_user_creates_a_category(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson(route('admin.categories.store'), [
            'name' => 'News',
            'description' => 'Daily papers',
        ]);

        $response->assertCreated()
            ->assertJsonPath('message', 'Category created.')
            ->assertJsonPath('category.name', 'News')
            ->assertJsonPath('category.slug', 'news')
            ->assertJsonPath('category.description', 'Daily papers');

        $this->assertDatabaseHas('categories', [
            'name' => 'News',
            'slug' => 'news',
            'description' => 'Daily papers',
            'user_id' => $user->id,
        ]);
    }

    public function test_duplicate_slug_returns_422(): void
    {
        $owner = User::factory()->create();
        Category::factory()->for($owner)->create([
            'name' => 'News',
            'slug' => 'news',
        ]);
        $other = User::factory()->create();

        $this->actingAs($other)->postJson(route('admin.categories.store'), [
            'name' => 'News',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A category with this name already exists.');

        $this->assertDatabaseCount('categories', 1);
    }

    public function test_missing_name_returns_422(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.categories.store'), [
            'name' => '',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Enter a name.');
    }

    public function test_name_longer_than_255_characters_returns_422(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.categories.store'), [
            'name' => str_repeat('a', 256),
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Name must be 255 characters or fewer.');
    }

    public function test_description_longer_than_500_characters_returns_422(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.categories.store'), [
            'name' => 'News',
            'description' => str_repeat('a', 501),
        ])->assertUnprocessable()
            ->assertJsonPath('errors.description.0', 'Description must be 500 characters or fewer.');
    }

    public function test_name_without_letters_or_numbers_returns_422(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.categories.store'), [
            'name' => '!!!',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Enter a name that contains letters or numbers.');

        $this->assertDatabaseCount('categories', 0);
    }

    public function test_user_does_not_see_another_users_category(): void
    {
        $owner = User::factory()->create();
        $reader = User::factory()->create();
        Category::factory()->for($owner)->create([
            'name' => 'Hidden desks',
            'slug' => 'hidden-desks',
        ]);
        Category::factory()->for($reader)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
        ]);

        $this->actingAs($reader)->get(route('admin.categories.index'))
            ->assertOk()
            ->assertSee('Visible desks')
            ->assertDontSee('Hidden desks');
    }

    public function test_category_name_is_escaped_on_the_page(): void
    {
        $user = User::factory()->create();
        Category::factory()->for($user)->create([
            'name' => '<script>alert(1)</script>',
            'slug' => 'script-alert',
        ]);

        $this->actingAs($user)->get(route('admin.categories.index'))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_editor_sees_the_default_category_and_not_another_users_category(): void
    {
        $default = $this->defaultCategory();
        $editor = User::factory()->create([
            'role' => 'editor',
            'name' => 'Eve Editor',
        ]);
        $other = User::factory()->create([
            'role' => 'editor',
            'name' => 'Hidden Owner',
        ]);
        Category::factory()->for($editor)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
        ]);
        Category::factory()->for($other)->create([
            'name' => 'Hidden desks',
            'slug' => 'hidden-desks',
        ]);

        $this->actingAs($editor)->get(route('admin.categories.index'))
            ->assertOk()
            ->assertSee($default->name)
            ->assertSee('Visible desks')
            ->assertDontSee('Hidden desks')
            ->assertDontSee('Hidden Owner');
    }

    public function test_admin_sees_every_category_once(): void
    {
        $default = $this->defaultCategory();
        $admin = User::factory()->create([
            'role' => 'admin',
            'name' => 'Ada Admin',
        ]);
        $editor = User::factory()->create([
            'role' => 'editor',
            'name' => 'Eve Editor',
        ]);
        Category::factory()->for($admin)->create([
            'name' => 'Admin desks',
            'slug' => 'admin-desks',
        ]);
        Category::factory()->for($editor)->create([
            'name' => 'Editor desks',
            'slug' => 'editor-desks',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.categories.index'));

        $response->assertOk()
            ->assertSee('Admin desks')
            ->assertSee('Editor desks')
            ->assertSee('Eve Editor')
            ->assertSee($default->name);

        $this->assertSame(1, substr_count($response->getContent(), '"slug":"default"'));
    }

    public function test_default_category_cannot_be_deleted(): void
    {
        $default = $this->defaultCategory();
        $admin = User::factory()->create(['role' => 'admin']);
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($admin)->deleteJson(route('admin.categories.destroy', $default))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The default category cannot be deleted.');

        $this->actingAs($editor)->deleteJson(route('admin.categories.destroy', $default))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The default category cannot be deleted.');

        $this->assertModelExists($default);
    }

    public function test_admin_deletes_another_users_category(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $editor = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($editor)->create([
            'name' => 'Editor desks',
            'slug' => 'editor-desks',
        ]);

        $this->actingAs($admin)->deleteJson(route('admin.categories.destroy', $category))
            ->assertOk()
            ->assertJsonPath('message', 'Category deleted.');

        $this->assertModelMissing($category);
    }

    public function test_editor_cannot_delete_another_users_category(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $other = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($other)->create([
            'name' => 'Hidden desks',
            'slug' => 'hidden-desks',
        ]);

        $this->actingAs($editor)->deleteJson(route('admin.categories.destroy', $category))
            ->assertNotFound();

        $this->assertModelExists($category);
    }

    public function test_guest_json_patch_returns_401(): void
    {
        $category = Category::factory()->create();

        $this->patchJson(route('admin.categories.update', $category), [
            'name' => 'News',
        ])->assertUnauthorized();
    }

    public function test_default_category_cannot_be_edited(): void
    {
        $default = $this->defaultCategory();
        $original = $default->only(['name', 'slug', 'description', 'is_default', 'user_id']);
        $admin = User::factory()->create(['role' => 'admin']);
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($admin)->patchJson(route('admin.categories.update', $default), [
            'name' => 'Changed',
            'description' => 'Nope',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'The default category cannot be edited.');

        $this->actingAs($editor)->patchJson(route('admin.categories.update', $default), [
            'name' => 'Changed',
            'description' => 'Nope',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'The default category cannot be edited.');

        $default->refresh();

        $this->assertSame($original, $default->only(['name', 'slug', 'description', 'is_default', 'user_id']));
    }

    public function test_editor_cannot_edit_another_users_category(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $other = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($other)->create([
            'name' => 'Hidden desks',
            'slug' => 'hidden-desks',
            'description' => 'Keep me',
        ]);

        $this->actingAs($editor)->patchJson(route('admin.categories.update', $category), [
            'name' => 'Changed',
        ])->assertNotFound();

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'Hidden desks',
            'slug' => 'hidden-desks',
            'description' => 'Keep me',
        ]);
    }

    public function test_editor_updates_their_own_category(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($editor)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
            'description' => 'Old copy',
        ]);

        $response = $this->actingAs($editor)->patchJson(route('admin.categories.update', $category), [
            'name' => 'City desks',
            'description' => 'New copy',
            'slug' => 'forced-slug',
            'is_default' => true,
            'user_id' => 999999,
        ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Category updated.')
            ->assertJsonPath('category.name', 'City desks')
            ->assertJsonPath('category.slug', 'city-desks')
            ->assertJsonPath('category.description', 'New copy')
            ->assertJsonPath('category.is_default', false);

        $this->assertArrayNotHasKey('owner', $response->json('category'));

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'City desks',
            'slug' => 'city-desks',
            'description' => 'New copy',
            'user_id' => $editor->id,
            'is_default' => false,
        ]);
    }

    public function test_editor_can_save_the_same_category_name(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($editor)->create([
            'name' => 'News',
            'slug' => 'news',
            'description' => 'Old copy',
        ]);

        $this->actingAs($editor)->patchJson(route('admin.categories.update', $category), [
            'name' => 'News',
            'description' => 'New copy',
        ])->assertOk()
            ->assertJsonPath('category.slug', 'news')
            ->assertJsonPath('category.description', 'New copy');

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'News',
            'slug' => 'news',
            'description' => 'New copy',
        ]);
    }

    public function test_slug_used_by_another_category_returns_422_when_editing(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $other = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($editor)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
            'description' => 'Old copy',
        ]);
        Category::factory()->for($other)->create([
            'name' => 'News',
            'slug' => 'news',
        ]);

        $this->actingAs($editor)->patchJson(route('admin.categories.update', $category), [
            'name' => 'News',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A category with this name already exists.');

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
            'description' => 'Old copy',
        ]);
    }

    public function test_name_without_letters_or_numbers_returns_422_when_editing(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($editor)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
        ]);

        $this->actingAs($editor)->patchJson(route('admin.categories.update', $category), [
            'name' => '!!!',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Enter a name that contains letters or numbers.');

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
        ]);
    }

    public function test_admin_updates_another_users_category_and_keeps_the_owner(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'name' => 'Ada Admin',
        ]);
        $editor = User::factory()->create([
            'role' => 'editor',
            'name' => 'Eve Editor',
        ]);
        $category = Category::factory()->for($editor)->create([
            'name' => 'Editor desks',
            'slug' => 'editor-desks',
        ]);

        $this->actingAs($admin)->patchJson(route('admin.categories.update', $category), [
            'name' => 'Shared desks',
            'description' => 'Moved copy',
        ])->assertOk()
            ->assertJsonPath('category.owner', 'Eve Editor')
            ->assertJsonPath('category.name', 'Shared desks')
            ->assertJsonPath('category.slug', 'shared-desks');

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'Shared desks',
            'slug' => 'shared-desks',
            'description' => 'Moved copy',
            'user_id' => $editor->id,
            'is_default' => false,
        ]);
    }

    public function test_editor_deletes_their_own_category(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($editor)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
        ]);

        $this->actingAs($editor)->deleteJson(route('admin.categories.destroy', $category))
            ->assertOk()
            ->assertJsonPath('message', 'Category deleted.');

        $this->assertModelMissing($category);
    }

    public function test_category_in_use_cannot_be_deleted_without_reassign(): void
    {
        $default = $this->defaultCategory();
        $editor = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($editor)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
        ]);
        $group = Group::factory()->for($editor)->create();
        Domain::factory()->for($editor)->create([
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);

        $this->actingAs($editor)->deleteJson(route('admin.categories.destroy', $category))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This category is in use.')
            ->assertJsonPath('requires_reassign', true)
            ->assertJsonPath('domains_count', 1);

        $this->assertModelExists($category);
        $this->assertDatabaseHas('domains', [
            'category_id' => $category->id,
        ]);
        $this->assertSame(0, Domain::query()->where('category_id', $default->id)->count());
    }

    public function test_category_in_use_is_deleted_after_reassigning_domains_to_default(): void
    {
        $default = $this->defaultCategory();
        $editor = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($editor)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
        ]);
        $group = Group::factory()->for($editor)->create();
        $domains = Domain::factory()->for($editor)->count(3)->create([
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);

        $this->actingAs($editor)->deleteJson(route('admin.categories.destroy', $category), [
            'reassign' => true,
        ])->assertOk()
            ->assertJsonPath('message', 'Category deleted.')
            ->assertJsonPath('reassigned', 3);

        $this->assertModelMissing($category);

        foreach ($domains as $domain) {
            $this->assertDatabaseHas('domains', [
                'id' => $domain->id,
                'category_id' => $default->id,
                'group_id' => $group->id,
            ]);
        }
    }

    public function test_category_index_includes_domains_count(): void
    {
        $this->defaultCategory();
        $editor = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($editor)->create([
            'name' => 'Counted desks',
            'slug' => 'counted-desks',
        ]);
        $group = Group::factory()->for($editor)->create();
        Domain::factory()->for($editor)->count(2)->create([
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);

        $this->actingAs($editor)->get(route('admin.categories.index'))
            ->assertOk()
            ->assertSee('"domains_count":2', false)
            ->assertSee('Counted desks');
    }

    private function defaultCategory(): Category
    {
        $owner = User::factory()->create(['role' => 'super_admin']);

        return Category::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
        ]);
    }
}

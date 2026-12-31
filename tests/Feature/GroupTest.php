<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GroupTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.groups.index'))
            ->assertRedirect(route('login'));
    }

    public function test_guest_json_post_returns_401(): void
    {
        $this->postJson(route('admin.groups.store'), [
            'name' => 'News',
        ])->assertUnauthorized();
    }

    public function test_guest_json_patch_returns_401(): void
    {
        $group = Group::factory()->create();

        $this->patchJson(route('admin.groups.update', $group), [
            'name' => 'News',
        ])->assertUnauthorized();
    }

    public function test_signed_in_user_creates_a_group(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson(route('admin.groups.store'), [
            'name' => 'News',
            'description' => 'Daily papers',
        ]);

        $response->assertCreated()
            ->assertJsonPath('message', 'Group created.')
            ->assertJsonPath('group.name', 'News')
            ->assertJsonPath('group.slug', 'news')
            ->assertJsonPath('group.description', 'Daily papers')
            ->assertJsonPath('group.is_default', false);

        $this->assertDatabaseHas('groups', [
            'name' => 'News',
            'slug' => 'news',
            'description' => 'Daily papers',
            'user_id' => $user->id,
            'is_default' => false,
            'total_domains' => 0,
        ]);
    }

    public function test_duplicate_slug_returns_422(): void
    {
        $owner = User::factory()->create();
        Group::factory()->for($owner)->create([
            'name' => 'News',
            'slug' => 'news',
        ]);
        $other = User::factory()->create();

        $this->actingAs($other)->postJson(route('admin.groups.store'), [
            'name' => 'News',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A group with this name already exists.');

        $this->assertDatabaseCount('groups', 1);
    }

    public function test_missing_name_returns_422(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.groups.store'), [
            'name' => '',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Enter a name.');
    }

    public function test_name_without_letters_or_numbers_returns_422(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.groups.store'), [
            'name' => '!!!',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Enter a name that contains letters or numbers.');

        $this->assertDatabaseCount('groups', 0);
    }

    public function test_editor_sees_the_default_group_and_not_another_users_group(): void
    {
        $default = $this->defaultGroup();
        $editor = User::factory()->create([
            'role' => 'editor',
            'name' => 'Eve Editor',
        ]);
        $other = User::factory()->create([
            'role' => 'editor',
            'name' => 'Hidden Owner',
        ]);
        Group::factory()->for($editor)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
        ]);
        Group::factory()->for($other)->create([
            'name' => 'Hidden desks',
            'slug' => 'hidden-desks',
        ]);

        $this->actingAs($editor)->get(route('admin.groups.index'))
            ->assertOk()
            ->assertSee($default->name)
            ->assertSee('Visible desks')
            ->assertDontSee('Hidden desks')
            ->assertDontSee('Hidden Owner');
    }

    public function test_admin_sees_every_group_once_and_the_default_group_is_id_1(): void
    {
        $default = $this->defaultGroup();
        $admin = User::factory()->create([
            'role' => 'admin',
            'name' => 'Ada Admin',
        ]);
        $editor = User::factory()->create([
            'role' => 'editor',
            'name' => 'Eve Editor',
        ]);
        Group::factory()->for($admin)->create([
            'name' => 'Admin desks',
            'slug' => 'admin-desks',
        ]);
        Group::factory()->for($editor)->create([
            'name' => 'Editor desks',
            'slug' => 'editor-desks',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.groups.index'));

        $response->assertOk()
            ->assertSee('Admin desks')
            ->assertSee('Editor desks')
            ->assertSee('Eve Editor')
            ->assertSee($default->name);

        $this->assertSame(1, $default->id);
        $this->assertSame(1, substr_count($response->getContent(), '"slug":"default"'));
    }

    public function test_default_group_cannot_be_deleted(): void
    {
        $default = $this->defaultGroup();
        $admin = User::factory()->create(['role' => 'admin']);
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($admin)->deleteJson(route('admin.groups.destroy', $default))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The default group cannot be deleted.');

        $this->actingAs($editor)->deleteJson(route('admin.groups.destroy', $default))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The default group cannot be deleted.');

        $this->assertModelExists($default);
    }

    public function test_admin_deletes_another_users_group(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $editor = User::factory()->create(['role' => 'editor']);
        $group = Group::factory()->for($editor)->create([
            'name' => 'Editor desks',
            'slug' => 'editor-desks',
        ]);

        $this->actingAs($admin)->deleteJson(route('admin.groups.destroy', $group))
            ->assertOk()
            ->assertJsonPath('message', 'Group deleted.');

        $this->assertModelMissing($group);
    }

    public function test_editor_cannot_delete_another_users_group(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $other = User::factory()->create(['role' => 'editor']);
        $group = Group::factory()->for($other)->create([
            'name' => 'Hidden desks',
            'slug' => 'hidden-desks',
        ]);

        $this->actingAs($editor)->deleteJson(route('admin.groups.destroy', $group))
            ->assertNotFound();

        $this->assertModelExists($group);
    }

    public function test_group_in_use_cannot_be_deleted_without_reassign(): void
    {
        $default = $this->defaultGroup();
        $editor = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($editor)->create();
        $group = Group::factory()->for($editor)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
        ]);
        Domain::factory()->for($editor)->create([
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);

        $this->actingAs($editor)->deleteJson(route('admin.groups.destroy', $group))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This group is in use.')
            ->assertJsonPath('requires_reassign', true)
            ->assertJsonPath('domains_count', 1);

        $this->assertModelExists($group);
        $this->assertDatabaseHas('domains', [
            'group_id' => $group->id,
        ]);
        $this->assertSame(0, Domain::query()->where('group_id', $default->id)->count());
    }

    public function test_group_in_use_is_deleted_after_reassigning_domains_to_default(): void
    {
        $default = $this->defaultGroup();
        $editor = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($editor)->create();
        $group = Group::factory()->for($editor)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
            'total_domains' => 3,
        ]);
        $domains = Domain::factory()->for($editor)->count(3)->create([
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);

        $this->actingAs($editor)->deleteJson(route('admin.groups.destroy', $group), [
            'reassign' => true,
        ])->assertOk()
            ->assertJsonPath('message', 'Group deleted.')
            ->assertJsonPath('reassigned', 3);

        $this->assertModelMissing($group);

        foreach ($domains as $domain) {
            $this->assertDatabaseHas('domains', [
                'id' => $domain->id,
                'group_id' => $default->id,
                'category_id' => $category->id,
            ]);
        }

        $this->assertSame(3, (int) $default->fresh()->total_domains);
    }

    public function test_group_index_includes_domains_count(): void
    {
        $this->defaultGroup();
        $editor = User::factory()->create(['role' => 'editor']);
        $category = Category::factory()->for($editor)->create();
        $group = Group::factory()->for($editor)->create([
            'name' => 'Counted desks',
            'slug' => 'counted-desks',
        ]);
        Domain::factory()->for($editor)->count(2)->create([
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);

        $this->actingAs($editor)->get(route('admin.groups.index'))
            ->assertOk()
            ->assertSee('"domains_count":2', false)
            ->assertSee('Counted desks');
    }

    public function test_default_group_cannot_be_edited(): void
    {
        $default = $this->defaultGroup();
        $original = $default->only(['id', 'name', 'slug', 'description', 'is_default', 'user_id']);
        $admin = User::factory()->create(['role' => 'admin']);
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($admin)->patchJson(route('admin.groups.update', $default), [
            'name' => 'Changed',
            'description' => 'Nope',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'The default group cannot be edited.');

        $this->actingAs($editor)->patchJson(route('admin.groups.update', $default), [
            'name' => 'Changed',
            'description' => 'Nope',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'The default group cannot be edited.');

        $default->refresh();

        $this->assertSame($original, $default->only(['id', 'name', 'slug', 'description', 'is_default', 'user_id']));
    }

    public function test_editor_cannot_edit_another_users_group(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $other = User::factory()->create(['role' => 'editor']);
        $group = Group::factory()->for($other)->create([
            'name' => 'Hidden desks',
            'slug' => 'hidden-desks',
            'description' => 'Keep me',
        ]);

        $this->actingAs($editor)->patchJson(route('admin.groups.update', $group), [
            'name' => 'Changed',
        ])->assertNotFound();

        $this->assertDatabaseHas('groups', [
            'id' => $group->id,
            'name' => 'Hidden desks',
            'slug' => 'hidden-desks',
            'description' => 'Keep me',
        ]);
    }

    public function test_editor_updates_their_own_group(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $group = Group::factory()->for($editor)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
            'description' => 'Old copy',
        ]);

        $response = $this->actingAs($editor)->patchJson(route('admin.groups.update', $group), [
            'name' => 'City desks',
            'description' => 'New copy',
            'slug' => 'forced-slug',
            'is_default' => true,
            'user_id' => 999999,
            'total_domains' => 9,
        ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Group updated.')
            ->assertJsonPath('group.name', 'City desks')
            ->assertJsonPath('group.slug', 'city-desks')
            ->assertJsonPath('group.description', 'New copy')
            ->assertJsonPath('group.is_default', false);

        $this->assertArrayNotHasKey('owner', $response->json('group'));

        $this->assertDatabaseHas('groups', [
            'id' => $group->id,
            'name' => 'City desks',
            'slug' => 'city-desks',
            'description' => 'New copy',
            'user_id' => $editor->id,
            'is_default' => false,
            'total_domains' => 0,
        ]);
    }

    public function test_editor_can_save_the_same_group_name(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $group = Group::factory()->for($editor)->create([
            'name' => 'News',
            'slug' => 'news',
            'description' => 'Old copy',
        ]);

        $this->actingAs($editor)->patchJson(route('admin.groups.update', $group), [
            'name' => 'News',
            'description' => 'New copy',
        ])->assertOk()
            ->assertJsonPath('group.slug', 'news')
            ->assertJsonPath('group.description', 'New copy');
    }

    public function test_slug_used_by_another_group_returns_422_when_editing(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);
        $other = User::factory()->create(['role' => 'editor']);
        $group = Group::factory()->for($editor)->create([
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
            'description' => 'Old copy',
        ]);
        Group::factory()->for($other)->create([
            'name' => 'News',
            'slug' => 'news',
        ]);

        $this->actingAs($editor)->patchJson(route('admin.groups.update', $group), [
            'name' => 'News',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A group with this name already exists.');

        $this->assertDatabaseHas('groups', [
            'id' => $group->id,
            'name' => 'Visible desks',
            'slug' => 'visible-desks',
            'description' => 'Old copy',
        ]);
    }

    public function test_admin_updates_another_users_group_and_keeps_the_owner(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'name' => 'Ada Admin',
        ]);
        $editor = User::factory()->create([
            'role' => 'editor',
            'name' => 'Eve Editor',
        ]);
        $group = Group::factory()->for($editor)->create([
            'name' => 'Editor desks',
            'slug' => 'editor-desks',
        ]);

        $this->actingAs($admin)->patchJson(route('admin.groups.update', $group), [
            'name' => 'Shared desks',
            'description' => 'Moved copy',
        ])->assertOk()
            ->assertJsonPath('group.owner', 'Eve Editor')
            ->assertJsonPath('group.name', 'Shared desks')
            ->assertJsonPath('group.slug', 'shared-desks');

        $this->assertDatabaseHas('groups', [
            'id' => $group->id,
            'user_id' => $editor->id,
            'is_default' => false,
            'name' => 'Shared desks',
        ]);
    }

    public function test_group_name_is_escaped_on_the_page(): void
    {
        $user = User::factory()->create();
        Group::factory()->for($user)->create([
            'name' => '<script>alert(1)</script>',
            'slug' => 'script-alert',
        ]);

        $this->actingAs($user)->get(route('admin.groups.index'))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    private function defaultGroup(): Group
    {
        $owner = User::factory()->create(['role' => 'super_admin']);

        DB::statement(
            'insert into groups (id, name, slug, description, total_domains, is_default, user_id, created_at, updated_at) overriding system value values (1, ?, ?, null, 0, true, ?, current_timestamp, current_timestamp)',
            ['Default', 'default', $owner->id],
        );
        DB::statement("select setval(pg_get_serial_sequence('groups', 'id'), (select max(id) from groups))");

        return Group::query()->findOrFail(1);
    }
}

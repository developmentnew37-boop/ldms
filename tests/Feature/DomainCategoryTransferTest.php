<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DomainCategoryTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_transfer_categories(): void
    {
        $this->postJson(route('admin.domains.transfer-category'), [
            'category_id' => 1,
            'domain_ids' => [1],
        ])->assertUnauthorized();
    }

    public function test_admin_transfers_multiple_domains_by_id_and_keeps_group(): void
    {
        [$defaultCategory, $group] = $this->defaults();
        $target = Category::factory()->for(User::factory()->create(['role' => 'super_admin']))->create([
            'name' => 'Retail',
            'slug' => 'retail',
            'is_default' => false,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $first = $this->domainFor($admin, $defaultCategory, $group, [
            'name' => 'alpha.example',
            'api_url' => 'https://alpha.example/api/status',
        ]);
        $second = $this->domainFor($admin, $defaultCategory, $group, [
            'name' => 'beta.example',
            'api_url' => 'https://beta.example/api/status',
        ]);
        $groupTotal = $group->refresh()->total_domains;

        $this->actingAs($admin)->postJson(route('admin.domains.transfer-category'), [
            'category_id' => $target->id,
            'domain_ids' => [$first->id, $second->id],
        ])->assertOk()
            ->assertJsonPath('transferred', 2)
            ->assertJsonPath('already_in_category', 0)
            ->assertJsonPath('skipped', 0)
            ->assertJsonPath('not_found', []);

        $this->assertSame($target->id, $first->refresh()->category_id);
        $this->assertSame($target->id, $second->refresh()->category_id);
        $this->assertSame($group->id, $first->group_id);
        $this->assertSame($group->id, $second->group_id);
        $this->assertSame($groupTotal, $group->refresh()->total_domains);
    }

    public function test_paste_names_normalize_and_report_not_found(): void
    {
        [$defaultCategory, $group] = $this->defaults();
        $target = Category::factory()->create([
            'name' => 'Retail',
            'slug' => 'retail',
            'is_default' => false,
            'user_id' => User::factory()->create(['role' => 'super_admin'])->id,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $domain = $this->domainFor($admin, $defaultCategory, $group, [
            'name' => 'alpha.example',
            'api_url' => 'https://alpha.example/api/status',
        ]);

        $this->actingAs($admin)->postJson(route('admin.domains.transfer-category'), [
            'category_id' => $target->id,
            'names' => [
                'https://Alpha.Example/path',
                'missing.example',
                'not a host',
            ],
        ])->assertOk()
            ->assertJsonPath('transferred', 1)
            ->assertJsonPath('not_found.0', 'not a host')
            ->assertJsonPath('not_found.1', 'missing.example');

        $this->assertSame($target->id, $domain->refresh()->category_id);
        $this->assertSame($group->id, $domain->group_id);
    }

    public function test_already_in_category_is_counted_separately(): void
    {
        [$defaultCategory, $group] = $this->defaults();
        $admin = User::factory()->create(['role' => 'admin']);
        $domain = $this->domainFor($admin, $defaultCategory, $group);

        $this->actingAs($admin)->postJson(route('admin.domains.transfer-category'), [
            'category_id' => $defaultCategory->id,
            'domain_ids' => [$domain->id],
        ])->assertOk()
            ->assertJsonPath('transferred', 0)
            ->assertJsonPath('already_in_category', 1);

        $this->assertSame($defaultCategory->id, $domain->refresh()->category_id);
    }

    public function test_editor_cannot_use_another_users_category(): void
    {
        [$defaultCategory, $group] = $this->defaults();
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($editor, $defaultCategory, $group);
        $hidden = Category::factory()->for(User::factory()->create(['role' => 'editor']))->create([
            'name' => 'Hidden',
            'slug' => 'hidden',
        ]);

        $this->actingAs($editor)->postJson(route('admin.domains.transfer-category'), [
            'category_id' => $hidden->id,
            'domain_ids' => [$domain->id],
        ])->assertUnprocessable()
            ->assertJsonPath('errors.category_id.0', 'Choose a category you can use.');

        $this->assertSame($defaultCategory->id, $domain->refresh()->category_id);
    }

    public function test_editor_skips_another_users_domain_by_id_and_name(): void
    {
        [$defaultCategory, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $target = Category::factory()->for($editor)->create([
            'name' => 'Mine',
            'slug' => 'mine',
        ]);
        $foreign = $this->domainFor($owner, $defaultCategory, $group, [
            'name' => 'foreign.example',
            'api_url' => 'https://foreign.example/api/status',
        ]);
        $own = $this->domainFor($editor, $defaultCategory, $group, [
            'name' => 'own.example',
            'api_url' => 'https://own.example/api/status',
        ]);

        $this->actingAs($editor)->postJson(route('admin.domains.transfer-category'), [
            'category_id' => $target->id,
            'domain_ids' => [$foreign->id, $own->id],
            'names' => ['foreign.example'],
        ])->assertOk()
            ->assertJsonPath('transferred', 1)
            ->assertJsonPath('skipped', 2);

        $this->assertSame($defaultCategory->id, $foreign->refresh()->category_id);
        $this->assertSame($target->id, $own->refresh()->category_id);
    }

    public function test_empty_selection_returns_validation_error(): void
    {
        [$defaultCategory] = $this->defaults();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->postJson(route('admin.domains.transfer-category'), [
            'category_id' => $defaultCategory->id,
            'domain_ids' => [],
            'names' => [],
        ])->assertUnprocessable()
            ->assertJsonPath('errors.domain_ids.0', 'Select domains or paste a name list.');
    }

    public function test_transfer_options_returns_slim_scoped_rows(): void
    {
        [$defaultCategory, $group] = $this->defaults();
        $editor = User::factory()->create(['role' => 'editor']);
        $other = User::factory()->create(['role' => 'editor']);
        $this->domainFor($editor, $defaultCategory, $group, [
            'name' => 'visible.example',
            'api_url' => 'https://visible.example/api/status',
        ]);
        $this->domainFor($other, $defaultCategory, $group, [
            'name' => 'hidden.example',
            'api_url' => 'https://hidden.example/api/status',
        ]);

        $this->actingAs($editor)->getJson(route('admin.domains.transfer-options', [
            'q' => 'visible',
        ]))->assertOk()
            ->assertJsonPath('domains.0.name', 'visible.example')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonMissingPath('domains.0.api_key')
            ->assertJsonMissingPath('domains.0.connection');
    }

    /**
     * @return array{0: Category, 1: Group}
     */
    private function defaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);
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

    /**
     * @param  array<string, mixed>  $extra
     */
    private function domainFor(User $user, Category $category, Group $group, array $extra = []): Domain
    {
        $domain = Domain::factory()->for($user)->create([
            'name' => 'aangankrafts.shop',
            'api_url' => 'https://aangankrafts.shop/api/status',
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
            ...$extra,
        ]);

        $group->increment('total_domains');

        return $domain;
    }
}

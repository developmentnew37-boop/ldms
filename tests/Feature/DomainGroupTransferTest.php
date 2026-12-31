<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DomainGroupTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_transfer_groups(): void
    {
        $this->postJson(route('admin.domains.transfer-group'), [
            'group_id' => 1,
            'domain_ids' => [1],
        ])->assertUnauthorized();
    }

    public function test_admin_transfers_domains_between_groups_and_recounts_totals(): void
    {
        [$category, $defaultGroup] = $this->defaults();
        $target = Group::factory()->for(User::factory()->create(['role' => 'super_admin']))->create([
            'name' => 'Retail',
            'slug' => 'retail',
            'is_default' => false,
            'total_domains' => 0,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $first = $this->domainFor($admin, $category, $defaultGroup, [
            'name' => 'alpha.example',
            'api_url' => 'https://alpha.example/api/status',
        ]);
        $second = $this->domainFor($admin, $category, $defaultGroup, [
            'name' => 'beta.example',
            'api_url' => 'https://beta.example/api/status',
        ]);

        $this->assertSame(2, $defaultGroup->refresh()->total_domains);

        $this->actingAs($admin)->postJson(route('admin.domains.transfer-group'), [
            'group_id' => $target->id,
            'domain_ids' => [$first->id, $second->id],
        ])->assertOk()
            ->assertJsonPath('transferred', 2)
            ->assertJsonPath('already_in_group', 0)
            ->assertJsonPath('skipped', 0)
            ->assertJsonPath('not_found', []);

        $this->assertSame($target->id, $first->refresh()->group_id);
        $this->assertSame($target->id, $second->refresh()->group_id);
        $this->assertSame($category->id, $first->category_id);
        $this->assertSame($category->id, $second->category_id);
        $this->assertSame(0, $defaultGroup->refresh()->total_domains);
        $this->assertSame(2, $target->refresh()->total_domains);
    }

    public function test_paste_names_move_group_and_report_not_found(): void
    {
        [$category, $defaultGroup] = $this->defaults();
        $target = Group::factory()->for(User::factory()->create(['role' => 'super_admin']))->create([
            'name' => 'Retail',
            'slug' => 'retail',
            'is_default' => false,
            'total_domains' => 0,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $domain = $this->domainFor($admin, $category, $defaultGroup, [
            'name' => 'alpha.example',
            'api_url' => 'https://alpha.example/api/status',
        ]);

        $this->actingAs($admin)->postJson(route('admin.domains.transfer-group'), [
            'group_id' => $target->id,
            'names' => [
                'https://Alpha.Example/path',
                'missing.example',
            ],
        ])->assertOk()
            ->assertJsonPath('transferred', 1)
            ->assertJsonPath('not_found.0', 'missing.example');

        $this->assertSame($target->id, $domain->refresh()->group_id);
        $this->assertSame($category->id, $domain->category_id);
        $this->assertSame(0, $defaultGroup->refresh()->total_domains);
        $this->assertSame(1, $target->refresh()->total_domains);
    }

    public function test_already_in_group_is_counted_separately(): void
    {
        [$category, $defaultGroup] = $this->defaults();
        $admin = User::factory()->create(['role' => 'admin']);
        $domain = $this->domainFor($admin, $category, $defaultGroup);
        $total = $defaultGroup->refresh()->total_domains;

        $this->actingAs($admin)->postJson(route('admin.domains.transfer-group'), [
            'group_id' => $defaultGroup->id,
            'domain_ids' => [$domain->id],
        ])->assertOk()
            ->assertJsonPath('transferred', 0)
            ->assertJsonPath('already_in_group', 1);

        $this->assertSame($defaultGroup->id, $domain->refresh()->group_id);
        $this->assertSame($total, $defaultGroup->refresh()->total_domains);
    }

    public function test_editor_cannot_use_another_users_group(): void
    {
        [$category, $defaultGroup] = $this->defaults();
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($editor, $category, $defaultGroup);
        $hidden = Group::factory()->for(User::factory()->create(['role' => 'editor']))->create([
            'name' => 'Hidden',
            'slug' => 'hidden',
            'total_domains' => 0,
        ]);

        $this->actingAs($editor)->postJson(route('admin.domains.transfer-group'), [
            'group_id' => $hidden->id,
            'domain_ids' => [$domain->id],
        ])->assertUnprocessable()
            ->assertJsonPath('errors.group_id.0', 'Choose a group you can use.');

        $this->assertSame($defaultGroup->id, $domain->refresh()->group_id);
    }

    public function test_editor_skips_another_users_domain(): void
    {
        [$category, $defaultGroup] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $target = Group::factory()->for($editor)->create([
            'name' => 'Mine',
            'slug' => 'mine',
            'total_domains' => 0,
        ]);
        $foreign = $this->domainFor($owner, $category, $defaultGroup, [
            'name' => 'foreign.example',
            'api_url' => 'https://foreign.example/api/status',
        ]);
        $own = $this->domainFor($editor, $category, $defaultGroup, [
            'name' => 'own.example',
            'api_url' => 'https://own.example/api/status',
        ]);

        $this->actingAs($editor)->postJson(route('admin.domains.transfer-group'), [
            'group_id' => $target->id,
            'domain_ids' => [$foreign->id, $own->id],
            'names' => ['foreign.example'],
        ])->assertOk()
            ->assertJsonPath('transferred', 1)
            ->assertJsonPath('skipped', 2);

        $this->assertSame($defaultGroup->id, $foreign->refresh()->group_id);
        $this->assertSame($target->id, $own->refresh()->group_id);
        $this->assertSame($category->id, $own->category_id);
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

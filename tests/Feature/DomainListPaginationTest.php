<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DomainListPaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_json_index_returns_one_page_with_default_per_page_of_fifty(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();

        foreach (range(1, 55) as $index) {
            $this->domainFor($user, $category, $group, [
                'name' => "shop-{$index}.example",
                'api_url' => "https://shop-{$index}.example/api/status",
                'api_key' => "key-{$index}",
                'connection_status' => Domain::CONNECTION_CONNECTED,
                'last_checked_at' => now(),
            ]);
        }

        $response = $this->actingAs($user)->getJson(route('admin.domains.index'));

        $response->assertOk()
            ->assertJsonPath('meta.per_page', 50)
            ->assertJsonPath('meta.total', 55)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.unfiltered_total', 55)
            ->assertJsonPath('summary.connected', 55)
            ->assertJsonCount(50, 'domains');
    }

    public function test_json_index_filters_by_connection_and_host_pressure(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();

        $this->domainFor($user, $category, $group, [
            'name' => 'connected.example',
            'api_url' => 'https://connected.example/api/status',
            'api_key' => 'connected-key',
            'connection_status' => Domain::CONNECTION_CONNECTED,
            'last_checked_at' => now(),
        ]);
        $this->domainFor($user, $category, $group, [
            'name' => 'invalid.example',
            'api_url' => 'https://invalid.example/api/status',
            'api_key' => 'invalid-key',
            'connection_status' => Domain::CONNECTION_INVALID,
            'last_checked_at' => now(),
            'last_error' => 401,
        ]);
        $this->domainFor($user, $category, $group, [
            'name' => 'pressure.example',
            'api_url' => 'https://pressure.example/api/status',
            'api_key' => 'pressure-key',
            'connection_status' => Domain::CONNECTION_UNREACHABLE,
            'last_checked_at' => now(),
            'last_error' => 503,
        ]);
        $this->domainFor($user, $category, $group, [
            'name' => 'checking.example',
            'api_url' => 'https://checking.example/api/status',
            'api_key' => 'checking-key',
            'connection_status' => Domain::CONNECTION_CHECKING,
            'last_checked_at' => null,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.domains.index', ['connection' => 'attention']))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('summary.attention', 2)
            ->assertJsonPath('summary.hostPressure', 1);

        $this->actingAs($user)
            ->getJson(route('admin.domains.index', ['connection' => 'host_pressure']))
            ->assertOk()
            ->assertJsonCount(1, 'domains')
            ->assertJsonPath('domains.0.name', 'pressure.example');

        $this->actingAs($user)
            ->getJson(route('admin.domains.index', ['q' => 'checking.example']))
            ->assertOk()
            ->assertJsonCount(1, 'domains')
            ->assertJsonPath('domains.0.name', 'checking.example')
            ->assertJsonPath('pending_ids.0', Domain::query()->where('name', 'checking.example')->value('id'));
    }

    public function test_html_index_embeds_at_most_one_page_of_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();

        foreach (range(1, 52) as $index) {
            $this->domainFor($user, $category, $group, [
                'name' => "page-{$index}.example",
                'api_url' => "https://page-{$index}.example/api/status",
                'api_key' => "page-key-{$index}",
                'connection_status' => Domain::CONNECTION_CONNECTED,
                'last_checked_at' => now(),
            ]);
        }

        $this->actingAs($user)
            ->get(route('admin.domains.index'))
            ->assertOk()
            ->assertSee('data-domains=', false)
            ->assertSee('data-meta=', false)
            ->assertSee('data-summary=', false)
            ->assertSee('data-pending-ids=', false)
            ->assertSee('page-52.example', false)
            ->assertDontSee('page-1.example', false)
            ->assertDontSee('page-2.example', false);
    }

    public function test_json_index_filters_by_category_and_group_and_scopes_summary(): void
    {
        [$defaultCategory, $defaultGroup] = $this->defaults();
        $owner = User::factory()->create(['role' => 'super_admin']);
        $retail = Category::factory()->for($owner)->create([
            'name' => 'Retail',
            'slug' => 'retail',
            'is_default' => false,
        ]);
        $west = Group::factory()->for($owner)->create([
            'name' => 'West',
            'slug' => 'west',
            'is_default' => false,
            'total_domains' => 0,
        ]);
        $user = User::factory()->create();

        $this->domainFor($user, $defaultCategory, $defaultGroup, [
            'name' => 'default.example',
            'api_url' => 'https://default.example/api/status',
            'api_key' => 'default-key',
            'connection_status' => Domain::CONNECTION_CONNECTED,
            'last_checked_at' => now(),
        ]);
        $this->domainFor($user, $retail, $defaultGroup, [
            'name' => 'retail-default-group.example',
            'api_url' => 'https://retail-default-group.example/api/status',
            'api_key' => 'retail-default-key',
            'connection_status' => Domain::CONNECTION_CHECKING,
            'last_checked_at' => null,
        ]);
        $this->domainFor($user, $retail, $west, [
            'name' => 'retail-west.example',
            'api_url' => 'https://retail-west.example/api/status',
            'api_key' => 'retail-west-key',
            'connection_status' => Domain::CONNECTION_CONNECTED,
            'last_checked_at' => now(),
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.domains.index', ['category_id' => $retail->id]))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.unfiltered_total', 3)
            ->assertJsonPath('summary.connected', 1)
            ->assertJsonPath('summary.checking', 1)
            ->assertJsonCount(2, 'domains');

        $this->actingAs($user)
            ->getJson(route('admin.domains.index', [
                'category_id' => $retail->id,
                'group_id' => $west->id,
            ]))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.unfiltered_total', 3)
            ->assertJsonPath('summary.connected', 1)
            ->assertJsonPath('summary.checking', 0)
            ->assertJsonPath('domains.0.name', 'retail-west.example');
    }

    public function test_editor_json_index_is_scoped_to_own_domains(): void
    {
        [$category, $group] = $this->defaults();
        $editor = User::factory()->create(['role' => 'editor']);
        $other = User::factory()->create(['role' => 'editor']);
        $this->domainFor($editor, $category, $group, [
            'name' => 'mine.example',
            'api_url' => 'https://mine.example/api/status',
            'api_key' => 'mine-key',
            'connection_status' => Domain::CONNECTION_CONNECTED,
            'last_checked_at' => now(),
        ]);
        $this->domainFor($other, $category, $group, [
            'name' => 'theirs.example',
            'api_url' => 'https://theirs.example/api/status',
            'api_key' => 'their-key',
            'connection_status' => Domain::CONNECTION_CONNECTED,
            'last_checked_at' => now(),
        ]);

        $names = $this->actingAs($editor)
            ->getJson(route('admin.domains.index'))
            ->assertOk()
            ->assertJsonCount(1, 'domains')
            ->assertJsonPath('domains.0.name', 'mine.example')
            ->json('domains.*.name');

        $this->assertSame(['mine.example'], $names);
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
        ]);

        return [$category, $group];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function domainFor(User $user, Category $category, Group $group, array $extra = []): Domain
    {
        return Domain::factory()->for($user)->create([
            'name' => 'aangankrafts.shop',
            'api_url' => 'https://aangankrafts.shop/api/status',
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
            ...$extra,
        ]);
    }
}

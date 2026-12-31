<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WpDomainVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_wp_domains_page_hides_visibility_controls(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.wp-domains.index'))
            ->assertOk()
            ->assertDontSee('Hide all', false)
            ->assertDontSee('Show all', false)
            ->assertDontSee('Hide selected', false)
            ->assertDontSee('Show selected', false);
    }

    public function test_campaign_domains_page_still_shows_visibility_controls(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.campaign-domains.index'))
            ->assertOk()
            ->assertSee('Hide all', false)
            ->assertSee('Show all', false);
    }

    public function test_removed_wp_visibility_endpoints_are_unavailable(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->wpDomain($user, $category, $group, 'removed-visibility.example.test');

        $this->actingAs($user)
            ->postJson('/admin/wp-domains/visibility', [
                'show_hidden_links' => false,
            ])
            ->assertMethodNotAllowed();

        $this->actingAs($user)
            ->postJson('/admin/wp-domains/'.$domain->id.'/visibility', [
                'show_hidden_links' => false,
            ])
            ->assertNotFound();
    }

    /**
     * @return array{0: WpCategory, 1: WpGroup}
     */
    private function defaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);
        $category = WpCategory::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
        ]);
        $group = WpGroup::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
            'total_domains' => 0,
        ]);

        return [$category, $group];
    }

    private function wpDomain(User $user, WpCategory $category, WpGroup $group, string $name): WpDomain
    {
        return WpDomain::factory()->create([
            'name' => $name,
            'api_url' => 'https://'.$name.'/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'test-key',
            'user_id' => $user->id,
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
        ]);
    }
}

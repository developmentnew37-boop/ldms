<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\CheckDomainConnection;
use App\Jobs\CheckWpDomainConnection;
use App\Models\CampaignDomain;
use App\Models\Domain;
use App\Models\User;
use App\Models\WpBatchDomain;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WpDomainTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.wp-domains.index'))
            ->assertRedirect(route('login'));
    }

    public function test_signed_in_user_creates_a_wp_domain_and_queues_a_wp_check(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        Queue::fake();

        $response = $this->actingAs($user)->postJson(route('admin.wp-domains.store'), [
            'name' => ' https://CampaignHost.shop/wp-json/pbn-hidden-link-manager/v1/status ',
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => 'Campaign destination',
        ]);

        $response->assertCreated()
            ->assertJsonPath('message', 'Domain created.')
            ->assertJsonPath('domain.name', 'campaignhost.shop')
            ->assertJsonPath('domain.connection', 'checking')
            ->assertJsonPath('domain.category_id', $category->id)
            ->assertJsonPath('domain.group_id', $group->id)
            ->assertJsonMissingPath('domain.api_key');

        $domain = WpDomain::query()->firstOrFail();
        $this->assertSame('secret-key', $domain->api_key);
        $this->assertSame($category->id, $domain->wp_category_id);
        $this->assertSame($group->id, $domain->wp_group_id);
        $this->assertSame(1, $group->refresh()->total_domains);
        $this->assertSame('https://campaignhost.shop/wp-json/pbn-hidden-link-manager/v1/status', $domain->api_url);
        $this->assertDatabaseCount('domains', 0);
        $this->assertDatabaseCount('campaign_domains', 0);
        Queue::assertPushed(
            CheckWpDomainConnection::class,
            fn (CheckWpDomainConnection $job): bool => $job->domainId === $domain->id
                && $job->checkGeneration === (int) $domain->check_generation
                && $job->queue === 'wp-connections',
        );
        Queue::assertNotPushed(CheckDomainConnection::class);
    }

    public function test_duplicate_wp_domain_returns_422(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create();
        WpDomain::factory()->for($owner)->create([
            'name' => 'campaignhost.shop',
            'api_url' => 'https://campaignhost.shop/wp-json/pbn-hidden-link-manager/v1/status',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
        ]);

        $this->actingAs(User::factory()->create())->postJson(route('admin.wp-domains.store'), [
            'name' => 'campaignhost.shop',
            'api_key' => 'other-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A domain with this name already exists.');

        $this->assertDatabaseCount('wp_domains', 1);
    }

    public function test_wp_domain_rejects_a_host_already_used_by_link_batches(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        Domain::factory()->for($user)->create([
            'name' => 'shared-batch.example.test',
            'api_url' => 'https://shared-batch.example.test/api/status',
        ]);
        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.wp-domains.store'), [
            'name' => 'shared-batch.example.test',
            'api_key' => 'wp-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'This domain is already used in another workspace.');

        $this->assertDatabaseCount('wp_domains', 0);
        Queue::assertNothingPushed();
    }

    public function test_wp_domain_rejects_a_host_already_used_by_campaigns(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        CampaignDomain::factory()->for($user)->create([
            'name' => 'shared-campaign.example.test',
            'api_url' => 'https://shared-campaign.example.test/api/status',
        ]);
        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.wp-domains.store'), [
            'name' => 'shared-campaign.example.test',
            'api_key' => 'wp-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'This domain is already used in another workspace.');

        $this->assertDatabaseCount('wp_domains', 0);
        Queue::assertNothingPushed();
    }

    public function test_wp_domain_cannot_be_deleted_while_a_wp_batch_uses_it(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create(['role' => 'super_admin']);
        $domain = WpDomain::factory()->for($user)->create([
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
        ]);
        WpBatchDomain::factory()->create([
            'wp_domain_id' => $domain->id,
            'user_id' => $user->id,
        ]);

        $this->actingAs($user)->deleteJson(route('admin.wp-domains.destroy', $domain))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This domain is in use.');

        $this->assertDatabaseHas('wp_domains', ['id' => $domain->id]);
    }

    public function test_retry_queues_a_wp_connection_check(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = WpDomain::factory()->for($user)->create([
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
            'check_generation' => 1,
            'last_checked_at' => now()->subMinute(),
            'last_health_error' => 'The domain could not be reached.',
            'connection_status' => WpDomain::CONNECTION_UNREACHABLE,
        ]);
        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.wp-domains.retry', $domain))
            ->assertOk()
            ->assertJsonPath('message', 'Connection check queued.');

        Queue::assertPushed(
            CheckWpDomainConnection::class,
            fn (CheckWpDomainConnection $job): bool => $job->domainId === $domain->id
                && $job->queue === 'wp-connections',
        );
        Queue::assertNotPushed(CheckDomainConnection::class);
    }

    public function test_connection_check_updates_only_the_wp_domain(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = WpDomain::factory()->for($user)->create([
            'name' => 'campaignhost.shop',
            'api_url' => 'https://campaignhost.shop/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'secret-key',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
            'check_generation' => 1,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://campaignhost.shop/wp-json/pbn-hidden-link-manager/v1/status' => Http::response(['status' => true], 200),
        ]);
        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function addresses(string $host): array
            {
                return ['8.8.8.8'];
            }
        });

        $job = new CheckWpDomainConnection($domain->id, 1);
        app()->call([$job, 'handle']);

        $domain->refresh();
        $this->assertSame(WpDomain::CONNECTION_CONNECTED, $domain->connection_status);
        $this->assertNull($domain->last_error);
        $this->assertDatabaseCount('domains', 0);
        $this->assertSame('wp-connections', $job->queue);
    }

    public function test_admin_transfers_wp_domains_between_categories_and_keeps_group(): void
    {
        [$defaultCategory, $group] = $this->defaults();
        $target = WpCategory::factory()->for(User::factory()->create(['role' => 'super_admin']))->create([
            'name' => 'Retail',
            'slug' => 'retail',
            'is_default' => false,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $first = WpDomain::factory()->for($admin)->create([
            'name' => 'alpha.example.test',
            'api_url' => 'https://alpha.example.test/wp-json/pbn-hidden-link-manager/v1/status',
            'wp_category_id' => $defaultCategory->id,
            'wp_group_id' => $group->id,
        ]);
        $second = WpDomain::factory()->for($admin)->create([
            'name' => 'beta.example.test',
            'api_url' => 'https://beta.example.test/wp-json/pbn-hidden-link-manager/v1/status',
            'wp_category_id' => $defaultCategory->id,
            'wp_group_id' => $group->id,
        ]);
        $groupTotal = $group->refresh()->total_domains;

        $this->actingAs($admin)->postJson(route('admin.wp-domains.transfer-category'), [
            'category_id' => $target->id,
            'domain_ids' => [$first->id, $second->id],
        ])->assertOk()
            ->assertJsonPath('transferred', 2)
            ->assertJsonPath('already_in_category', 0)
            ->assertJsonPath('skipped', 0)
            ->assertJsonPath('not_found', []);

        $this->assertSame($target->id, $first->refresh()->wp_category_id);
        $this->assertSame($target->id, $second->refresh()->wp_category_id);
        $this->assertSame($group->id, $first->wp_group_id);
        $this->assertSame($group->id, $second->wp_group_id);
        $this->assertSame($groupTotal, $group->refresh()->total_domains);
        $this->assertDatabaseCount('domains', 0);
    }

    public function test_admin_transfers_wp_domains_between_groups_and_recounts_totals(): void
    {
        [$category, $defaultGroup] = $this->defaults();
        $target = WpGroup::factory()->for(User::factory()->create(['role' => 'super_admin']))->create([
            'name' => 'Retail',
            'slug' => 'retail',
            'is_default' => false,
            'total_domains' => 0,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $first = WpDomain::factory()->for($admin)->create([
            'name' => 'alpha.example.test',
            'api_url' => 'https://alpha.example.test/wp-json/pbn-hidden-link-manager/v1/status',
            'wp_category_id' => $category->id,
            'wp_group_id' => $defaultGroup->id,
        ]);
        $second = WpDomain::factory()->for($admin)->create([
            'name' => 'beta.example.test',
            'api_url' => 'https://beta.example.test/wp-json/pbn-hidden-link-manager/v1/status',
            'wp_category_id' => $category->id,
            'wp_group_id' => $defaultGroup->id,
        ]);

        $defaultGroup->forceFill(['total_domains' => 2])->save();
        $target->forceFill(['total_domains' => 0])->save();

        $this->actingAs($admin)->postJson(route('admin.wp-domains.transfer-group'), [
            'group_id' => $target->id,
            'domain_ids' => [$first->id, $second->id],
        ])->assertOk()
            ->assertJsonPath('transferred', 2)
            ->assertJsonPath('already_in_group', 0)
            ->assertJsonPath('skipped', 0)
            ->assertJsonPath('not_found', []);

        $this->assertSame($target->id, $first->refresh()->wp_group_id);
        $this->assertSame($target->id, $second->refresh()->wp_group_id);
        $this->assertSame($category->id, $first->wp_category_id);
        $this->assertSame($category->id, $second->wp_category_id);
        $this->assertSame(0, $defaultGroup->refresh()->total_domains);
        $this->assertSame(2, $target->refresh()->total_domains);
    }

    public function test_bulk_retry_queues_checks_for_selected_wp_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $first = WpDomain::factory()->for($user)->create([
            'name' => 'bulk-one.example.test',
            'api_url' => 'https://bulk-one.example.test/wp-json/pbn-hidden-link-manager/v1/status',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
            'last_error' => 503,
            'last_health_error' => 'The domain could not be reached.',
            'last_checked_at' => now()->subMinute(),
            'check_generation' => 1,
            'connection_status' => WpDomain::CONNECTION_UNREACHABLE,
        ]);
        $second = WpDomain::factory()->for($user)->create([
            'name' => 'bulk-two.example.test',
            'api_url' => 'https://bulk-two.example.test/wp-json/pbn-hidden-link-manager/v1/status',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
            'last_error' => 401,
            'last_health_error' => 'Invalid API key.',
            'last_checked_at' => now()->subMinute(),
            'check_generation' => 3,
            'connection_status' => WpDomain::CONNECTION_UNREACHABLE,
        ]);
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.wp-domains.bulk-retry'), [
                'domain_ids' => [$first->id, $second->id],
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Queued connection check for 2 domains.')
            ->assertJsonCount(2, 'domains');

        $this->assertNull($first->refresh()->last_checked_at);
        $this->assertSame(2, $first->check_generation);
        $this->assertSame(WpDomain::CONNECTION_CHECKING, $first->connection_status);
        $this->assertNull($second->refresh()->last_checked_at);
        $this->assertSame(4, $second->check_generation);

        Queue::assertPushed(CheckWpDomainConnection::class, 2);
        Queue::assertNotPushed(CheckDomainConnection::class);
    }

    public function test_recheck_matching_queues_checks_for_filtered_wp_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $attention = WpDomain::factory()->for($user)->create([
            'name' => 'attention.example.test',
            'api_url' => 'https://attention.example.test/wp-json/pbn-hidden-link-manager/v1/status',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
            'connection_status' => WpDomain::CONNECTION_UNREACHABLE,
            'last_error' => 401,
            'check_generation' => 1,
        ]);
        $connected = WpDomain::factory()->for($user)->create([
            'name' => 'connected.example.test',
            'api_url' => 'https://connected.example.test/wp-json/pbn-hidden-link-manager/v1/status',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
            'connection_status' => WpDomain::CONNECTION_CONNECTED,
            'check_generation' => 1,
        ]);
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.wp-domains.recheck-matching'), [
                'connection' => 'attention',
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 1)
            ->assertJsonPath('message', 'Queued connection check for 1 domain.');

        $this->assertSame(2, $attention->refresh()->check_generation);
        $this->assertSame(WpDomain::CONNECTION_CHECKING, $attention->connection_status);
        $this->assertSame(1, $connected->refresh()->check_generation);
        Queue::assertPushed(CheckWpDomainConnection::class, 1);
        Queue::assertNotPushed(CheckDomainConnection::class);
    }

    public function test_export_includes_wp_domains_only(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        WpDomain::factory()->for($user)->create([
            'name' => 'campaign-export.example.test',
            'api_url' => 'https://campaign-export.example.test/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'secret-campaign',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
            'notes' => 'Campaign notes',
        ]);

        $response = $this->actingAs($user)->get(route('admin.wp-domains.export'));

        $response->assertOk();
        $this->assertStringContainsString('attachment', (string) $response->headers->get('content-disposition'));
        $this->assertStringContainsString('.xlsx', (string) $response->headers->get('content-disposition'));
        $this->assertStringContainsString('wp-domains-', (string) $response->headers->get('content-disposition'));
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
}

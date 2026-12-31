<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\ToggleWpDomainInspect;
use App\Models\User;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WpDomainInspectTest extends TestCase
{
    use RefreshDatabase;

    public function test_blocking_one_wp_domain_queues_an_explicit_inspect_job(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->wpDomain($user, $category, $group, 'inspect-one.example.test');
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.wp-domains.inspect.toggle', $domain), [
                'block_inspect' => true,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Block inspect queued.')
            ->assertJsonPath('domain.block_inspect', null);

        Queue::assertPushed(
            ToggleWpDomainInspect::class,
            fn (ToggleWpDomainInspect $job): bool => $job->domainId === $domain->id
                && $job->blockInspect === true
                && $job->queue === 'wp-connections',
        );
        Queue::assertPushed(ToggleWpDomainInspect::class, 1);
    }

    public function test_inspect_request_without_an_explicit_boolean_returns_422(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->wpDomain($user, $category, $group, 'missing-inspect.example.test');
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.wp-domains.inspect.toggle', $domain), [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.block_inspect.0', 'Choose block or allow inspect.');

        Queue::assertNothingPushed();
    }

    public function test_selected_inspect_queues_only_the_selected_wp_domains(): void
    {
        [$category, $group] = $this->defaults();
        $admin = User::factory()->create(['role' => 'admin']);
        $first = $this->wpDomain($admin, $category, $group, 'inspect-selected-one.example.test');
        $second = $this->wpDomain($admin, $category, $group, 'inspect-selected-two.example.test');
        Queue::fake();

        $this->actingAs($admin)
            ->postJson(route('admin.wp-domains.inspect'), [
                'block_inspect' => true,
                'domain_ids' => [$first->id],
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 1)
            ->assertJsonPath('block_inspect', true);

        Queue::assertPushed(ToggleWpDomainInspect::class, 1);
        Queue::assertPushed(
            ToggleWpDomainInspect::class,
            fn (ToggleWpDomainInspect $job): bool => $job->domainId === $first->id
                && $job->blockInspect === true,
        );
        Queue::assertNotPushed(
            ToggleWpDomainInspect::class,
            fn (ToggleWpDomainInspect $job): bool => $job->domainId === $second->id,
        );
    }

    public function test_block_inspect_all_queues_one_job_per_wp_domain(): void
    {
        [$category, $group] = $this->defaults();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->wpDomain($admin, $category, $group, 'inspect-all-one.example.test');
        $this->wpDomain($admin, $category, $group, 'inspect-all-two.example.test');
        Queue::fake();

        $this->actingAs($admin)
            ->postJson(route('admin.wp-domains.inspect'), [
                'block_inspect' => false,
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 2)
            ->assertJsonPath('block_inspect', false);

        Queue::assertPushed(ToggleWpDomainInspect::class, 2);
    }

    public function test_inspect_job_posts_an_explicit_boolean_to_the_remote_site(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->wpDomain($user, $category, $group, 'remote-inspect.example.test');
        $this->fakeRemoteInspect($domain->name, true);

        $job = new ToggleWpDomainInspect($domain->id, true);
        app()->call([$job, 'handle']);

        $domain->refresh();
        $this->assertTrue($domain->block_inspect);
        $this->assertNull($domain->inspect_error);
        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://remote-inspect.example.test/wp-json/pbn-hidden-link-manager/v1/hidden-links/toggle-inspect'
                && $request->method() === 'POST'
                && $request['block_inspect'] === true
                && $request->data() === ['block_inspect' => true];
        });
        Http::assertSentCount(1);
        $this->assertSame('wp-connections', $job->queue);
    }

    public function test_failed_inspect_keeps_the_last_successful_value_and_stores_the_remote_error(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->wpDomain($user, $category, $group, 'remote-inspect-fail.example.test');
        $domain->forceFill([
            'block_inspect' => false,
            'inspect_error' => null,
        ])->save();
        Http::preventStrayRequests();
        Http::fake([
            'https://remote-inspect-fail.example.test/wp-json/pbn-hidden-link-manager/v1/hidden-links/toggle-inspect' => Http::response(['status' => false], 401),
        ]);
        $this->bindPublicHostResolver();

        $job = new ToggleWpDomainInspect($domain->id, true);
        app()->call([$job, 'handle']);

        $domain->refresh();
        $this->assertFalse($domain->block_inspect);
        $this->assertSame('Invalid API key.', $domain->inspect_error);
    }

    public function test_wp_domains_page_shows_inspect_controls(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.wp-domains.index'))
            ->assertOk()
            ->assertSee('Block inspect all', false)
            ->assertSee('Allow inspect all', false)
            ->assertSee('Block inspect on ', false)
            ->assertSee('Allow inspect on ', false)
            ->assertSee('showRowTooltip($event, \'Block inspect\')', false)
            ->assertSee('showRowTooltip($event, \'Allow inspect\')', false);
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
        return WpDomain::factory()->for($user)->create([
            'name' => $name,
            'api_url' => 'https://'.$name.'/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'secret-key',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
        ]);
    }

    private function fakeRemoteInspect(string $host, bool $ok): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://'.$host.'/wp-json/pbn-hidden-link-manager/v1/hidden-links/toggle-inspect' => Http::response(['status' => $ok], $ok ? 200 : 401),
        ]);
        $this->bindPublicHostResolver();
    }

    private function bindPublicHostResolver(): void
    {
        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function addresses(string $host): array
            {
                return ['8.8.8.8'];
            }
        });
    }
}

<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\ToggleWpDomainBotsOnly;
use App\Models\User;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WpDomainBotsOnlyTest extends TestCase
{
    use RefreshDatabase;

    public function test_enabling_bots_only_on_one_wp_domain_queues_an_explicit_job(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->wpDomain($user, $category, $group, 'bots-one.example.test');
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.wp-domains.bots-only.toggle', $domain), [
                'bots_only' => true,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Bots-only on queued.')
            ->assertJsonPath('domain.bots_only', null);

        Queue::assertPushed(
            ToggleWpDomainBotsOnly::class,
            fn (ToggleWpDomainBotsOnly $job): bool => $job->domainId === $domain->id
                && $job->botsOnly === true
                && $job->queue === 'wp-connections',
        );
        Queue::assertPushed(ToggleWpDomainBotsOnly::class, 1);
    }

    public function test_bots_only_request_without_an_explicit_boolean_returns_422(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->wpDomain($user, $category, $group, 'missing-bots.example.test');
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.wp-domains.bots-only.toggle', $domain), [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.bots_only.0', 'Choose bots-only on or off.');

        Queue::assertNothingPushed();
    }

    public function test_selected_bots_only_queues_only_the_selected_wp_domains(): void
    {
        [$category, $group] = $this->defaults();
        $admin = User::factory()->create(['role' => 'admin']);
        $first = $this->wpDomain($admin, $category, $group, 'bots-selected-one.example.test');
        $second = $this->wpDomain($admin, $category, $group, 'bots-selected-two.example.test');
        Queue::fake();

        $this->actingAs($admin)
            ->postJson(route('admin.wp-domains.bots-only'), [
                'bots_only' => true,
                'domain_ids' => [$first->id],
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 1)
            ->assertJsonPath('bots_only', true);

        Queue::assertPushed(ToggleWpDomainBotsOnly::class, 1);
        Queue::assertPushed(
            ToggleWpDomainBotsOnly::class,
            fn (ToggleWpDomainBotsOnly $job): bool => $job->domainId === $first->id
                && $job->botsOnly === true,
        );
        Queue::assertNotPushed(
            ToggleWpDomainBotsOnly::class,
            fn (ToggleWpDomainBotsOnly $job): bool => $job->domainId === $second->id,
        );
    }

    public function test_bots_only_all_queues_one_job_per_wp_domain(): void
    {
        [$category, $group] = $this->defaults();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->wpDomain($admin, $category, $group, 'bots-all-one.example.test');
        $this->wpDomain($admin, $category, $group, 'bots-all-two.example.test');
        Queue::fake();

        $this->actingAs($admin)
            ->postJson(route('admin.wp-domains.bots-only'), [
                'bots_only' => false,
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 2)
            ->assertJsonPath('bots_only', false);

        Queue::assertPushed(ToggleWpDomainBotsOnly::class, 2);
    }

    public function test_bots_only_job_posts_an_explicit_boolean_and_saves_the_returned_value(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->wpDomain($user, $category, $group, 'remote-bots.example.test');
        Http::preventStrayRequests();
        Http::fake([
            'https://remote-bots.example.test/wp-json/pbn-hidden-link-manager/v1/settings/bots-only' => Http::response([
                'status' => true,
                'bots_only' => true,
                'message' => 'Bots-only setting enabled.',
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        $job = new ToggleWpDomainBotsOnly($domain->id, true);
        app()->call([$job, 'handle']);

        $domain->refresh();
        $this->assertTrue($domain->bots_only);
        $this->assertNull($domain->bots_only_error);
        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://remote-bots.example.test/wp-json/pbn-hidden-link-manager/v1/settings/bots-only'
                && $request->method() === 'POST'
                && $request['bots_only'] === true
                && $request->data() === ['bots_only' => true];
        });
        Http::assertSentCount(1);
        $this->assertSame('wp-connections', $job->queue);
    }

    public function test_failed_bots_only_keeps_the_last_successful_value_and_stores_the_remote_error(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->wpDomain($user, $category, $group, 'remote-bots-fail.example.test');
        $domain->forceFill([
            'bots_only' => false,
            'bots_only_error' => null,
        ])->save();
        Http::preventStrayRequests();
        Http::fake([
            'https://remote-bots-fail.example.test/wp-json/pbn-hidden-link-manager/v1/settings/bots-only' => Http::response(['status' => false], 401),
        ]);
        $this->bindPublicHostResolver();

        $job = new ToggleWpDomainBotsOnly($domain->id, true);
        app()->call([$job, 'handle']);

        $domain->refresh();
        $this->assertFalse($domain->bots_only);
        $this->assertSame('Invalid API key.', $domain->bots_only_error);
    }

    public function test_wp_domains_page_shows_bots_only_controls(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.wp-domains.index'))
            ->assertOk()
            ->assertSee('Bots only all', false)
            ->assertSee('Allow visitors all', false)
            ->assertSee('Enable bots-only on ', false)
            ->assertSee('Allow visitors on ', false)
            ->assertSee('showRowTooltip($event, \'Turn bots-only on\')', false)
            ->assertSee('showRowTooltip($event, \'Allow visitors\')', false);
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

<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\CheckDomainConnection;
use App\Jobs\ToggleCampaignDomainVisibility;
use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignDomainVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_visibility_request_is_redirected_to_login(): void
    {
        $this->post(route('admin.campaign-domains.visibility'), [
            'show_hidden_links' => false,
        ])->assertRedirect(route('login'));
    }

    public function test_hiding_one_campaign_domain_queues_an_explicit_hide_job(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->campaignDomain($user, $category, $group, 'hide-one.example.test');
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.campaign-domains.visibility.toggle', $domain), [
                'show_hidden_links' => false,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Hide queued.')
            ->assertJsonPath('domain.id', $domain->id)
            ->assertJsonPath('domain.show_hidden_links', null);

        Queue::assertPushed(
            ToggleCampaignDomainVisibility::class,
            fn (ToggleCampaignDomainVisibility $job): bool => $job->domainId === $domain->id
                && $job->showHiddenLinks === false
                && $job->queue === 'campaign-connections',
        );
        Queue::assertPushed(ToggleCampaignDomainVisibility::class, 1);
        Queue::assertNotPushed(CheckDomainConnection::class);
    }

    public function test_showing_one_campaign_domain_queues_an_explicit_show_job(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->campaignDomain($user, $category, $group, 'show-one.example.test');
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.campaign-domains.visibility.toggle', $domain), [
                'show_hidden_links' => true,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Show queued.');

        Queue::assertPushed(
            ToggleCampaignDomainVisibility::class,
            fn (ToggleCampaignDomainVisibility $job): bool => $job->domainId === $domain->id
                && $job->showHiddenLinks === true
                && $job->queue === 'campaign-connections',
        );
        Queue::assertPushed(ToggleCampaignDomainVisibility::class, 1);
    }

    public function test_hide_request_without_an_explicit_boolean_returns_422(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->campaignDomain($user, $category, $group, 'missing-boolean.example.test');
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.campaign-domains.visibility.toggle', $domain), [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.show_hidden_links.0', 'Choose hide or show.');

        Queue::assertNothingPushed();
    }

    public function test_editor_cannot_toggle_another_owners_campaign_domain(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create();
        $editor = User::factory()->create();
        $domain = $this->campaignDomain($owner, $category, $group, 'other-owner.example.test');
        Queue::fake();

        $this->actingAs($editor)
            ->postJson(route('admin.campaign-domains.visibility.toggle', $domain), [
                'show_hidden_links' => false,
            ])
            ->assertNotFound();

        Queue::assertNothingPushed();
    }

    public function test_hide_all_queues_one_job_per_campaign_domain(): void
    {
        [$category, $group] = $this->defaults();
        $admin = User::factory()->create(['role' => 'admin']);
        $first = $this->campaignDomain($admin, $category, $group, 'hide-all-one.example.test');
        $second = $this->campaignDomain($admin, $category, $group, 'hide-all-two.example.test');
        Domain::factory()->for($admin)->create([
            'name' => 'batch-only.example.test',
            'api_url' => 'https://batch-only.example.test/api/status',
        ]);
        Queue::fake();

        $this->actingAs($admin)
            ->postJson(route('admin.campaign-domains.visibility'), [
                'show_hidden_links' => false,
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 2)
            ->assertJsonPath('show_hidden_links', false);

        Queue::assertPushed(ToggleCampaignDomainVisibility::class, 2);
        Queue::assertPushed(
            ToggleCampaignDomainVisibility::class,
            fn (ToggleCampaignDomainVisibility $job): bool => $job->domainId === $first->id
                && $job->showHiddenLinks === false
                && $job->queue === 'campaign-connections',
        );
        Queue::assertPushed(
            ToggleCampaignDomainVisibility::class,
            fn (ToggleCampaignDomainVisibility $job): bool => $job->domainId === $second->id
                && $job->showHiddenLinks === false
                && $job->queue === 'campaign-connections',
        );
        Queue::assertNotPushed(CheckDomainConnection::class);
        $this->assertDatabaseCount('domains', 1);
    }

    public function test_show_all_queues_one_job_per_campaign_domain(): void
    {
        [$category, $group] = $this->defaults();
        $admin = User::factory()->create(['role' => 'admin']);
        $first = $this->campaignDomain($admin, $category, $group, 'show-all-one.example.test');
        $second = $this->campaignDomain($admin, $category, $group, 'show-all-two.example.test');
        Queue::fake();

        $this->actingAs($admin)
            ->postJson(route('admin.campaign-domains.visibility'), [
                'show_hidden_links' => true,
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 2)
            ->assertJsonPath('show_hidden_links', true);

        Queue::assertPushed(ToggleCampaignDomainVisibility::class, 2);
        Queue::assertPushed(
            ToggleCampaignDomainVisibility::class,
            fn (ToggleCampaignDomainVisibility $job): bool => $job->domainId === $first->id
                && $job->showHiddenLinks === true
                && $job->queue === 'campaign-connections',
        );
        Queue::assertPushed(
            ToggleCampaignDomainVisibility::class,
            fn (ToggleCampaignDomainVisibility $job): bool => $job->domainId === $second->id
                && $job->showHiddenLinks === true
                && $job->queue === 'campaign-connections',
        );
    }

    public function test_editor_hide_all_queues_only_that_editors_campaign_domains(): void
    {
        [$category, $group] = $this->defaults();
        $editor = User::factory()->create();
        $other = User::factory()->create();
        $own = $this->campaignDomain($editor, $category, $group, 'editor-own.example.test');
        $this->campaignDomain($other, $category, $group, 'editor-other.example.test');
        Queue::fake();

        $this->actingAs($editor)
            ->postJson(route('admin.campaign-domains.visibility'), [
                'show_hidden_links' => false,
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 1);

        Queue::assertPushed(ToggleCampaignDomainVisibility::class, 1);
        Queue::assertPushed(
            ToggleCampaignDomainVisibility::class,
            fn (ToggleCampaignDomainVisibility $job): bool => $job->domainId === $own->id
                && $job->showHiddenLinks === false,
        );
    }

    public function test_hide_job_posts_an_explicit_false_boolean_to_the_remote_site(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->campaignDomain($user, $category, $group, 'remote-hide.example.test');
        $this->fakeRemoteVisibility($domain->name, true);

        $job = new ToggleCampaignDomainVisibility($domain->id, false);
        app()->call([$job, 'handle']);

        $domain->refresh();
        $this->assertFalse($domain->show_hidden_links);
        $this->assertNull($domain->visibility_error);
        $this->assertNotNull($domain->visibility_checked_at);
        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://remote-hide.example.test/api/hidden-links/toggle-visibility'
                && $request->method() === 'POST'
                && $request['show_hidden_links'] === false
                && $request->data() === ['show_hidden_links' => false];
        });
        Http::assertSentCount(1);
        $this->assertSame('campaign-connections', $job->queue);
    }

    public function test_show_job_posts_an_explicit_true_boolean_to_the_remote_site(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->campaignDomain($user, $category, $group, 'remote-show.example.test');
        $this->fakeRemoteVisibility($domain->name, true);

        $job = new ToggleCampaignDomainVisibility($domain->id, true);
        app()->call([$job, 'handle']);

        $domain->refresh();
        $this->assertTrue($domain->show_hidden_links);
        $this->assertNull($domain->visibility_error);
        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://remote-show.example.test/api/hidden-links/toggle-visibility'
                && $request['show_hidden_links'] === true
                && $request->data() === ['show_hidden_links' => true];
        });
    }

    public function test_failed_visibility_keeps_the_last_successful_value_and_stores_the_remote_error(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->campaignDomain($user, $category, $group, 'remote-fail.example.test');
        $domain->forceFill([
            'show_hidden_links' => true,
            'visibility_error' => null,
        ])->save();
        Http::preventStrayRequests();
        Http::fake([
            'https://remote-fail.example.test/api/hidden-links/toggle-visibility' => Http::response(['status' => false], 401),
        ]);
        $this->bindPublicHostResolver();

        $job = new ToggleCampaignDomainVisibility($domain->id, false);
        app()->call([$job, 'handle']);

        $domain->refresh();
        $this->assertTrue($domain->show_hidden_links);
        $this->assertSame('Invalid API key.', $domain->visibility_error);
        $this->assertNotNull($domain->visibility_checked_at);
        Http::assertSentCount(1);
    }

    public function test_campaign_domains_page_shows_visibility_controls(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.campaign-domains.index'))
            ->assertOk()
            ->assertSee('Hide all', false)
            ->assertSee('Show all', false);
    }

    public function test_link_batch_domains_page_has_no_visibility_controls(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.domains.index'))
            ->assertOk()
            ->assertDontSee('Hide all', false)
            ->assertDontSee('Show all', false);
    }

    /**
     * @return array{0: CampaignCategory, 1: CampaignGroup}
     */
    private function defaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);
        $category = CampaignCategory::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
        ]);
        $group = CampaignGroup::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
            'total_domains' => 0,
        ]);

        return [$category, $group];
    }

    private function campaignDomain(
        User $user,
        CampaignCategory $category,
        CampaignGroup $group,
        string $name,
    ): CampaignDomain {
        return CampaignDomain::factory()->for($user)->create([
            'name' => $name,
            'api_url' => 'https://'.$name.'/api/status',
            'api_key' => 'secret-key',
            'campaign_category_id' => $category->id,
            'campaign_group_id' => $group->id,
        ]);
    }

    private function fakeRemoteVisibility(string $host, bool $ok): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://'.$host.'/api/hidden-links/toggle-visibility' => Http::response(['status' => $ok], $ok ? 200 : 401),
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

<?php

namespace Tests\Feature;

use App\Jobs\CheckCampaignDomainConnection;
use App\Jobs\CheckDomainConnection;
use App\Jobs\CheckWpDomainConnection;
use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Services\UserWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebhookDomainTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_401_when_no_bearer_secret_is_provided(): void
    {
        $this->postJson(route('webhooks.domains.store'), $this->payload())
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthorized.');

        $this->assertDatabaseHas('webhook_events', [
            'action' => 'unauthorized',
            'http_status' => 401,
        ]);
        $this->assertDatabaseCount('wp_domains', 0);
    }

    public function test_returns_401_when_the_bearer_secret_is_unknown(): void
    {
        $this->withToken('unknown-secret')
            ->postJson(route('webhooks.domains.store'), $this->payload())
            ->assertUnauthorized();

        $this->assertDatabaseCount('wp_domains', 0);
    }

    public function test_returns_401_when_the_secret_owner_is_disabled(): void
    {
        $this->defaults();
        $user = User::factory()->create(['disabled_at' => now()]);

        $this->withToken($this->secretFor($user))
            ->postJson(route('webhooks.domains.store'), $this->payload())
            ->assertUnauthorized();

        $this->assertDatabaseCount('wp_domains', 0);
    }

    public function test_returns_422_when_the_payload_is_invalid(): void
    {
        $user = User::factory()->create();

        $this->withToken($this->secretFor($user))
            ->postJson(route('webhooks.domains.store'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['domain', 'domain_type', 'api_key']);

        $this->assertDatabaseHas('webhook_events', [
            'user_id' => $user->id,
            'action' => 'rejected',
            'http_status' => 422,
        ]);
    }

    /**
     * @return array<string, array{0: int|string, 1: class-string, 2: class-string}>
     */
    public static function domainTypes(): array
    {
        return [
            'link numeric' => [1, Domain::class, CheckDomainConnection::class],
            'link alias' => ['batches', Domain::class, CheckDomainConnection::class],
            'campaign numeric' => [2, CampaignDomain::class, CheckCampaignDomainConnection::class],
            'campaign alias' => ['campaigns', CampaignDomain::class, CheckCampaignDomainConnection::class],
            'wp numeric' => [3, WpDomain::class, CheckWpDomainConnection::class],
            'wp alias' => ['wp_sites', WpDomain::class, CheckWpDomainConnection::class],
        ];
    }

    /**
     * @param  class-string<Domain|CampaignDomain|WpDomain>  $model
     * @param  class-string  $job
     */
    #[DataProvider('domainTypes')]
    public function test_creates_the_matching_workspace_domain_for_the_secret_owner(int|string $domainType, string $model, string $job): void
    {
        $this->defaults();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        Queue::fake();

        $response = $this->withToken($this->secretFor($owner))
            ->postJson(route('webhooks.domains.store'), $this->payload([
                'domain' => 'https://WebhookHost.example.com/path',
                'domain_type' => $domainType,
                'notes' => 'from webhook',
            ]));

        $response->assertCreated()
            ->assertJsonPath('message', 'Domain created.')
            ->assertJsonPath('domain', 'webhookhost.example.com')
            ->assertJsonPath('connection_status', 'checking')
            ->assertJsonPath('webhook_secret', $this->secretFor($owner));

        $domain = $model::query()->firstOrFail();
        $this->assertSame($owner->id, (int) $domain->user_id);
        $this->assertSame('site-api-key', $domain->api_key);
        $this->assertSame('from webhook', $domain->notes);
        $this->assertSame(0, $model::query()->where('user_id', $other->id)->count());
        Queue::assertPushed($job);
        $this->assertDatabaseHas('webhook_events', [
            'user_id' => $owner->id,
            'action' => 'created',
            'hostname' => 'webhookhost.example.com',
            'http_status' => 201,
        ]);
        $this->assertFalse(
            WebhookEvent::query()->where('message', 'like', '%site-api-key%')->exists(),
        );
    }

    public function test_same_owner_duplicate_updates_the_api_key_instead_of_creating_a_second_row(): void
    {
        [$category, $group] = $this->wpDefaults();
        $owner = User::factory()->create();
        $domain = WpDomain::factory()->for($owner)->create([
            'name' => 'webhookhost.example.com',
            'api_url' => 'https://webhookhost.example.com/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'old-key',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
            'notes' => 'keep me',
        ]);
        Queue::fake();

        $this->withToken($this->secretFor($owner))
            ->postJson(route('webhooks.domains.store'), $this->payload([
                'domain' => 'webhookhost.example.com',
                'api_key' => 'new-key',
            ]))
            ->assertOk()
            ->assertJsonPath('message', 'Domain updated.')
            ->assertJsonPath('connection_status', 'checking');

        $this->assertSame(1, WpDomain::query()->count());
        $this->assertSame('new-key', $domain->refresh()->api_key);
        $this->assertSame('keep me', $domain->notes);
        Queue::assertPushed(CheckWpDomainConnection::class);
        $this->assertDatabaseHas('webhook_events', [
            'user_id' => $owner->id,
            'action' => 'updated',
            'http_status' => 200,
        ]);
    }

    public function test_returns_422_when_the_hostname_belongs_to_another_user(): void
    {
        [$category, $group] = $this->wpDefaults();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        WpDomain::factory()->for($other)->create([
            'name' => 'webhookhost.example.com',
            'api_url' => 'https://webhookhost.example.com/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'other-key',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
        ]);

        $this->withToken($this->secretFor($owner))
            ->postJson(route('webhooks.domains.store'), $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['domain']);

        $this->assertSame('other-key', WpDomain::query()->firstOrFail()->api_key);
        $this->assertSame(1, WpDomain::query()->count());
    }

    public function test_returns_422_when_a_wp_hostname_is_reserved_by_link_batches(): void
    {
        $this->defaults();
        $owner = User::factory()->create();
        Domain::factory()->for($owner)->create([
            'name' => 'webhookhost.example.com',
            'api_url' => 'https://webhookhost.example.com/api/status',
        ]);

        $this->withToken($this->secretFor($owner))
            ->postJson(route('webhooks.domains.store'), $this->payload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'This domain is already used in another workspace.');

        $this->assertDatabaseCount('wp_domains', 0);
    }

    public function test_previous_secret_works_during_the_one_hour_grace_and_returns_the_current_secret(): void
    {
        $this->defaults();
        $user = User::factory()->create();
        $webhook = $user->webhook()->firstOrFail();
        $previous = $webhook->secret;
        app(UserWebhookService::class)->rotate($webhook);
        $current = $webhook->refresh()->secret;
        Queue::fake();

        $this->withToken($previous)
            ->postJson(route('webhooks.domains.store'), $this->payload())
            ->assertCreated()
            ->assertJsonPath('webhook_secret', $current);

        $this->withToken($previous)
            ->getJson(route('webhooks.secret'))
            ->assertOk()
            ->assertJsonPath('webhook_secret', $current);
    }

    public function test_returns_401_when_the_previous_secret_grace_has_expired(): void
    {
        $user = User::factory()->create();
        $webhook = $user->webhook()->firstOrFail();
        $previous = $webhook->secret;
        app(UserWebhookService::class)->rotate($webhook);
        $this->travel(2)->hours();

        $this->withToken($previous)
            ->getJson(route('webhooks.secret'))
            ->assertUnauthorized();
    }

    public function test_get_secret_returns_the_current_secret(): void
    {
        $user = User::factory()->create();

        $this->withToken($this->secretFor($user))
            ->getJson(route('webhooks.secret'))
            ->assertOk()
            ->assertJsonPath('webhook_secret', $this->secretFor($user));
    }

    public function test_optional_category_and_group_are_applied_when_the_owner_can_use_them(): void
    {
        $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $category = WpCategory::factory()->for($owner)->create([
            'name' => 'News',
            'slug' => 'news',
        ]);
        $group = WpGroup::factory()->for($owner)->create([
            'name' => 'Primary',
            'slug' => 'primary',
            'total_domains' => 0,
        ]);
        Queue::fake();

        $this->withToken($this->secretFor($owner))
            ->postJson(route('webhooks.domains.store'), $this->payload([
                'category' => 'news',
                'group' => 'Primary',
            ]))
            ->assertCreated();

        $domain = WpDomain::query()->firstOrFail();
        $this->assertSame($category->id, $domain->wp_category_id);
        $this->assertSame($group->id, $domain->wp_group_id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'domain' => 'webhookhost.example.com',
            'domain_type' => 3,
            'api_key' => 'site-api-key',
        ], $overrides);
    }

    private function secretFor(User $user): string
    {
        return (string) $user->webhook()->firstOrFail()->secret;
    }

    private function defaults(): void
    {
        $this->linkDefaults();
        $this->campaignDefaults();
        $this->wpDefaults();
    }

    /**
     * @return array{0: Category, 1: Group}
     */
    private function linkDefaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);

        return [
            Category::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'default',
                'is_default' => true,
            ]),
            Group::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'default',
                'is_default' => true,
                'total_domains' => 0,
            ]),
        ];
    }

    /**
     * @return array{0: CampaignCategory, 1: CampaignGroup}
     */
    private function campaignDefaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);

        return [
            CampaignCategory::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'default',
                'is_default' => true,
            ]),
            CampaignGroup::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'default',
                'is_default' => true,
                'total_domains' => 0,
            ]),
        ];
    }

    /**
     * @return array{0: WpCategory, 1: WpGroup}
     */
    private function wpDefaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);

        return [
            WpCategory::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'default',
                'is_default' => true,
            ]),
            WpGroup::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'default',
                'is_default' => true,
                'total_domains' => 0,
            ]),
        ];
    }
}

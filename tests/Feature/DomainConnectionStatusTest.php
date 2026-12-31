<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\CheckDomainConnection;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DomainConnectionStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_domain_defaults_to_checking_status(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.domains.store'), [
            'name' => 'fresh.example.test',
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
        ])->assertCreated();

        $domain = Domain::query()->where('name', 'fresh.example.test')->firstOrFail();
        $this->assertSame(Domain::CONNECTION_CHECKING, $domain->connection_status);
    }

    public function test_successful_health_check_sets_connected_status(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = Domain::factory()->for($user)->create([
            'name' => 'ok.example.test',
            'api_url' => 'https://ok.example.test/api/status',
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
            'check_generation' => 1,
            'connection_status' => Domain::CONNECTION_CHECKING,
        ]);

        Http::fake([
            'https://ok.example.test/api/status' => Http::response(['status' => true], 200),
        ]);
        $this->bindPublicHostResolver();

        app()->call([new CheckDomainConnection($domain->id, 1), 'handle']);

        $domain->refresh();
        $this->assertSame(Domain::CONNECTION_CONNECTED, $domain->connection_status);
        $this->assertSame('connected', $domain->connectionState()['connection']);
    }

    public function test_401_health_check_sets_invalid_status(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = Domain::factory()->for($user)->create([
            'name' => 'bad-key.example.test',
            'api_url' => 'https://bad-key.example.test/api/status',
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
            'check_generation' => 1,
            'connection_status' => Domain::CONNECTION_CHECKING,
        ]);

        Http::fake([
            'https://bad-key.example.test/api/status' => Http::response(['message' => 'Unauthorized'], 401),
        ]);
        $this->bindPublicHostResolver();

        app()->call([new CheckDomainConnection($domain->id, 1), 'handle']);

        $domain->refresh();
        $this->assertSame(Domain::CONNECTION_INVALID, $domain->connection_status);
        $this->assertSame(401, $domain->last_error);
    }

    public function test_manual_retry_resets_status_to_checking(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = Domain::factory()->for($user)->create([
            'name' => 'retry.example.test',
            'api_url' => 'https://retry.example.test/api/status',
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
            'last_checked_at' => now(),
            'last_error' => 401,
            'last_health_error' => 'Invalid API key.',
            'connection_status' => Domain::CONNECTION_INVALID,
            'check_generation' => 1,
        ]);

        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.domains.retry', $domain))
            ->assertOk();

        $domain->refresh();
        $this->assertNull($domain->last_checked_at);
        $this->assertSame(Domain::CONNECTION_CHECKING, $domain->connection_status);
    }

    public function test_domains_index_shows_health_summary_cards(): void
    {
        $this->defaults();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.domains.index'))
            ->assertOk()
            ->assertSeeText('Connected')
            ->assertSeeText('Checking')
            ->assertSeeText('Needs attention')
            ->assertSeeText('Host pressure')
            ->assertSeeText('HTTP 503 / 508');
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

    private function bindPublicHostResolver(): void
    {
        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function addresses(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }
}

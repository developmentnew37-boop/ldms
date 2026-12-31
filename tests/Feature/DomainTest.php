<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\CheckDomainConnection;
use App\Jobs\DispatchDomainConnectionRechecks;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Models\WpDomain;
use App\Services\DomainListQuery;
use App\Services\QueueDomainConnectionCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class DomainTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.domains.index'))
            ->assertRedirect(route('login'));
    }

    public function test_guest_json_post_returns_401(): void
    {
        $this->postJson(route('admin.domains.store'), [
            'name' => 'aangankrafts.shop',
            'api_key' => 'secret-key',
        ])->assertUnauthorized();
    }

    public function test_signed_in_user_creates_a_domain_and_queues_a_check(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        Queue::fake();

        $response = $this->actingAs($user)->postJson(route('admin.domains.store'), [
            'name' => ' https://AanganKrafts.shop/api/status ',
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => 'Handmade shop',
        ]);

        $response->assertCreated()
            ->assertJsonPath('message', 'Domain created.')
            ->assertJsonPath('domain.name', 'aangankrafts.shop')
            ->assertJsonPath('domain.connection', 'checking')
            ->assertJsonPath('domain.category', 'Default')
            ->assertJsonPath('domain.group', 'Default')
            ->assertJsonMissingPath('domain.api_key');

        $domain = Domain::query()->firstOrFail();
        $this->assertSame('secret-key', $domain->api_key);
        $this->assertSame('https://aangankrafts.shop/api/status', $domain->api_url);
        $this->assertStringNotContainsString('secret-key', (string) $domain->getRawOriginal('api_key'));
        $this->assertSame(1, $group->refresh()->total_domains);
        Queue::assertPushed(CheckDomainConnection::class, fn (CheckDomainConnection $job): bool => $job->domainId === $domain->id && $job->checkGeneration === (int) $domain->check_generation && $job->queue === 'domain-connections');
        $this->assertSame(1, $domain->check_generation);
    }

    public function test_private_domain_name_returns_422(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.domains.store'), [
            'name' => '127.0.0.1',
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Enter a valid domain name.');

        $this->assertDatabaseCount('domains', 0);
    }

    public function test_duplicate_domain_returns_422(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create();
        $this->domainFor($owner, $category, $group);
        $other = User::factory()->create();

        $this->actingAs($other)->postJson(route('admin.domains.store'), [
            'name' => 'aangankrafts.shop',
            'api_key' => 'other-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A domain with this name already exists.');

        $this->assertDatabaseCount('domains', 1);
    }

    public function test_domain_rejects_a_host_already_used_by_wp_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        WpDomain::factory()->create([
            'name' => 'shared-wp.example.test',
            'api_url' => 'https://shared-wp.example.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);
        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.domains.store'), [
            'name' => 'shared-wp.example.test',
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'This domain is already used in another workspace.');

        $this->assertDatabaseCount('domains', 0);
        Queue::assertNothingPushed();
    }

    public function test_editor_cannot_assign_another_users_category(): void
    {
        [$category, $group] = $this->defaults();
        $editor = User::factory()->create(['role' => 'editor']);
        $hidden = Category::factory()->for(User::factory()->create(['role' => 'editor']))->create([
            'name' => 'Hidden',
            'slug' => 'hidden',
        ]);

        $this->actingAs($editor)->postJson(route('admin.domains.store'), [
            'name' => 'aangankrafts.shop',
            'api_key' => 'secret-key',
            'category_id' => $hidden->id,
            'group_id' => $group->id,
        ])->assertUnprocessable()
            ->assertJsonPath('errors.category_id.0', 'Choose a category you can use.');

        $this->assertDatabaseCount('domains', 0);
        $this->assertNotNull($category->id);
    }

    public function test_editor_sees_only_their_domains_and_admin_sees_the_owner(): void
    {
        [$category, $group] = $this->defaults();
        $editor = User::factory()->create(['role' => 'editor', 'name' => 'Eve Editor']);
        $other = User::factory()->create(['role' => 'editor', 'name' => 'Hidden Owner']);
        $this->domainFor($editor, $category, $group);
        $this->domainFor($other, $category, $group, [
            'name' => 'hidden.example',
            'api_url' => 'https://hidden.example/api/status',
            'api_key' => 'hidden-key',
        ]);

        $visible = $this->actingAs($editor)->getJson(route('admin.domains.index'));
        $visible->assertOk()
            ->assertSee('aangankrafts.shop')
            ->assertDontSee('hidden.example')
            ->assertDontSee('secret-key')
            ->assertDontSee('Hidden Owner');

        $this->actingAs(User::factory()->create(['role' => 'admin', 'name' => 'Ada Admin']))
            ->getJson(route('admin.domains.index'))
            ->assertOk()
            ->assertSee('aangankrafts.shop')
            ->assertSee('hidden.example')
            ->assertSee('Eve Editor')
            ->assertSee('Hidden Owner')
            ->assertDontSee('secret-key')
            ->assertDontSee('hidden-key');
    }

    public function test_missing_api_key_returns_422(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.domains.store'), [
            'name' => 'aangankrafts.shop',
            'api_key' => '',
            'category_id' => $category->id,
            'group_id' => $group->id,
        ])->assertUnprocessable()
            ->assertJsonPath('errors.api_key.0', 'Enter an API key.');
    }

    public function test_editor_patch_of_another_domain_returns_404(): void
    {
        [$category, $group] = $this->defaults();
        $domain = $this->domainFor(User::factory()->create(['role' => 'editor']), $category, $group);

        $this->actingAs(User::factory()->create(['role' => 'editor']))
            ->patchJson(route('admin.domains.update', $domain), [
                'name' => 'aangankrafts.shop',
                'category_id' => $category->id,
                'group_id' => $group->id,
            ])->assertNotFound();

        $this->actingAs(User::factory()->create(['role' => 'editor']))
            ->getJson(route('admin.domains.connection', $domain))
            ->assertNotFound();
    }

    public function test_blank_key_keeps_the_saved_key_and_a_new_key_queues_another_check(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);
        $domain->forceFill([
            'last_error' => 401,
            'last_health_error' => 'Invalid API key.',
            'last_checked_at' => now(),
        ])->save();
        Queue::fake();

        $this->actingAs($user)->patchJson(route('admin.domains.update', $domain), [
            'name' => 'aangankrafts.shop',
            'api_key' => '',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => 'Kept',
        ])->assertOk()
            ->assertJsonPath('domain.notes', 'Kept')
            ->assertJsonPath('domain.connection', 'invalid')
            ->assertJsonMissingPath('domain.api_key');

        $this->assertSame('secret-key', $domain->refresh()->api_key);
        Queue::assertNothingPushed();

        $this->actingAs($user)->patchJson(route('admin.domains.update', $domain), [
            'name' => 'aangankrafts.shop',
            'api_key' => 'next-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
        ])->assertOk()
            ->assertJsonPath('domain.connection', 'checking');

        $this->assertSame('next-key', $domain->refresh()->api_key);
        $this->assertNull($domain->last_checked_at);
        Queue::assertPushed(CheckDomainConnection::class, 1);
    }

    public function test_moving_a_domain_updates_both_group_counts(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create(['role' => 'admin']);
        $group->forceFill(['total_domains' => 1])->save();
        $destination = Group::factory()->for($user)->create([
            'name' => 'Shops',
            'slug' => 'shops',
            'total_domains' => 0,
        ]);
        $domain = $this->domainFor($user, $category, $group);
        Queue::fake();

        $this->actingAs($user)->patchJson(route('admin.domains.update', $domain), [
            'name' => 'aangankrafts.shop',
            'category_id' => $category->id,
            'group_id' => $destination->id,
        ])->assertOk()
            ->assertJsonPath('domain.group', 'Shops');

        $this->assertSame(0, $group->refresh()->total_domains);
        $this->assertSame(1, $destination->refresh()->total_domains);
        Queue::assertNothingPushed();
    }

    public function test_delete_decrements_the_group_and_an_in_use_domain_returns_422(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $group->forceFill(['total_domains' => 1])->save();
        $domain = $this->domainFor($user, $category, $group);
        $batchId = DB::table('batches')->insertGetId([
            'name' => 'Launch',
            'slug' => 'launch',
            'total_links' => 1,
            'total_domains' => 1,
            'user_id' => $user->id,
        ]);
        DB::table('batch_domains')->insert([
            'batch_id' => $batchId,
            'domain_id' => $domain->id,
            'user_id' => $user->id,
        ]);

        $this->actingAs($user)->deleteJson(route('admin.domains.destroy', $domain))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This domain is in use.');

        $this->assertModelExists($domain);
        DB::table('batch_domains')->where('domain_id', $domain->id)->delete();

        $this->actingAs($user)->deleteJson(route('admin.domains.destroy', $domain))
            ->assertOk()
            ->assertJsonPath('message', 'Domain deleted.');

        $this->assertModelMissing($domain);
        $this->assertSame(0, $group->refresh()->total_domains);
    }

    public function test_connected_response_clears_the_failure(): void
    {
        $domain = $this->checkedDomain();
        $domain->forceFill(['consecutive_failures' => 2])->save();
        $this->fakeStatus(['status' => true, 'message' => 'API is operational.'], 200);

        $this->runCheck($domain);

        $domain->refresh();
        $this->assertNull($domain->last_error);
        $this->assertNull($domain->last_health_error);
        $this->assertSame(0, $domain->consecutive_failures);
        $this->assertNotNull($domain->last_checked_at);
        $this->assertSame('connected', $domain->connectionState()['connection']);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://aangankrafts.shop/api/status'
            && $request->hasHeader('Authorization', 'Bearer secret-key'));
    }

    public function test_invalid_api_key_is_final_and_does_not_store_the_key(): void
    {
        $domain = $this->checkedDomain();
        $this->fakeStatus(['message' => 'Invalid API key. Bearer secret-key'], 401);

        $this->runCheck($domain);

        $domain->refresh();
        $this->assertSame(401, $domain->last_error);
        $this->assertSame('Invalid API key.', $domain->last_health_error);
        $this->assertSame(1, $domain->check_attempts);
        $this->assertSame(1, $domain->attemptTotal());
        $this->assertNull($domain->next_attempt_at);
        $this->assertStringNotContainsString('secret-key', (string) $domain->last_health_error);
        $this->assertSame(1, $domain->consecutive_failures);
        Http::assertSentCount(1);
    }

    public function test_http_200_without_status_true_is_not_connected(): void
    {
        $domain = $this->checkedDomain();
        $this->fakeStatus(['status' => false, 'message' => 'API is operational.'], 200);

        $this->runCheck($domain);

        $domain->refresh();
        $this->assertSame(200, $domain->last_error);
        $this->assertSame('The domain did not confirm the connection.', $domain->last_health_error);
        $this->assertSame('unconfirmed', $domain->connectionState()['connection']);
    }

    public function test_not_found_does_not_retry(): void
    {
        $domain = $this->checkedDomain();
        $this->fakeStatus('missing', 404);

        $this->runCheck($domain);

        $this->assertSame(404, $domain->refresh()->last_error);
        Http::assertSentCount(1);
    }

    public function test_redirect_is_not_followed(): void
    {
        $domain = $this->checkedDomain();
        $this->fakeStatus('', 302, ['Location' => 'http://127.0.0.1/secret']);

        $this->runCheck($domain);

        $this->assertSame(302, $domain->refresh()->last_error);
        Http::assertSentCount(1);
    }

    public function test_private_address_sends_no_request(): void
    {
        $domain = $this->checkedDomain();
        $this->resolver(['127.0.0.1']);
        Http::preventStrayRequests();

        $this->runCheck($domain);

        $domain->refresh();
        $this->assertNull($domain->last_error);
        $this->assertSame('The domain could not be reached.', $domain->last_health_error);
        $this->assertSame('Unreachable', $domain->lastErrorLabel());
        $this->assertSame(1, $domain->attemptTotal());
        Http::assertNothingSent();
    }

    public function test_server_error_retries_with_a_message_that_omits_the_key(): void
    {
        $domain = $this->checkedDomain();
        $this->fakeStatus('secret-key', 500);
        $job = new CheckDomainConnection($domain->id, (int) $domain->check_generation);
        $caught = null;

        try {
            app()->call([$job, 'handle']);
            $this->fail('The server error should be retried.');
        } catch (RuntimeException $exception) {
            $caught = $exception;
            $this->assertSame('The domain could not be reached.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $domain->refresh();
        $this->assertNull($domain->last_checked_at);
        $this->assertSame(500, $domain->last_error);
        $this->assertSame(1, $domain->check_attempts);
        $this->assertNotNull($domain->next_attempt_at);
        $this->assertTrue($domain->next_attempt_at->greaterThan(now()->addSeconds(50)));
        $this->assertStringNotContainsString('secret-key', (string) $domain->last_health_error);
        $job->failed($caught);
        $domain->refresh();
        $this->assertSame(500, $domain->last_error);
        $this->assertSame(5, $domain->check_attempts);
        $this->assertNotNull($domain->last_checked_at);
        $this->assertNull($domain->next_attempt_at);
    }

    public function test_a_changed_key_discards_the_old_check(): void
    {
        $domain = $this->checkedDomain();
        Http::preventStrayRequests();
        Http::fake([
            'https://aangankrafts.shop/api/status' => Http::response(['status' => true], 200),
        ]);
        $this->app->instance(HostResolver::class, new class($domain) implements HostResolver
        {
            public function __construct(private Domain $domain) {}

            public function addresses(string $host): array
            {
                $this->domain->update(['api_key' => 'replaced-key']);

                return ['93.184.216.34'];
            }
        });

        $this->runCheck($domain);

        $this->assertNull($domain->refresh()->last_checked_at);
        $this->assertSame('replaced-key', $domain->api_key);
    }

    public function test_the_third_server_error_finishes_inside_the_job(): void
    {
        $domain = $this->checkedDomain();
        $this->fakeStatus('', 503);
        $job = new CheckDomainConnection($domain->id, (int) $domain->check_generation);
        $job->job = new class
        {
            public function attempts(): int
            {
                return 5;
            }
        };

        app()->call([$job, 'handle']);

        $domain->refresh();
        $this->assertSame(503, $domain->last_error);
        $this->assertSame('503', $domain->lastErrorLabel());
        $this->assertSame(5, $domain->check_attempts);
        $this->assertSame(5, $domain->attemptTotal());
        $this->assertNotNull($domain->last_checked_at);
        $this->assertNull($domain->next_attempt_at);
        $this->assertSame('unreachable', $domain->connectionState()['connection']);
    }

    public function test_a_stale_generation_does_not_overwrite_a_newer_check(): void
    {
        $domain = $this->checkedDomain();
        $domain->forceFill([
            'check_generation' => 2,
            'last_checked_at' => now()->subMinute(),
            'last_error' => null,
            'last_health_error' => null,
            'check_attempts' => 1,
        ])->save();
        $this->fakeStatus('', 503);
        $job = new CheckDomainConnection($domain->id, 1);

        app()->call([$job, 'handle']);

        $domain->refresh();
        $this->assertNull($domain->last_error);
        $this->assertNull($domain->last_health_error);
        $this->assertNotNull($domain->last_checked_at);
        $this->assertSame('connected', $domain->connectionState()['connection']);
        Http::assertNothingSent();
    }

    public function test_manual_retry_keeps_the_last_error_and_queues_a_check(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'last_error' => 503,
            'last_health_error' => 'The domain could not be reached.',
            'last_checked_at' => now()->subMinute(),
            'check_attempts' => 5,
            'check_generation' => 1,
        ]);
        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.domains.retry', $domain))
            ->assertOk()
            ->assertJsonPath('message', 'Connection check queued.')
            ->assertJsonPath('domain.connection', 'checking')
            ->assertJsonPath('domain.last_error', 503)
            ->assertJsonPath('domain.check_attempts', 5)
            ->assertJsonMissingPath('domain.api_key');

        $domain->refresh();
        $this->assertSame(503, $domain->last_error);
        $this->assertSame(5, $domain->check_attempts);
        $this->assertSame(2, $domain->check_generation);
        $this->assertNull($domain->last_checked_at);
        $this->assertNull($domain->next_attempt_at);
        Queue::assertPushed(CheckDomainConnection::class, fn (CheckDomainConnection $job): bool => $job->domainId === $domain->id && $job->checkGeneration === 2 && $job->queue === 'domain-connections');
    }

    public function test_retry_is_allowed_while_connected_or_already_checking(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $connected = $this->domainFor($user, $category, $group, [
            'name' => 'connected.example',
            'api_url' => 'https://connected.example/api/status',
            'last_checked_at' => now()->subMinute(),
            'check_attempts' => 1,
        ]);
        $checking = $this->domainFor($user, $category, $group, [
            'last_error' => 503,
            'last_health_error' => 'The domain could not be reached.',
            'check_attempts' => 1,
            'next_attempt_at' => now()->addSeconds(5),
        ]);
        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.domains.retry', $connected))
            ->assertOk()
            ->assertJsonPath('domain.connection', 'checking');

        $this->actingAs($user)->postJson(route('admin.domains.retry', $checking))
            ->assertOk()
            ->assertJsonPath('message', 'Connection check queued.')
            ->assertJsonPath('domain.connection', 'checking')
            ->assertJsonPath('domain.last_error', 503);

        $this->assertNull($connected->refresh()->last_checked_at);
        $this->assertNull($checking->refresh()->next_attempt_at);
        Queue::assertPushed(CheckDomainConnection::class, 2);
    }

    public function test_editor_cannot_retry_another_users_domain(): void
    {
        [$category, $group] = $this->defaults();
        $domain = $this->domainFor(User::factory()->create(['role' => 'editor']), $category, $group, [
            'last_error' => 401,
            'last_health_error' => 'Invalid API key.',
            'last_checked_at' => now(),
            'check_attempts' => 1,
        ]);

        $this->actingAs(User::factory()->create(['role' => 'editor']))
            ->postJson(route('admin.domains.retry', $domain))
            ->assertNotFound();
    }

    public function test_bulk_retry_queues_checks_for_selected_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $first = $this->domainFor($user, $category, $group, [
            'name' => 'bulk-one.example.test',
            'api_url' => 'https://bulk-one.example.test/api/status',
            'last_error' => 503,
            'last_health_error' => 'The domain could not be reached.',
            'last_checked_at' => now()->subMinute(),
            'check_generation' => 1,
        ]);
        $second = $this->domainFor($user, $category, $group, [
            'name' => 'bulk-two.example.test',
            'api_url' => 'https://bulk-two.example.test/api/status',
            'last_error' => 401,
            'last_health_error' => 'Invalid API key.',
            'last_checked_at' => now()->subMinute(),
            'check_generation' => 3,
        ]);
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.domains.bulk-retry'), [
                'domain_ids' => [$first->id, $second->id],
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Queued connection check for 2 domains.')
            ->assertJsonCount(2, 'domains')
            ->assertJsonPath('domains.0.connection', 'checking')
            ->assertJsonPath('domains.1.connection', 'checking');

        $this->assertNull($first->refresh()->last_checked_at);
        $this->assertSame(2, $first->check_generation);
        $this->assertSame(Domain::CONNECTION_CHECKING, $first->connection_status);
        $this->assertNull($second->refresh()->last_checked_at);
        $this->assertSame(4, $second->check_generation);
        $this->assertSame(Domain::CONNECTION_CHECKING, $second->connection_status);

        Queue::assertPushed(CheckDomainConnection::class, 2);
        Queue::assertPushed(
            CheckDomainConnection::class,
            fn (CheckDomainConnection $job): bool => $job->domainId === $first->id && $job->checkGeneration === 2,
        );
        Queue::assertPushed(
            CheckDomainConnection::class,
            fn (CheckDomainConnection $job): bool => $job->domainId === $second->id && $job->checkGeneration === 4,
        );
    }

    public function test_bulk_retry_rejects_another_users_domain_ids(): void
    {
        [$category, $group] = $this->defaults();
        $editor = User::factory()->create(['role' => 'editor']);
        $own = $this->domainFor($editor, $category, $group, [
            'name' => 'own.example.test',
            'api_url' => 'https://own.example.test/api/status',
            'check_generation' => 1,
        ]);
        $foreign = $this->domainFor(User::factory()->create(['role' => 'editor']), $category, $group, [
            'name' => 'foreign.example.test',
            'api_url' => 'https://foreign.example.test/api/status',
            'check_generation' => 1,
        ]);
        Queue::fake();

        $this->actingAs($editor)
            ->postJson(route('admin.domains.bulk-retry'), [
                'domain_ids' => [$own->id, $foreign->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['domain_ids']);

        $this->assertSame(1, $own->refresh()->check_generation);
        Queue::assertNothingPushed();
    }

    public function test_bulk_retry_rejects_more_than_five_hundred_ids(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $this->domainFor($user, $category, $group);

        $this->actingAs($user)
            ->postJson(route('admin.domains.bulk-retry'), [
                'domain_ids' => range(1, 501),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['domain_ids']);
    }

    public function test_bulk_retry_requires_domain_ids(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $this->domainFor($user, $category, $group);

        $this->actingAs($user)
            ->postJson(route('admin.domains.bulk-retry'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['domain_ids']);
    }

    public function test_recheck_matching_sync_queues_checks_for_filtered_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $attention = $this->domainFor($user, $category, $group, [
            'name' => 'attention.example.test',
            'api_url' => 'https://attention.example.test/api/status',
            'connection_status' => Domain::CONNECTION_UNREACHABLE,
            'last_error' => 401,
            'check_generation' => 1,
        ]);
        $connected = $this->domainFor($user, $category, $group, [
            'name' => 'connected.example.test',
            'api_url' => 'https://connected.example.test/api/status',
            'connection_status' => Domain::CONNECTION_CONNECTED,
            'check_generation' => 1,
        ]);
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.domains.recheck-matching'), [
                'connection' => 'attention',
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 1)
            ->assertJsonPath('message', 'Queued connection check for 1 domain.');

        $this->assertSame(2, $attention->refresh()->check_generation);
        $this->assertSame(Domain::CONNECTION_CHECKING, $attention->connection_status);
        $this->assertSame(1, $connected->refresh()->check_generation);

        Queue::assertPushed(CheckDomainConnection::class, 1);
        Queue::assertPushed(
            CheckDomainConnection::class,
            fn (CheckDomainConnection $job): bool => $job->domainId === $attention->id && $job->checkGeneration === 2,
        );
        Queue::assertNotPushed(DispatchDomainConnectionRechecks::class);
    }

    public function test_recheck_matching_dispatches_job_above_sync_max(): void
    {
        config(['ldms.domain_recheck_sync_max' => 1]);

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $this->domainFor($user, $category, $group, [
            'name' => 'one.example.test',
            'api_url' => 'https://one.example.test/api/status',
        ]);
        $this->domainFor($user, $category, $group, [
            'name' => 'two.example.test',
            'api_url' => 'https://two.example.test/api/status',
        ]);
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.domains.recheck-matching'), [
                'connection' => 'all',
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 2);

        Queue::assertPushedOn(
            'domain-connections',
            DispatchDomainConnectionRechecks::class,
        );
        Queue::assertPushed(
            DispatchDomainConnectionRechecks::class,
            fn (DispatchDomainConnectionRechecks $job): bool => $job->userId === $user->id
                && $job->filters['connection'] === 'all',
        );
        Queue::assertNotPushed(CheckDomainConnection::class);
    }

    public function test_recheck_matching_returns_422_when_empty(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $this->domainFor($user, $category, $group, [
            'connection_status' => Domain::CONNECTION_CONNECTED,
        ]);
        Queue::fake();

        $this->actingAs($user)
            ->postJson(route('admin.domains.recheck-matching'), [
                'connection' => 'attention',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'No domains match the current filters.');

        Queue::assertNothingPushed();
    }

    public function test_recheck_matching_scopes_to_editor_owned_domains(): void
    {
        [$category, $group] = $this->defaults();
        $editor = User::factory()->create(['role' => 'editor']);
        $own = $this->domainFor($editor, $category, $group, [
            'name' => 'editor-own.example.test',
            'api_url' => 'https://editor-own.example.test/api/status',
            'check_generation' => 1,
        ]);
        $this->domainFor(User::factory()->create(['role' => 'editor']), $category, $group, [
            'name' => 'editor-other.example.test',
            'api_url' => 'https://editor-other.example.test/api/status',
            'check_generation' => 1,
        ]);
        Queue::fake();

        $this->actingAs($editor)
            ->postJson(route('admin.domains.recheck-matching'), [
                'connection' => 'all',
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 1);

        $this->assertSame(2, $own->refresh()->check_generation);
        Queue::assertPushed(CheckDomainConnection::class, 1);
    }

    public function test_dispatch_domain_connection_rechecks_job_queues_checks(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'name' => 'job.example.test',
            'api_url' => 'https://job.example.test/api/status',
            'check_generation' => 5,
        ]);
        Queue::fake([CheckDomainConnection::class]);

        (new DispatchDomainConnectionRechecks($user->id, [
            'q' => '',
            'connection' => 'all',
            'category_id' => null,
            'group_id' => null,
        ]))->handle(
            app(DomainListQuery::class),
            app(QueueDomainConnectionCheck::class),
        );

        $this->assertSame(6, $domain->refresh()->check_generation);
        Queue::assertPushed(
            CheckDomainConnection::class,
            fn (CheckDomainConnection $job): bool => $job->domainId === $domain->id && $job->checkGeneration === 6,
        );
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

    private function checkedDomain(): Domain
    {
        [$category, $group] = $this->defaults();

        return $this->domainFor(User::factory()->create(), $category, $group);
    }

    private function fakeStatus(mixed $body, int $status, array $headers = []): void
    {
        $this->resolver(['93.184.216.34']);
        Http::preventStrayRequests();
        Http::fake([
            'https://aangankrafts.shop/api/status' => Http::response($body, $status, $headers),
        ]);
    }

    /**
     * @param  list<string>  $addresses
     */
    private function resolver(array $addresses): void
    {
        $this->app->instance(HostResolver::class, new class($addresses) implements HostResolver
        {
            /**
             * @param  list<string>  $addresses
             */
            public function __construct(private array $addresses) {}

            public function addresses(string $host): array
            {
                return $this->addresses;
            }
        });
    }

    private function runCheck(Domain $domain): void
    {
        app()->call([
            app(CheckDomainConnection::class, [
                'domainId' => $domain->id,
                'checkGeneration' => (int) $domain->check_generation,
            ]),
            'handle',
        ]);
    }
}

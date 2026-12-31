<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Models\WpLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WpBatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Create dispatches distribution jobs; keep these tests focused on persistence/UI.
        Queue::fake();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.wp-batches.index'))
            ->assertRedirect(route('login'));
    }

    public function test_guest_json_post_returns_401(): void
    {
        $this->postJson(route('admin.wp-batches.store'), [
            'name' => 'Spring drop',
            'chunksize' => 100,
            'domain_ids' => [1],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertUnauthorized();
    }

    public function test_wp_batch_index_renders_workspace(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.wp-batches.index'))
            ->assertOk()
            ->assertSeeText('WP batches')
            ->assertSeeText('No batches yet')
            ->assertSeeText('New batch')
            ->assertSee('wpBatchForm()', false);
    }

    public function test_signed_in_user_creates_a_wp_batch_with_links_on_every_domain(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $first = $this->domainFor($user, $category, $group, [
            'name' => 'one.example.test',
            'api_url' => 'https://one.example.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);
        $second = $this->domainFor($user, $category, $group, [
            'name' => 'two.example.test',
            'api_url' => 'https://two.example.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);

        $keywords = implode("\n", ['alpha', 'beta', 'gamma']);
        $urls = implode("\n", [
            'https://example.test/a',
            'https://example.test/b',
            'https://example.test/c',
        ]);

        $response = $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Spring drop',
            'chunksize' => 2,
            'description' => 'First WP distribution',
            'domain_ids' => [$first->id, $second->id],
            'keywords' => $keywords,
            'urls' => $urls,
        ]);

        $response->assertCreated()
            ->assertJsonPath('message', 'Batch created.')
            ->assertJsonPath('batch.name', 'Spring drop')
            ->assertJsonPath('batch.chunksize', 2)
            ->assertJsonPath('batch.total_links', 3)
            ->assertJsonPath('batch.total_domains', 2)
            ->assertJsonPath('batch.success_count', 0)
            ->assertJsonPath('batch.failed_count', 0)
            ->assertJsonPath('batch.delivery_total', 6)
            ->assertJsonPath('batch.remaining_count', 6)
            ->assertJsonPath('batch.status', 'Processing');

        $batch = WpBatch::query()->firstOrFail();
        $this->assertSame('spring-drop', $batch->slug);
        $this->assertSame('First WP distribution', $batch->description);
        $this->assertSame(0, $batch->processed_count);
        $this->assertNotNull($batch->started_at);

        $this->assertDatabaseCount('wp_links', 3);
        $this->assertDatabaseCount('wp_batch_domains', 2);
        $this->assertDatabaseCount('batches', 0);
        $this->assertDatabaseCount('links', 0);

        $this->assertSame([1, 1, 2], WpLink::query()->orderBy('id')->pluck('chunk_id')->all());
        $this->assertSame(['alpha', 'beta', 'gamma'], WpLink::query()->orderBy('id')->pluck('keyword')->all());

        $batchDomain = WpBatchDomain::query()->where('wp_domain_id', $first->id)->firstOrFail();
        $this->assertSame(3, $batchDomain->total_links);
        $this->assertSame(2, $batchDomain->total_chunks);
        $this->assertSame(0, $batchDomain->completed_links);

        $secondBatchDomain = WpBatchDomain::query()->where('wp_domain_id', $second->id)->firstOrFail();
        $this->assertSame(3, $secondBatchDomain->total_links);
    }

    public function test_chunksize_above_5000_returns_422(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Too large chunk',
            'chunksize' => 5001,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.chunksize.0', 'Chunk size must be 5000 or fewer.');

        $this->assertDatabaseCount('wp_batches', 0);
    }

    public function test_unequal_keyword_and_url_counts_return_422(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Broken pair',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => 'https://example.test/a',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.keywords.0', 'Keyword and URL line counts must match.')
            ->assertJsonPath('errors.urls.0', 'Keyword and URL line counts must match.');

        $this->assertDatabaseCount('wp_batches', 0);
        $this->assertDatabaseCount('wp_links', 0);
        $this->assertDatabaseCount('wp_batch_domains', 0);
    }

    public function test_duplicate_url_in_paste_returns_422(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Dupes',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/a",
        ])->assertUnprocessable()
            ->assertJsonPath('errors.urls.0', 'URL on line 2 is duplicated in this batch.');

        $this->assertDatabaseCount('wp_batches', 0);
    }

    public function test_empty_domain_selection_returns_422(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'No domains',
            'chunksize' => 100,
            'domain_ids' => [],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['domain_ids']);

        $this->assertDatabaseCount('wp_batches', 0);
    }

    public function test_editor_cannot_use_another_users_wp_domain(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($editor)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Foreign domain',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.domain_ids.0', 'Choose domains you can use.');

        $this->assertDatabaseCount('wp_batches', 0);
    }

    public function test_admin_can_use_another_users_wp_domain(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $admin = User::factory()->create(['role' => 'admin']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($admin)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Admin batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated()
            ->assertJsonPath('batch.total_domains', 1);

        $this->assertDatabaseCount('wp_batches', 1);
        $this->assertDatabaseCount('wp_links', 1);
        $this->assertDatabaseCount('wp_batch_domains', 1);
    }

    public function test_owner_can_delete_a_wp_batch_and_cascade_children(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Delete me',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        $this->actingAs($user)
            ->deleteJson(route('admin.wp-batches.destroy', $batch), [
                'mode' => 'local',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Batch deleted.');

        $this->assertDatabaseCount('wp_batches', 0);
        $this->assertDatabaseCount('wp_links', 0);
        $this->assertDatabaseCount('wp_batch_domains', 0);
    }

    public function test_remote_destroy_waits_until_distribution_finishes(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Keep me',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        $this->actingAs($user)
            ->deleteJson(route('admin.wp-batches.destroy', $batch), [
                'mode' => 'remote',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Wait for distribution to finish before deleting from remote sites.');

        $this->assertDatabaseCount('wp_batches', 1);
    }

    public function test_editor_cannot_delete_another_users_wp_batch(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($owner)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Private batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        $this->actingAs($editor)
            ->deleteJson(route('admin.wp-batches.destroy', $batch), [
                'mode' => 'local',
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('wp_batches', 1);
        $this->assertDatabaseCount('wp_links', 1);
        $this->assertDatabaseCount('wp_batch_domains', 1);
    }

    public function test_wp_batch_show_returns_batch_summary_without_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $first = $this->domainFor($user, $category, $group, [
            'name' => 'one.example.test',
            'api_url' => 'https://one.example.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);
        $second = $this->domainFor($user, $category, $group, [
            'name' => 'two.example.test',
            'api_url' => 'https://two.example.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Domain status batch',
            'chunksize' => 100,
            'domain_ids' => [$first->id, $second->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batch->forceFill([
            'success_count' => 1,
            'failed_count' => 1,
            'processed_count' => 2,
        ])->save();

        $this->actingAs($user)
            ->getJson(route('admin.wp-batches.show', $batch))
            ->assertOk()
            ->assertJsonPath('batch.delivery_total', 2)
            ->assertJsonPath('batch.total_domains', 2)
            ->assertJsonPath('batch.success_count', 1)
            ->assertJsonPath('batch.failed_count', 1)
            ->assertJsonMissingPath('domains');
    }

    public function test_editor_cannot_view_another_users_wp_batch_show(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($owner)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Private show',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        $this->actingAs($editor)
            ->getJson(route('admin.wp-batches.show', $batch))
            ->assertNotFound();
    }

    public function test_wp_batch_index_includes_progress_fields(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Progress batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $this->actingAs($user)
            ->get(route('admin.wp-batches.index'))
            ->assertOk()
            ->assertSee('batch-progress', false)
            ->assertSee('batch-status', false)
            ->assertSee('batch-card-list', false)
            ->assertSee('"status":"Processing"', false)
            ->assertSee('"delivery_total":1', false)
            ->assertSee('openView', false)
            ->assertSee('remove', false)
            ->assertSee('Open analysis', false)
            ->assertSee('analysisUrl', false);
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

    /**
     * @param  array<string, mixed>  $extra
     */
    private function domainFor(User $user, WpCategory $category, WpGroup $group, array $extra = []): WpDomain
    {
        return WpDomain::factory()->for($user)->create([
            'name' => 'wp-one.example.test',
            'api_url' => 'https://wp-one.example.test/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'secret-key',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
            'notes' => null,
            ...$extra,
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Jobs\DispatchFailedBatchDomainRetries;
use App\Jobs\FlushBatchProgressBroadcasts;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\Link;
use App\Models\User;
use App\Support\PresentBatchProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BatchTest extends TestCase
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
        $this->get(route('admin.batches.index'))
            ->assertRedirect(route('login'));
    }

    public function test_guest_json_post_returns_401(): void
    {
        $this->postJson(route('admin.batches.store'), [
            'name' => 'Spring drop',
            'chunksize' => 100,
            'domain_ids' => [1],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertUnauthorized();
    }

    public function test_batch_index_renders_workspace(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.batches.index'))
            ->assertOk()
            ->assertSeeText('Links Batch')
            ->assertSeeText('No batches yet')
            ->assertSeeText('New batch')
            ->assertSee('batchForm()', false);
    }

    public function test_signed_in_user_creates_a_batch_with_links_and_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $first = $this->domainFor($user, $category, $group, [
            'name' => 'one.example.test',
            'api_url' => 'https://one.example.test/api/status',
        ]);
        $second = $this->domainFor($user, $category, $group, [
            'name' => 'two.example.test',
            'api_url' => 'https://two.example.test/api/status',
        ]);

        $keywords = implode("\n", ['alpha', 'beta', 'gamma']);
        $urls = implode("\n", [
            'https://example.test/a',
            'https://example.test/b',
            'https://example.test/c',
        ]);

        $response = $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Spring drop',
            'chunksize' => 2,
            'description' => 'First distribution',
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

        $batch = Batch::query()->firstOrFail();
        $this->assertSame('spring-drop', $batch->slug);
        $this->assertSame('First distribution', $batch->description);
        $this->assertSame(0, $batch->processed_count);
        $this->assertNotNull($batch->started_at);

        $this->assertDatabaseCount('links', 3);
        $this->assertDatabaseCount('batch_domains', 2);

        $this->assertSame([1, 1, 2], Link::query()->orderBy('id')->pluck('chunk_id')->all());
        $this->assertSame(['alpha', 'beta', 'gamma'], Link::query()->orderBy('id')->pluck('keyword')->all());

        $batchDomain = BatchDomain::query()->where('domain_id', $first->id)->firstOrFail();
        $this->assertSame(3, $batchDomain->total_links);
        $this->assertSame(2, $batchDomain->total_chunks);
        $this->assertSame(0, $batchDomain->completed_links);
    }

    public function test_unequal_keyword_and_url_counts_return_422(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Broken pair',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => 'https://example.test/a',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.keywords.0', 'Keyword and URL line counts must match.')
            ->assertJsonPath('errors.urls.0', 'Keyword and URL line counts must match.');

        $this->assertDatabaseCount('batches', 0);
        $this->assertDatabaseCount('links', 0);
        $this->assertDatabaseCount('batch_domains', 0);
    }

    public function test_duplicate_url_in_paste_returns_422(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Dupes',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/a",
        ])->assertUnprocessable()
            ->assertJsonPath('errors.urls.0', 'URL on line 2 is duplicated in this batch.');

        $this->assertDatabaseCount('batches', 0);
    }

    public function test_empty_domain_selection_returns_422(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'No domains',
            'chunksize' => 100,
            'domain_ids' => [],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['domain_ids']);

        $this->assertDatabaseCount('batches', 0);
    }

    public function test_editor_cannot_use_another_users_domain(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($editor)->postJson(route('admin.batches.store'), [
            'name' => 'Foreign domain',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.domain_ids.0', 'Choose domains you can use.');

        $this->assertDatabaseCount('batches', 0);
    }

    public function test_admin_can_use_another_users_domain(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $admin = User::factory()->create(['role' => 'admin']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($admin)->postJson(route('admin.batches.store'), [
            'name' => 'Admin batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated()
            ->assertJsonPath('batch.total_domains', 1);

        $this->assertDatabaseCount('batches', 1);
        $this->assertDatabaseCount('links', 1);
        $this->assertDatabaseCount('batch_domains', 1);
    }

    public function test_default_chunksize_can_be_one_hundred(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Default chunk',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated()
            ->assertJsonPath('batch.chunksize', 100);
    }

    public function test_owner_can_delete_a_batch_and_cascade_children(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Delete me',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        $this->actingAs($user)
            ->deleteJson(route('admin.batches.destroy', $batch), [
                'mode' => 'local',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Batch deleted.');

        $this->assertDatabaseCount('batches', 0);
        $this->assertDatabaseCount('links', 0);
        $this->assertDatabaseCount('batch_domains', 0);
    }

    public function test_editor_cannot_delete_another_users_batch(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($owner)->postJson(route('admin.batches.store'), [
            'name' => 'Private batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        $this->actingAs($editor)
            ->deleteJson(route('admin.batches.destroy', $batch), [
                'mode' => 'local',
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('batches', 1);
        $this->assertDatabaseCount('links', 1);
        $this->assertDatabaseCount('batch_domains', 1);
    }

    public function test_batch_index_includes_progress_fields(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Progress batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $this->actingAs($user)
            ->get(route('admin.batches.index'))
            ->assertOk()
            ->assertSee('batch-progress', false)
            ->assertSee('batch-status', false)
            ->assertSee('batch-card-list', false)
            ->assertSee('"status":"Processing"', false)
            ->assertSee('"delivery_total":1', false)
            ->assertSee('openView', false)
            ->assertSee('remove', false);
    }

    public function test_batch_show_returns_batch_summary_without_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $first = $this->domainFor($user, $category, $group, [
            'name' => 'one.example.test',
            'api_url' => 'https://one.example.test/api/status',
        ]);
        $second = $this->domainFor($user, $category, $group, [
            'name' => 'two.example.test',
            'api_url' => 'https://two.example.test/api/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Domain status batch',
            'chunksize' => 100,
            'domain_ids' => [$first->id, $second->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $batch->forceFill([
            'success_count' => 1,
            'failed_count' => 1,
            'processed_count' => 2,
        ])->save();

        $this->actingAs($user)
            ->getJson(route('admin.batches.show', $batch))
            ->assertOk()
            ->assertJsonPath('batch.delivery_total', 2)
            ->assertJsonPath('batch.total_domains', 2)
            ->assertJsonPath('batch.success_count', 1)
            ->assertJsonPath('batch.failed_count', 1)
            ->assertJsonMissingPath('domains');
    }

    public function test_editor_cannot_view_another_users_batch_show(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($owner)->postJson(route('admin.batches.store'), [
            'name' => 'Private show',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        $this->actingAs($editor)
            ->getJson(route('admin.batches.show', $batch))
            ->assertNotFound();
    }

    public function test_show_presents_distribution_site_counts(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domains = [];

        for ($i = 1; $i <= 4; $i++) {
            $domains[] = $this->domainFor($user, $category, $group, [
                'name' => sprintf('site-%d.example.test', $i),
                'api_url' => sprintf('https://site-%d.example.test/api/status', $i),
            ]);
        }

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Site counts batch',
            'chunksize' => 100,
            'domain_ids' => array_map(fn (Domain $domain): int => $domain->id, $domains),
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $rows = BatchDomain::query()->where('batch_id', $batch->id)->orderBy('id')->get();
        $this->assertCount(4, $rows);

        // Finished (includes completed with failures)
        $rows[0]->forceFill([
            'total_links' => 2,
            'completed_links' => 1,
            'failed_links' => 1,
            'completed_at' => now(),
        ])->save();

        // Failed
        $rows[1]->forceFill([
            'total_links' => 2,
            'completed_links' => 0,
            'failed_links' => 2,
            'completed_at' => now(),
        ])->save();

        // Queued
        $rows[2]->forceFill([
            'total_links' => 2,
            'completed_links' => 0,
            'failed_links' => 0,
            'completed_at' => null,
        ])->save();

        // Processing
        $rows[3]->forceFill([
            'total_links' => 2,
            'completed_links' => 1,
            'failed_links' => 0,
            'completed_at' => null,
        ])->save();

        $this->actingAs($user)
            ->getJson(route('admin.batches.show', $batch))
            ->assertOk()
            ->assertJsonPath('batch.sites.finished', 1)
            ->assertJsonPath('batch.sites.failed', 1)
            ->assertJsonPath('batch.sites.queued', 1)
            ->assertJsonPath('batch.sites.processing', 1)
            ->assertJsonPath('batch.sites.total', 4);
    }

    public function test_batch_analysis_page_lists_paginated_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domains = [];

        for ($i = 1; $i <= 26; $i++) {
            $domains[] = $this->domainFor($user, $category, $group, [
                'name' => sprintf('site-%02d.example.test', $i),
                'api_url' => sprintf('https://site-%02d.example.test/api/status', $i),
            ]);
        }

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Analysis batch',
            'chunksize' => 100,
            'domain_ids' => array_map(fn (Domain $domain): int => $domain->id, $domains),
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', $batch))
            ->assertOk()
            ->assertSeeText('Analysis batch')
            ->assertSeeText('Domain results')
            ->assertSeeText('Domains')
            ->assertSeeText('Links')
            ->assertSeeText('site-01.example.test')
            ->assertDontSeeText('site-26.example.test');

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', ['batch' => $batch, 'page' => 2]))
            ->assertOk()
            ->assertSeeText('site-26.example.test');

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', ['batch' => $batch, 'q' => 'site-26']))
            ->assertOk()
            ->assertSeeText('site-26.example.test')
            ->assertDontSeeText('site-01.example.test');
    }

    public function test_batch_analysis_lists_and_filters_links(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $keywords = [];
        $urls = [];

        for ($i = 1; $i <= 26; $i++) {
            $keywords[] = sprintf('keyword-%02d', $i);
            $urls[] = sprintf('https://example.test/link-%02d', $i);
        }

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Links analysis',
            'chunksize' => 10,
            'domain_ids' => [$domain->id],
            'keywords' => implode("\n", $keywords),
            'urls' => implode("\n", $urls),
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', [
                'batch' => $batch,
                'tab' => 'links',
                'links_per_page' => 10,
            ]))
            ->assertOk()
            ->assertSeeText('Links in this batch')
            ->assertSee('keyword-01')
            ->assertDontSee('keyword-26');

        $this->actingAs($user)
            ->getJson(route('admin.batches.analysis.links', [
                'batch' => $batch,
                'links_per_page' => 10,
                'links_page' => 3,
            ]))
            ->assertOk()
            ->assertJsonPath('links.0.keyword', 'keyword-21')
            ->assertJsonPath('links.0.serial', 21)
            ->assertJsonPath('meta.current_page', 3)
            ->assertJsonPath('meta.total', 26);

        $this->actingAs($user)
            ->getJson(route('admin.batches.analysis.links', [
                'batch' => $batch,
                'links_q' => 'keyword-26',
            ]))
            ->assertOk()
            ->assertJsonPath('links.0.keyword', 'keyword-26')
            ->assertJsonPath('links.0.url', 'https://example.test/link-26')
            ->assertJsonPath('links.0.serial', 1)
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', [
                'batch' => $batch,
                'links_q' => 'keyword-26',
                'q' => 'no-such-domain',
            ]))
            ->assertOk()
            ->assertSeeText('No domains match these filters.');
    }

    public function test_editor_cannot_fetch_another_users_analysis_links(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($owner)->postJson(route('admin.batches.store'), [
            'name' => 'Private links json',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        $this->actingAs($editor)
            ->getJson(route('admin.batches.analysis.links', $batch))
            ->assertNotFound();
    }

    public function test_editor_cannot_open_another_users_batch_analysis(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($owner)->postJson(route('admin.batches.store'), [
            'name' => 'Private analysis',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        $this->actingAs($editor)
            ->get(route('admin.batches.analysis', $batch))
            ->assertNotFound();
    }

    public function test_batch_analysis_shows_failed_domain_error_and_no_more_retries(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'name' => 'broken.example.test',
            'api_url' => 'https://broken.example.test/api/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Failed analysis',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->where('domain_id', $domain->id)->firstOrFail();
        $batchDomain->forceFill([
            'failed_chunks' => 1,
            'failed_links' => 1,
            'attempts' => 1,
            'last_error' => 'Invalid API key.',
            'next_attempt_at' => null,
            'completed_at' => now(),
            'failed_links_chunks_data' => [
                '1' => ['reason' => 'Invalid API key.', 'http_status' => 401],
            ],
        ])->save();

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', $batch))
            ->assertOk()
            ->assertSeeText('broken.example.test')
            ->assertSeeText('Invalid API key.')
            ->assertSeeText('No more retries');
    }

    public function test_batch_analysis_shows_next_attempt_while_processing(): void
    {
        $this->freezeTime();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'name' => 'retrying.example.test',
            'api_url' => 'https://retrying.example.test/api/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Retry analysis',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->where('domain_id', $domain->id)->firstOrFail();
        $batchDomain->forceFill([
            'attempts' => 1,
            'last_error' => 'The remote host is under resource pressure. (HTTP 508)',
            'next_attempt_at' => now()->addMinutes(5),
            'completed_at' => null,
        ])->save();

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', $batch))
            ->assertOk()
            ->assertSeeText('retrying.example.test')
            ->assertSeeText('The remote host is under resource pressure. (HTTP 508)')
            ->assertSeeText('Next attempt in 5 minutes');
    }

    public function test_retry_failed_domains_reopens_hard_failed_chunks_and_queues_fan_out(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Manual retry',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->where('domain_id', $domain->id)->firstOrFail();
        $batchDomain->forceFill([
            'failed_chunks' => 1,
            'failed_links' => 1,
            'attempts' => 3,
            'last_error' => 'Invalid API key.',
            'completed_at' => now(),
            'failed_links_chunks_data' => [
                '1' => ['reason' => 'Invalid API key.', 'http_status' => 401],
            ],
        ])->save();
        $batch->forceFill([
            'failed_count' => 1,
            'processed_count' => 1,
            'completed_at' => now(),
        ])->save();

        $this->actingAs($user)
            ->from(route('admin.batches.analysis', $batch))
            ->post(route('admin.batches.retry-failed', $batch), [
                'q' => '',
                'status' => 'all',
                'per_page' => 25,
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.message', 'Queued retry for 1 failed domain(s).');

        $batchDomain->refresh();
        $this->assertNull($batchDomain->completed_at);
        $this->assertSame(0, $batchDomain->attempts);
        $this->assertSame(0, $batchDomain->failed_chunks);
        $this->assertSame(0, $batchDomain->failed_links);
        $this->assertNull($batchDomain->failed_links_chunks_data);
        $this->assertNull($batchDomain->last_error);

        $batch->refresh();
        $this->assertSame(0, $batch->failed_count);
        $this->assertSame(0, $batch->processed_count);
        $this->assertNull($batch->completed_at);

        Queue::assertPushed(
            DispatchFailedBatchDomainRetries::class,
            fn (DispatchFailedBatchDomainRetries $job): bool => $job->batchId === $batch->id
                && $job->domainIds === [$domain->id],
        );
    }

    public function test_retry_failed_keeps_successful_chunks_on_partial_domain_failure(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Partial retry',
            'chunksize' => 1,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->where('domain_id', $domain->id)->firstOrFail();
        $batchDomain->forceFill([
            'total_chunks' => 2,
            'completed_chunks' => 1,
            'failed_chunks' => 1,
            'total_links' => 2,
            'completed_links' => 1,
            'failed_links' => 1,
            'attempts' => 2,
            'last_error' => 'The remote host is under resource pressure.',
            'completed_at' => now(),
            'chunk_results' => [
                '1' => [
                    'success' => 1,
                    'failed' => 0,
                ],
            ],
            'failed_links_chunks_data' => [
                '2' => ['reason' => 'The remote host is under resource pressure.', 'http_status' => 508],
            ],
        ])->save();
        $batch->forceFill([
            'success_count' => 1,
            'failed_count' => 1,
            'processed_count' => 2,
            'completed_at' => now(),
        ])->save();

        $this->actingAs($user)
            ->post(route('admin.batches.retry-failed', $batch))
            ->assertRedirect();

        $batchDomain->refresh();
        $this->assertNull($batchDomain->completed_at);
        $this->assertSame(1, $batchDomain->completed_chunks);
        $this->assertSame(1, $batchDomain->completed_links);
        $this->assertSame(0, $batchDomain->failed_chunks);
        $this->assertSame(0, $batchDomain->failed_links);
        $this->assertSame(1, $batchDomain->chunk_results['1']['success']);
        $this->assertSame(0, $batchDomain->chunk_results['1']['failed']);
        $this->assertArrayNotHasKey('remote', $batchDomain->chunk_results['1']);
        $this->assertNull($batchDomain->failed_links_chunks_data);

        $batch->refresh();
        $this->assertSame(1, $batch->success_count);
        $this->assertSame(0, $batch->failed_count);
        $this->assertSame(1, $batch->processed_count);
    }

    public function test_retry_failed_with_nothing_to_retry_shows_warning(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Nothing to retry',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        $this->actingAs($user)
            ->post(route('admin.batches.retry-failed', $batch))
            ->assertRedirect()
            ->assertSessionHas('toast.message', 'No failed domains to retry.')
            ->assertSessionHas('toast.type', 'warning');

        Queue::assertNotPushed(DispatchFailedBatchDomainRetries::class);
    }

    public function test_editor_cannot_retry_another_users_failed_domains(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($owner)->postJson(route('admin.batches.store'), [
            'name' => 'Owned batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        $this->actingAs($editor)
            ->post(route('admin.batches.retry-failed', $batch))
            ->assertNotFound();
    }

    public function test_json_retry_failed_reopens_domains_and_returns_presented_batch(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'List retry',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->where('domain_id', $domain->id)->firstOrFail();
        $batchDomain->forceFill([
            'failed_chunks' => 1,
            'failed_links' => 1,
            'attempts' => 3,
            'last_error' => 'Invalid API key.',
            'completed_at' => now(),
            'failed_links_chunks_data' => [
                '1' => ['reason' => 'Invalid API key.', 'http_status' => 401],
            ],
        ])->save();
        $batch->forceFill([
            'failed_count' => 1,
            'processed_count' => 1,
            'completed_at' => now(),
        ])->save();

        $this->actingAs($user)
            ->postJson(route('admin.batches.retry-failed', $batch))
            ->assertOk()
            ->assertJsonPath('type', 'success')
            ->assertJsonPath('message', 'Queued retry for 1 failed domain(s).')
            ->assertJsonPath('batch.status', 'Processing')
            ->assertJsonPath('batch.can_retry_failed', false)
            ->assertJsonPath('batch.retryable_failed_domains', 0);

        $this->assertNull($batch->refresh()->completed_at);
        $this->assertNull($batchDomain->refresh()->completed_at);

        Queue::assertPushed(
            DispatchFailedBatchDomainRetries::class,
            fn (DispatchFailedBatchDomainRetries $job): bool => $job->batchId === $batch->id
                && $job->domainIds === [$domain->id],
        );
        Queue::assertPushedOn('broadcasts', FlushBatchProgressBroadcasts::class);
    }

    public function test_json_retry_failed_is_blocked_while_paused(): void
    {
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
            'processed_count' => 1,
            'failed_count' => 1,
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.batches.retry-failed', $batch))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Resume distribution before retrying failed domains.');
    }

    public function test_json_retry_failed_is_blocked_during_deletion_work(): void
    {
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'started_at' => now(),
            'completed_at' => now(),
            'processed_count' => 1,
            'failed_count' => 1,
        ]);
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();

        $this->actingAs($user)
            ->postJson(route('admin.batches.retry-failed', $batch))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Finish or cancel deletion work before retrying distribution.');
    }

    public function test_show_payload_includes_can_retry_failed_for_hard_failed_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Retry flag',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->where('domain_id', $domain->id)->firstOrFail();
        $batchDomain->forceFill([
            'failed_chunks' => 1,
            'failed_links' => 1,
            'completed_at' => now(),
            'failed_links_chunks_data' => [
                '1' => ['reason' => 'Invalid API key.', 'http_status' => 401],
            ],
        ])->save();
        $batch->forceFill([
            'failed_count' => 1,
            'processed_count' => 1,
            'completed_at' => now(),
        ])->save();

        $this->actingAs($user)
            ->getJson(route('admin.batches.show', $batch))
            ->assertOk()
            ->assertJsonPath('batch.can_retry_failed', true)
            ->assertJsonPath('batch.retryable_failed_domains', 1)
            ->assertJsonPath('batch.status', 'Failed');
    }

    public function test_present_progress_sets_can_retry_failed_false_when_no_failures(): void
    {
        $batch = Batch::factory()->create([
            'started_at' => now(),
            'failed_count' => 0,
            'processed_count' => 1,
            'success_count' => 1,
            'total_links' => 1,
            'total_domains' => 1,
        ]);

        $payload = PresentBatchProgress::from($batch);

        $this->assertFalse($payload['can_retry_failed']);
    }

    public function test_present_progress_sets_can_retry_failed_false_when_paused(): void
    {
        $batch = Batch::factory()->create([
            'started_at' => now(),
            'paused_at' => now(),
            'processed_count' => 2,
            'failed_count' => 2,
        ]);

        $payload = PresentBatchProgress::from($batch);

        $this->assertFalse($payload['can_retry_failed']);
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
}

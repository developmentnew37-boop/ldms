<?php

namespace Tests\Feature;

use App\Jobs\DispatchFailedWpBatchDomainRetries;
use App\Jobs\FlushWpBatchProgressBroadcasts;
use App\Models\User;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Support\PresentWpBatchProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WpBatchAnalysisTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_guest_is_redirected_from_wp_batch_analysis(): void
    {
        $batch = WpBatch::factory()->create();

        $this->get(route('admin.wp-batches.analysis', $batch))
            ->assertRedirect(route('login'));
    }

    public function test_wp_batch_analysis_page_lists_paginated_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domains = [];

        for ($i = 1; $i <= 26; $i++) {
            $domains[] = $this->domainFor($user, $category, $group, [
                'name' => sprintf('site-%02d.example.test', $i),
                'api_url' => sprintf('https://site-%02d.example.test/wp-json/pbn-hidden-link-manager/v1/status', $i),
            ]);
        }

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Analysis batch',
            'chunksize' => 100,
            'domain_ids' => array_map(fn (WpDomain $domain): int => $domain->id, $domains),
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', $batch))
            ->assertOk()
            ->assertSeeText('Analysis batch')
            ->assertSeeText('Domain results')
            ->assertSeeText('Domains')
            ->assertSeeText('Links')
            ->assertSeeText('site-01.example.test')
            ->assertDontSeeText('site-26.example.test')
            ->assertSee('wpBatchAnalysis(', false)
            ->assertDontSee('Update URL', false)
            ->assertDontSee('admin.wp-batches.update-link', false);

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', ['batch' => $batch, 'page' => 2]))
            ->assertOk()
            ->assertSeeText('site-26.example.test');

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', ['batch' => $batch, 'q' => 'site-26']))
            ->assertOk()
            ->assertSeeText('site-26.example.test')
            ->assertDontSeeText('site-01.example.test');
    }

    public function test_wp_batch_analysis_lists_and_filters_links(): void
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

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Links analysis',
            'chunksize' => 10,
            'domain_ids' => [$domain->id],
            'keywords' => implode("\n", $keywords),
            'urls' => implode("\n", $urls),
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', [
                'batch' => $batch,
                'tab' => 'links',
                'links_per_page' => 10,
            ]))
            ->assertOk()
            ->assertSeeText('Links in this batch');

        $this->actingAs($user)
            ->getJson(route('admin.wp-batches.analysis.links', [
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
            ->getJson(route('admin.wp-batches.analysis.links', [
                'batch' => $batch,
                'links_q' => 'keyword-26',
            ]))
            ->assertOk()
            ->assertJsonPath('links.0.keyword', 'keyword-26')
            ->assertJsonPath('links.0.url', 'https://example.test/link-26')
            ->assertJsonPath('links.0.serial', 1)
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', [
                'batch' => $batch,
                'links_q' => 'keyword-26',
                'q' => 'no-such-domain',
            ]))
            ->assertOk()
            ->assertSeeText('No domains match these filters.');
    }

    public function test_owner_can_load_wp_batch_analysis_domains_json(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'name' => 'analysis-json.example.test',
            'api_url' => 'https://analysis-json.example.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Domains json',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        $this->actingAs($user)
            ->getJson(route('admin.wp-batches.analysis.domains', $batch))
            ->assertOk()
            ->assertJsonPath('domains.0.name', 'analysis-json.example.test')
            ->assertJsonPath('meta.q', '')
            ->assertJsonPath('meta.status', 'all')
            ->assertJsonPath('meta.per_page', 25);
    }

    public function test_editor_cannot_fetch_another_users_analysis_links(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($owner)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Private links json',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        $this->actingAs($editor)
            ->getJson(route('admin.wp-batches.analysis.links', $batch))
            ->assertNotFound();
    }

    public function test_editor_cannot_fetch_another_users_analysis_domains(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($owner)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Private domains json',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        $this->actingAs($editor)
            ->getJson(route('admin.wp-batches.analysis.domains', $batch))
            ->assertNotFound();
    }

    public function test_editor_cannot_open_another_users_wp_batch_analysis(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($owner)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Private analysis',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        $this->actingAs($editor)
            ->get(route('admin.wp-batches.analysis', $batch))
            ->assertNotFound();
    }

    public function test_wp_batch_analysis_shows_failed_domain_error_and_no_more_retries(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'name' => 'broken.example.test',
            'api_url' => 'https://broken.example.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Failed analysis',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batchDomain = WpBatchDomain::query()->where('wp_batch_id', $batch->id)->where('wp_domain_id', $domain->id)->firstOrFail();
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
            ->get(route('admin.wp-batches.analysis', $batch))
            ->assertOk()
            ->assertSeeText('broken.example.test')
            ->assertSeeText('Invalid API key.')
            ->assertSeeText('No more retries');
    }

    public function test_wp_batch_analysis_shows_next_attempt_while_processing(): void
    {
        $this->freezeTime();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'name' => 'retrying.example.test',
            'api_url' => 'https://retrying.example.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Retry analysis',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batchDomain = WpBatchDomain::query()->where('wp_batch_id', $batch->id)->where('wp_domain_id', $domain->id)->firstOrFail();
        $batchDomain->forceFill([
            'attempts' => 1,
            'last_error' => 'The remote host is under resource pressure. (HTTP 508)',
            'next_attempt_at' => now()->addMinutes(5),
            'completed_at' => null,
        ])->save();

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', $batch))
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

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Manual retry',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batchDomain = WpBatchDomain::query()->where('wp_batch_id', $batch->id)->where('wp_domain_id', $domain->id)->firstOrFail();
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
            ->from(route('admin.wp-batches.analysis', $batch))
            ->post(route('admin.wp-batches.retry-failed', $batch), [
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
            DispatchFailedWpBatchDomainRetries::class,
            fn (DispatchFailedWpBatchDomainRetries $job): bool => $job->batchId === $batch->id
                && $job->domainIds === [$domain->id],
        );
    }

    public function test_retry_failed_keeps_successful_chunks_on_partial_domain_failure(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Partial retry',
            'chunksize' => 1,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batchDomain = WpBatchDomain::query()->where('wp_batch_id', $batch->id)->where('wp_domain_id', $domain->id)->firstOrFail();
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
            ->post(route('admin.wp-batches.retry-failed', $batch))
            ->assertRedirect();

        $batchDomain->refresh();
        $this->assertNull($batchDomain->completed_at);
        $this->assertSame(1, $batchDomain->completed_chunks);
        $this->assertSame(1, $batchDomain->completed_links);
        $this->assertSame(0, $batchDomain->failed_chunks);
        $this->assertSame(0, $batchDomain->failed_links);
        $this->assertSame(1, $batchDomain->chunk_results['1']['success']);
        $this->assertSame(0, $batchDomain->chunk_results['1']['failed']);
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

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Nothing to retry',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        $this->actingAs($user)
            ->post(route('admin.wp-batches.retry-failed', $batch))
            ->assertRedirect()
            ->assertSessionHas('toast.message', 'No failed domains to retry.')
            ->assertSessionHas('toast.type', 'warning');

        Queue::assertNotPushed(DispatchFailedWpBatchDomainRetries::class);
    }

    public function test_editor_cannot_retry_another_users_failed_domains(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($owner)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Owned batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();

        $this->actingAs($editor)
            ->post(route('admin.wp-batches.retry-failed', $batch))
            ->assertNotFound();
    }

    public function test_json_retry_failed_reopens_domains_and_returns_presented_batch(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'List retry',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batchDomain = WpBatchDomain::query()->where('wp_batch_id', $batch->id)->where('wp_domain_id', $domain->id)->firstOrFail();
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
            ->postJson(route('admin.wp-batches.retry-failed', $batch))
            ->assertOk()
            ->assertJsonPath('type', 'success')
            ->assertJsonPath('message', 'Queued retry for 1 failed domain(s).')
            ->assertJsonPath('batch.status', 'Processing')
            ->assertJsonPath('batch.can_retry_failed', false)
            ->assertJsonPath('batch.retryable_failed_domains', 0);

        $this->assertNull($batch->refresh()->completed_at);
        $this->assertNull($batchDomain->refresh()->completed_at);

        Queue::assertPushed(
            DispatchFailedWpBatchDomainRetries::class,
            fn (DispatchFailedWpBatchDomainRetries $job): bool => $job->batchId === $batch->id
                && $job->domainIds === [$domain->id],
        );
        Queue::assertPushedOn('wp-broadcasts', FlushWpBatchProgressBroadcasts::class);
    }

    public function test_json_retry_failed_is_blocked_while_paused(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
            'processed_count' => 1,
            'failed_count' => 1,
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.wp-batches.retry-failed', $batch))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Resume distribution before retrying failed domains.');
    }

    public function test_json_retry_failed_is_blocked_during_deletion_work(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'started_at' => now(),
            'completed_at' => now(),
            'processed_count' => 1,
            'failed_count' => 1,
        ]);
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();

        $this->actingAs($user)
            ->postJson(route('admin.wp-batches.retry-failed', $batch))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Finish or cancel deletion work before retrying distribution.');
    }

    public function test_show_payload_includes_can_retry_failed_for_hard_failed_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Retry flag',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batchDomain = WpBatchDomain::query()->where('wp_batch_id', $batch->id)->where('wp_domain_id', $domain->id)->firstOrFail();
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
            ->getJson(route('admin.wp-batches.show', $batch))
            ->assertOk()
            ->assertJsonPath('batch.can_retry_failed', true)
            ->assertJsonPath('batch.retryable_failed_domains', 1)
            ->assertJsonPath('batch.status', 'Failed');
    }

    public function test_present_progress_sets_can_retry_failed_false_when_no_failures(): void
    {
        $batch = WpBatch::factory()->create([
            'started_at' => now(),
            'failed_count' => 0,
            'processed_count' => 1,
            'success_count' => 1,
            'total_links' => 1,
            'total_domains' => 1,
        ]);

        $payload = PresentWpBatchProgress::from($batch);

        $this->assertFalse($payload['can_retry_failed']);
    }

    public function test_present_progress_sets_can_retry_failed_false_when_paused(): void
    {
        $batch = WpBatch::factory()->create([
            'started_at' => now(),
            'paused_at' => now(),
            'processed_count' => 2,
            'failed_count' => 2,
        ]);

        $payload = PresentWpBatchProgress::from($batch);

        $this->assertFalse($payload['can_retry_failed']);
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

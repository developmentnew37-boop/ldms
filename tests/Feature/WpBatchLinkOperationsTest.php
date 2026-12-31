<?php

namespace Tests\Feature;

use App\Jobs\RemoveWpBatchLinksFromDomain;
use App\Models\User;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpBatchLinkRemoval;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Models\WpLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WpBatchLinkOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_removal_wave_page_lists_domain_status_and_error(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links_failed'])->save();

        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domain->id,
            'status' => 'failed',
            'attempts' => 3,
            'last_error' => 'Remote host timed out (HTTP 504)',
        ]);

        $this->actingAs($user)
            ->get(route('admin.wp-batches.link-operations', $batch))
            ->assertOk()
            ->assertSee("wave: 'removal'", false)
            ->assertSee($domain->name, false)
            ->assertSee('Remote host timed out (HTTP 504)', false)
            ->assertSee('Site details', false);
    }

    public function test_link_operations_page_has_no_url_update_wave(): void
    {
        [$user, $batch] = $this->completedBatchWithLink();

        $this->actingAs($user)
            ->get(route('admin.wp-batches.link-operations', $batch))
            ->assertOk()
            ->assertDontSee("wave: 'update'", false)
            ->assertDontSee('Update URL', false)
            ->assertDontSee('retry-link-updates', false);
    }

    public function test_empty_state_when_no_active_wave(): void
    {
        [$user, $batch] = $this->completedBatchWithLink();

        $this->actingAs($user)
            ->get(route('admin.wp-batches.link-operations', $batch))
            ->assertOk()
            ->assertSee('No active link remove wave', false);
    }

    public function test_unauthorized_batch_returns_not_found(): void
    {
        [, $batch] = $this->completedBatchWithLink();
        $other = User::factory()->create();

        $this->actingAs($other)
            ->get(route('admin.wp-batches.link-operations', $batch))
            ->assertNotFound();
    }

    public function test_json_rows_respect_status_filter_and_pagination(): void
    {
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();

        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domainA->id,
            'status' => 'failed',
            'attempts' => 2,
            'last_error' => 'boom-a',
        ]);
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domainB->id,
            'status' => 'pending',
            'attempts' => 0,
            'last_error' => null,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.wp-batches.link-operations.rows', [
                'batch' => $batch,
                'status' => 'failed',
                'per_page' => 25,
            ]))
            ->assertOk()
            ->assertJsonPath('wave', 'removal')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.status', 'failed')
            ->assertJsonPath('rows.0.domain_name', $domainA->name)
            ->assertJsonPath('rows.0.last_error', 'boom-a');

        $this->actingAs($user)
            ->getJson(route('admin.wp-batches.link-operations.rows', [
                'batch' => $batch,
                'status' => 'all',
                'per_page' => 25,
            ]))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('rows.0.status', 'failed')
            ->assertJsonPath('rows.1.status', 'pending');
    }

    public function test_retry_from_link_operations_redirects_back(): void
    {
        Queue::fake();
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links_failed'])->save();
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domain->id,
            'status' => 'failed',
            'attempts' => 3,
            'last_error' => 'boom',
        ]);

        $this->actingAs($user)
            ->post(route('admin.wp-batches.retry-link-removals', $batch), [
                'return' => 'link-operations',
                'ops_status' => 'failed',
                'ops_per_page' => 50,
            ])
            ->assertRedirect(route('admin.wp-batches.link-operations', [
                'batch' => $batch,
                'status' => 'failed',
                'per_page' => 50,
            ]));
    }

    public function test_retry_requeues_pending_link_removals(): void
    {
        Queue::fake();
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 0,
            'last_error' => null,
        ]);

        $this->actingAs($user)
            ->post(route('admin.wp-batches.retry-link-removals', $batch), [
                'return' => 'link-operations',
                'ops_status' => 'all',
                'ops_per_page' => 50,
            ])
            ->assertRedirect(route('admin.wp-batches.link-operations', [
                'batch' => $batch,
                'status' => 'all',
                'per_page' => 50,
            ]))
            ->assertSessionHas('toast.type', 'success');

        Queue::assertPushed(RemoveWpBatchLinksFromDomain::class, 1);
        Queue::assertPushed(RemoveWpBatchLinksFromDomain::class, function (RemoveWpBatchLinksFromDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id;
        });
    }

    public function test_analysis_page_links_to_site_details_during_removal(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 0,
        ]);

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', $batch))
            ->assertOk()
            ->assertSee(route('admin.wp-batches.link-operations', $batch), false)
            ->assertSee('View site details', false);
    }

    public function test_force_abandon_marks_site_failed_and_redirects(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 1,
            'last_error' => 'soft',
            'next_attempt_at' => now()->addMinutes(30),
        ]);

        $this->actingAs($user)
            ->post(route('admin.wp-batches.domains.force-abandon-link-operation', [$batch, $domain]), [
                'return' => 'link-operations',
                'ops_status' => 'all',
                'ops_per_page' => 50,
            ])
            ->assertRedirect(route('admin.wp-batches.link-operations', [
                'batch' => $batch,
                'status' => 'all',
                'per_page' => 50,
            ]))
            ->assertSessionHas('toast.type', 'success');

        $row = WpBatchLinkRemoval::query()->where('wp_batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $row->status);
        $this->assertSame('Abandoned by operator.', $row->last_error);
        $this->assertNull($row->next_attempt_at);
        $this->assertSame('removing_links_failed', $batch->fresh()->deletion_status);
    }

    public function test_rows_json_includes_next_attempt_and_abandon_flag(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $next = now()->addMinutes(30)->utc();

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 1,
            'last_error' => 'soft',
            'next_attempt_at' => $next,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.wp-batches.link-operations.rows', $batch))
            ->assertOk()
            ->assertJsonPath('rows.0.can_force_abandon', true)
            ->assertJsonPath('rows.0.next_attempt_at', $next->toIso8601String());
    }

    public function test_link_operations_page_exposes_abandon_action(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domain->id,
            'status' => 'running',
            'attempts' => 1,
        ]);

        $this->actingAs($user)
            ->get(route('admin.wp-batches.link-operations', $batch))
            ->assertOk()
            ->assertSee('domain-force-abandon-action', false)
            ->assertSee('forceAbandonUrlTemplate', false);
    }

    public function test_force_abandon_refuses_already_failed_rows(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links_failed'])->save();
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domain->id,
            'status' => 'failed',
            'attempts' => 3,
            'last_error' => 'Remote host timed out (HTTP 504)',
        ]);

        $this->actingAs($user)
            ->post(route('admin.wp-batches.domains.force-abandon-link-operation', [$batch, $domain]), [
                'return' => 'link-operations',
                'ops_status' => 'all',
                'ops_per_page' => 50,
            ])
            ->assertRedirect(route('admin.wp-batches.link-operations', [
                'batch' => $batch,
                'status' => 'all',
                'per_page' => 50,
            ]))
            ->assertSessionHas('toast.type', 'warning');

        $row = WpBatchLinkRemoval::query()->where('wp_batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $row->status);
        $this->assertSame('Remote host timed out (HTTP 504)', $row->last_error);
    }

    public function test_failed_row_cannot_force_abandon_in_json(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links_failed'])->save();
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domain->id,
            'status' => 'failed',
            'attempts' => 3,
            'last_error' => 'boom',
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.wp-batches.link-operations.rows', $batch))
            ->assertOk()
            ->assertJsonPath('rows.0.can_force_abandon', false);
    }

    /**
     * @return array{0: User, 1: WpBatch, 2: WpDomain, 3: WpLink}
     */
    private function completedBatchWithLink(): array
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Link ops batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batch->forceFill([
            'completed_at' => now(),
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
        ])->save();

        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'completed_links' => 1,
            'failed_links' => 0,
            'completed_at' => now(),
        ]);

        $link = WpLink::query()->where('wp_batch_id', $batch->id)->firstOrFail();

        return [$user, $batch->fresh(), $domain, $link];
    }

    /**
     * @return array{0: User, 1: WpBatch, 2: WpDomain, 3: WpLink, 4: WpDomain}
     */
    private function completedBatchWithTwoDomainsAndLink(): array
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domainA = $this->domainFor($user, $category, $group, [
            'name' => 'site-a.test',
            'api_url' => 'https://site-a.test/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'key-a',
        ]);
        $domainB = $this->domainFor($user, $category, $group, [
            'name' => 'site-b.test',
            'api_url' => 'https://site-b.test/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'key-b',
        ]);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Two site link ops',
            'chunksize' => 100,
            'domain_ids' => [$domainA->id, $domainB->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batch->forceFill([
            'completed_at' => now(),
            'processed_count' => 2,
            'success_count' => 2,
            'failed_count' => 0,
            'total_domains' => 2,
            'total_links' => 1,
        ])->save();

        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'completed_links' => 1,
            'failed_links' => 0,
            'total_links' => 1,
            'completed_at' => now(),
        ]);

        $link = WpLink::query()->where('wp_batch_id', $batch->id)->firstOrFail();

        return [$user, $batch->fresh(), $domainA, $link, $domainB];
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
            'name' => 'aangankrafts.shop',
            'api_url' => 'https://aangankrafts.shop/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'secret-key',
            'wp_category_id' => $category->id,
            'wp_group_id' => $group->id,
            'notes' => null,
            ...$extra,
        ]);
    }
}

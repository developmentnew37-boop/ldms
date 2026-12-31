<?php

namespace Tests\Feature;

use App\Jobs\RemoveBatchLinksFromDomain;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\BatchLinkRemoval;
use App\Models\BatchLinkUpdate;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\Link;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BatchLinkOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_removal_wave_page_lists_domain_status_and_error(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links_failed'])->save();

        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'failed',
            'attempts' => 3,
            'last_error' => 'Remote host timed out (HTTP 504)',
        ]);

        $this->actingAs($user)
            ->get(route('admin.batches.link-operations', $batch))
            ->assertOk()
            ->assertSee("wave: 'removal'", false)
            ->assertSee($domain->name, false)
            ->assertSee('Remote host timed out (HTTP 504)', false)
            ->assertSee('Site details', false);
    }

    public function test_update_wave_page_lists_batch_link_update_rows(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $fromUrl = (string) $link->link;
        $toUrl = 'https://example.test/updated';

        $batch->forceFill(['deletion_status' => 'updating_links'])->save();

        BatchLinkUpdate::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'from_url' => $fromUrl,
            'to_url' => $toUrl,
            'status' => 'running',
            'attempts' => 1,
            'last_error' => null,
        ]);

        $this->actingAs($user)
            ->get(route('admin.batches.link-operations', $batch))
            ->assertOk()
            ->assertSee("wave: 'update'", false)
            ->assertSee($domain->name, false)
            ->assertSee('Site details', false);

        $this->actingAs($user)
            ->getJson(route('admin.batches.link-operations.rows', $batch))
            ->assertOk()
            ->assertJsonPath('wave', 'update')
            ->assertJsonPath('rows.0.url', $fromUrl)
            ->assertJsonPath('rows.0.to_url', $toUrl)
            ->assertJsonPath('rows.0.status', 'running');
    }

    public function test_empty_state_when_no_active_wave(): void
    {
        [$user, $batch] = $this->completedBatchWithLink();

        $this->actingAs($user)
            ->get(route('admin.batches.link-operations', $batch))
            ->assertOk()
            ->assertSee('No active link remove or URL update wave', false);
    }

    public function test_unauthorized_batch_returns_not_found(): void
    {
        [, $batch] = $this->completedBatchWithLink();
        $other = User::factory()->create();

        $this->actingAs($other)
            ->get(route('admin.batches.link-operations', $batch))
            ->assertNotFound();
    }

    public function test_json_rows_respect_status_filter_and_pagination(): void
    {
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();

        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domainA->id,
            'status' => 'failed',
            'attempts' => 2,
            'last_error' => 'boom-a',
        ]);
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domainB->id,
            'status' => 'pending',
            'attempts' => 0,
            'last_error' => null,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.batches.link-operations.rows', [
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
            ->getJson(route('admin.batches.link-operations.rows', [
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
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'failed',
            'attempts' => 3,
            'last_error' => 'boom',
        ]);

        $this->actingAs($user)
            ->post(route('admin.batches.retry-link-removals', $batch), [
                'return' => 'link-operations',
                'ops_status' => 'failed',
                'ops_per_page' => 50,
            ])
            ->assertRedirect(route('admin.batches.link-operations', [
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
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 0,
            'last_error' => null,
        ]);

        $this->actingAs($user)
            ->post(route('admin.batches.retry-link-removals', $batch), [
                'return' => 'link-operations',
                'ops_status' => 'all',
                'ops_per_page' => 50,
            ])
            ->assertRedirect(route('admin.batches.link-operations', [
                'batch' => $batch,
                'status' => 'all',
                'per_page' => 50,
            ]))
            ->assertSessionHas('toast.type', 'success');

        Queue::assertPushed(RemoveBatchLinksFromDomain::class, 1);
        Queue::assertPushed(RemoveBatchLinksFromDomain::class, function (RemoveBatchLinksFromDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id;
        });
    }

    public function test_analysis_page_links_to_site_details_during_removal(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 0,
        ]);

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', $batch))
            ->assertOk()
            ->assertSee(route('admin.batches.link-operations', $batch), false)
            ->assertSee('View site details', false);
    }

    public function test_force_abandon_marks_site_failed_and_redirects(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 1,
            'last_error' => 'soft',
            'next_attempt_at' => now()->addMinutes(30),
        ]);

        $this->actingAs($user)
            ->post(route('admin.batches.domains.force-abandon-link-operation', [$batch, $domain]), [
                'return' => 'link-operations',
                'ops_status' => 'all',
                'ops_per_page' => 50,
            ])
            ->assertRedirect(route('admin.batches.link-operations', [
                'batch' => $batch,
                'status' => 'all',
                'per_page' => 50,
            ]))
            ->assertSessionHas('toast.type', 'success');

        $row = BatchLinkRemoval::query()->where('batch_id', $batch->id)->firstOrFail();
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
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 1,
            'last_error' => 'soft',
            'next_attempt_at' => $next,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.batches.link-operations.rows', $batch))
            ->assertOk()
            ->assertJsonPath('rows.0.can_force_abandon', true)
            ->assertJsonPath('rows.0.next_attempt_at', $next->toIso8601String());
    }

    public function test_link_operations_page_exposes_abandon_action(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'running',
            'attempts' => 1,
        ]);

        $this->actingAs($user)
            ->get(route('admin.batches.link-operations', $batch))
            ->assertOk()
            ->assertSee('domain-force-abandon-action', false)
            ->assertSee('forceAbandonUrlTemplate', false);
    }

    public function test_force_abandon_refuses_already_failed_rows(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links_failed'])->save();
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'failed',
            'attempts' => 3,
            'last_error' => 'Remote host timed out (HTTP 504)',
        ]);

        $this->actingAs($user)
            ->post(route('admin.batches.domains.force-abandon-link-operation', [$batch, $domain]), [
                'return' => 'link-operations',
                'ops_status' => 'all',
                'ops_per_page' => 50,
            ])
            ->assertRedirect(route('admin.batches.link-operations', [
                'batch' => $batch,
                'status' => 'all',
                'per_page' => 50,
            ]))
            ->assertSessionHas('toast.type', 'warning');

        $row = BatchLinkRemoval::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $row->status);
        $this->assertSame('Remote host timed out (HTTP 504)', $row->last_error);
    }

    public function test_failed_row_cannot_force_abandon_in_json(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'removing_links_failed'])->save();
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'failed',
            'attempts' => 3,
            'last_error' => 'boom',
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.batches.link-operations.rows', $batch))
            ->assertOk()
            ->assertJsonPath('rows.0.can_force_abandon', false);
    }

    /**
     * @return array{0: User, 1: Batch, 2: Domain, 3: Link}
     */
    private function completedBatchWithLink(): array
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Link ops batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $batch->forceFill([
            'completed_at' => now(),
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
        ])->save();

        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'completed_links' => 1,
            'failed_links' => 0,
            'completed_at' => now(),
        ]);

        $link = Link::query()->where('batch_id', $batch->id)->firstOrFail();

        return [$user, $batch->fresh(), $domain, $link];
    }

    /**
     * @return array{0: User, 1: Batch, 2: Domain, 3: Link, 4: Domain}
     */
    private function completedBatchWithTwoDomainsAndLink(): array
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domainA = $this->domainFor($user, $category, $group, [
            'name' => 'site-a.test',
            'api_url' => 'https://site-a.test/api/status',
            'api_key' => 'key-a',
        ]);
        $domainB = $this->domainFor($user, $category, $group, [
            'name' => 'site-b.test',
            'api_url' => 'https://site-b.test/api/status',
            'api_key' => 'key-b',
        ]);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Two site link ops',
            'chunksize' => 100,
            'domain_ids' => [$domainA->id, $domainB->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $batch->forceFill([
            'completed_at' => now(),
            'processed_count' => 2,
            'success_count' => 2,
            'failed_count' => 0,
            'total_domains' => 2,
            'total_links' => 1,
        ])->save();

        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'completed_links' => 1,
            'failed_links' => 0,
            'total_links' => 1,
            'completed_at' => now(),
        ]);

        $link = Link::query()->where('batch_id', $batch->id)->firstOrFail();

        return [$user, $batch->fresh(), $domainA, $link, $domainB];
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

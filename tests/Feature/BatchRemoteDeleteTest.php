<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\ContinueDeleteBatchFromDomain;
use App\Jobs\DeleteBatchFromDomain;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\BatchLinkRemoval;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\Link;
use App\Models\User;
use App\Services\DeleteRemoteBatchLinks;
use App\Services\SyncBatchDeletionWave;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BatchRemoteDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_delete_requires_mode_and_cascades(): void
    {
        [$user, $batch] = $this->completedBatch();

        $this->actingAs($user)
            ->deleteJson(route('admin.batches.destroy', $batch))
            ->assertUnprocessable();

        $this->actingAs($user)
            ->deleteJson(route('admin.batches.destroy', $batch), ['mode' => 'local'])
            ->assertOk()
            ->assertJsonPath('message', 'Batch deleted.');

        $this->assertDatabaseCount('batches', 0);
        $this->assertDatabaseCount('batch_domains', 0);
        $this->assertDatabaseCount('links', 0);
    }

    public function test_remote_delete_refuses_incomplete_batch(): void
    {
        [$user, $batch] = $this->completedBatch();
        $batch->forceFill(['completed_at' => null])->save();

        $this->actingAs($user)
            ->deleteJson(route('admin.batches.destroy', $batch), ['mode' => 'remote'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Wait for distribution to finish before deleting from remote sites.');

        $this->assertModelExists($batch);
    }

    public function test_remote_delete_dispatches_jobs_and_keeps_batch(): void
    {
        Queue::fake();
        [$user, $batch, $domain] = $this->completedBatch();

        $this->actingAs($user)
            ->deleteJson(route('admin.batches.destroy', $batch), ['mode' => 'remote'])
            ->assertOk()
            ->assertJsonPath('message', 'Remote deletion started.')
            ->assertJsonPath('batch.deletion_status', 'deleting_remote')
            ->assertJsonPath('batch.remote_delete.domains_total', 1);

        $this->assertDatabaseHas('batches', [
            'id' => $batch->id,
            'deletion_status' => 'deleting_remote',
        ]);

        Queue::assertPushed(DeleteBatchFromDomain::class, function (DeleteBatchFromDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id
                && $job->queue === 'batch-deletion';
        });
    }

    public function test_remote_delete_job_marks_success_and_deletes_batch_when_all_done(): void
    {
        [$user, $batch, $domain] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_deleted_count' => 0,
            'remote_delete_attempts' => 0,
        ]);

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-batch-id' => Http::response([
                'status' => true,
                'message' => '1 link(s) deleted successfully.',
                'deleted_count' => 1,
                'batch_id' => $batch->id,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new DeleteBatchFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        Http::assertSent(function ($request) use ($batch): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://aangankrafts.shop/api/hidden-links/by-batch-id'
                && $request['batch_id'] === $batch->id
                && $request->hasHeader('Authorization', 'Bearer secret-key');
        });

        $this->assertDatabaseCount('batches', 0);
        $this->assertDatabaseCount('batch_domains', 0);
    }

    public function test_remote_delete_job_is_idempotent_when_deleted_count_is_zero(): void
    {
        [$user, $batch, $domain] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_deleted_count' => 0,
            'remote_delete_attempts' => 0,
        ]);

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-batch-id' => Http::response([
                'status' => true,
                'deleted_count' => 0,
                'batch_id' => $batch->id,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new DeleteBatchFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        $this->assertDatabaseCount('batches', 0);
    }

    public function test_cancel_remote_delete_clears_status_and_jobs_noop(): void
    {
        [$user, $batch, $domain] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.batches.cancel-remote-delete', $batch))
            ->assertOk()
            ->assertJsonPath('message', 'Remote deletion cancelled.')
            ->assertJsonPath('batch.deletion_status', null);

        Http::fake();
        $this->bindPublicHostResolver();

        (new DeleteBatchFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        Http::assertNothingSent();
        $this->assertModelExists($batch->fresh());
    }

    public function test_permanent_remote_failure_sets_remote_failed(): void
    {
        config(['batch_deletion.max_send_attempts' => 1]);

        [$user, $batch, $domain] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 0,
        ]);

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-batch-id' => Http::response([
                'status' => false,
            ], 401),
        ]);
        $this->bindPublicHostResolver();

        (new DeleteBatchFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        $this->assertDatabaseHas('batches', [
            'id' => $batch->id,
            'deletion_status' => 'remote_failed',
        ]);
        $this->assertDatabaseHas('batch_domains', [
            'batch_id' => $batch->id,
            'remote_delete_status' => 'failed',
        ]);
    }

    public function test_retry_remote_delete_requeues_failed_domains(): void
    {
        Queue::fake();
        [$user, $batch, $domain] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'remote_failed'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_error' => 'Invalid API key.',
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.batches.retry-remote-delete', $batch))
            ->assertOk()
            ->assertJsonPath('batch.deletion_status', 'deleting_remote');

        Queue::assertPushed(DeleteBatchFromDomain::class, function (DeleteBatchFromDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id
                && $job->queue === 'batch-deletion';
        });
    }

    public function test_zero_completed_links_skips_http_and_can_finish_immediately(): void
    {
        [$user, $batch] = $this->completedBatch(completedLinks: 0);
        Queue::fake();

        $this->actingAs($user)
            ->deleteJson(route('admin.batches.destroy', $batch), ['mode' => 'remote'])
            ->assertOk()
            ->assertJsonPath('message', 'Batch deleted.');

        Queue::assertNotPushed(DeleteBatchFromDomain::class);
        $this->assertDatabaseCount('batches', 0);
    }

    public function test_show_presents_hybrid_remaining_for_active_remote_delete(): void
    {
        [$user, $batch] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 5,
            'remote_deleted_count' => 2,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.batches.show', $batch))
            ->assertOk()
            ->assertJsonPath('batch.remote_delete.remaining_sum', 3)
            ->assertJsonPath('batch.remote_delete.domains.0.remaining', 3);

        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'succeeded',
            'remote_deleted_count' => 2,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.batches.show', $batch))
            ->assertOk()
            ->assertJsonPath('batch.remote_delete.domains.0.remaining', 0);
    }

    public function test_soft_retry_sets_next_attempt_at_and_schedules_continue(): void
    {
        $this->freezeTime();
        config(['batch_deletion.soft_transient_backoff' => [60, 120, 300, 600]]);

        [$user, $batch, $domain] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_deleted_count' => 0,
            'remote_delete_attempts' => 0,
            'next_attempt_at' => null,
        ]);

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-batch-id' => Http::response(['message' => 'Busy'], 508),
        ]);
        $this->bindPublicHostResolver();
        Queue::fake();

        (new DeleteBatchFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('pending', $batchDomain->remote_delete_status);
        $this->assertSame(1, $batchDomain->remote_delete_attempts);
        $this->assertNotNull($batchDomain->next_attempt_at);
        $this->assertEqualsWithDelta(
            now()->addSeconds(60)->getTimestamp(),
            $batchDomain->next_attempt_at->getTimestamp(),
            1,
        );

        Queue::assertPushed(ContinueDeleteBatchFromDomain::class, function (ContinueDeleteBatchFromDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id
                && $job->delay !== null
                && $job->delay->getTimestamp() >= now()->addSeconds(55)->getTimestamp();
        });
        $this->assertInstanceOf(ShouldBeUnique::class, new DeleteBatchFromDomain((int) $batch->id, (int) $domain->id));
        $this->assertNotInstanceOf(ShouldBeUnique::class, new ContinueDeleteBatchFromDomain((int) $batch->id, (int) $domain->id));
    }

    public function test_422_is_permanent_for_by_batch_id_wipe(): void
    {
        [$user, $batch, $domain] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 0,
        ]);

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-batch-id' => Http::response(['message' => 'Unprocessable'], 422),
        ]);
        $this->bindPublicHostResolver();
        Queue::fake();

        (new DeleteBatchFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $batchDomain->remote_delete_status);
        $this->assertSame('remote_failed', $batch->fresh()->deletion_status);
        Queue::assertNotPushed(ContinueDeleteBatchFromDomain::class);
    }

    public function test_link_removal_summary_includes_earliest_next_attempt_at(): void
    {
        [$user, $batch, $domain] = $this->completedBatch();
        $link = Link::query()->where('batch_id', $batch->id)->firstOrFail();
        $next = now()->addMinutes(12)->utc();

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
            ->getJson(route('admin.batches.show', $batch))
            ->assertOk()
            ->assertJsonPath('batch.link_removal.next_attempt_at', $next->toIso8601String());
    }

    public function test_analysis_shows_remote_delete_status_and_filter(): void
    {
        $this->freezeTime();
        [$user, $batch, $domain] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_deleted_count' => 0,
            'remote_delete_attempts' => 1,
            'remote_delete_error' => 'The remote host is under resource pressure. (HTTP 508)',
            'next_attempt_at' => now()->addMinutes(5),
        ]);

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', $batch))
            ->assertOk()
            ->assertSeeText('Deleting links')
            ->assertSeeText('Remote wiped: 0')
            ->assertSeeText('The remote host is under resource pressure. (HTTP 508)')
            ->assertSeeText('Next attempt in 5 minutes')
            ->assertSeeText('Remote wipe')
            ->assertSee('x-show="!hasActiveDeletionWork && !isPaused"', false);

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', ['batch' => $batch, 'status' => 'deleting_links']))
            ->assertOk()
            ->assertSeeText($domain->name);

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', ['batch' => $batch, 'status' => 'links_deleted']))
            ->assertOk()
            ->assertSeeText('No domains match these filters.');
    }

    public function test_analysis_shows_links_deleted_badge(): void
    {
        [$user, $batch, $domain] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'succeeded',
            'remote_delete_expected' => 1,
            'remote_deleted_count' => 1,
            'remote_deleted_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', ['batch' => $batch, 'status' => 'links_deleted']))
            ->assertOk()
            ->assertSeeText('Links deleted')
            ->assertSeeText('Remote wiped: 1')
            ->assertSeeText($domain->name);
    }

    public function test_analysis_per_domain_retry_remote_delete(): void
    {
        Queue::fake();
        [$user, $batch, $domain] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'remote_failed'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_error' => 'Invalid API key.',
            'remote_delete_attempts' => 3,
            'next_attempt_at' => null,
        ]);

        $this->actingAs($user)
            ->from(route('admin.batches.analysis', $batch))
            ->post(route('admin.batches.domains.retry-remote-delete', [$batch, $domain]), [
                'q' => '',
                'status' => 'delete_failed',
                'per_page' => 25,
            ])
            ->assertRedirect(route('admin.batches.analysis', [
                'batch' => $batch,
                'q' => '',
                'status' => 'delete_failed',
                'per_page' => 25,
                'links_q' => '',
                'links_per_page' => 25,
                'tab' => 'domains',
            ]))
            ->assertSessionHas('toast.message', 'Queued remote delete retry for '.$domain->name.'.');

        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('pending', $batchDomain->remote_delete_status);
        $this->assertSame(0, (int) $batchDomain->remote_delete_attempts);
        $this->assertNull($batchDomain->remote_delete_error);
        $this->assertNull($batchDomain->next_attempt_at);
        $this->assertSame('deleting_remote', $batch->fresh()->deletion_status);

        Queue::assertPushed(DeleteBatchFromDomain::class, function (DeleteBatchFromDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id
                && $job->queue === 'batch-deletion';
        });
    }

    public function test_force_abandon_marks_failed_domain_succeeded_and_deletes_batch_when_last(): void
    {
        [$user, $batch, $domain] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'remote_failed'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 5,
            'remote_delete_error' => 'The domain name could not be resolved.',
        ]);

        $this->actingAs($user)
            ->post(route('admin.batches.domains.force-abandon-remote-delete', [$batch, $domain]))
            ->assertRedirect(route('admin.batches.index'))
            ->assertSessionHas('toast.type', 'success');

        $this->assertDatabaseCount('batches', 0);
    }

    public function test_force_abandon_remote_wipe_keeps_batch_when_other_domains_incomplete(): void
    {
        [$user, $batch, $domainA, $domainB] = $this->completedBatchWithTwoDomainsForWipe();
        $batch->forceFill(['deletion_status' => 'remote_failed'])->save();

        BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domainA->id)
            ->update([
                'remote_delete_status' => 'failed',
                'remote_delete_expected' => 1,
                'remote_delete_attempts' => 5,
            ]);
        BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domainB->id)
            ->update([
                'remote_delete_status' => 'pending',
                'remote_delete_expected' => 1,
                'remote_delete_attempts' => 1,
            ]);

        $this->actingAs($user)
            ->post(route('admin.batches.domains.force-abandon-remote-delete', [$batch, $domainA]))
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertDatabaseHas('batch_domains', [
            'batch_id' => $batch->id,
            'domain_id' => $domainA->id,
            'remote_delete_status' => 'succeeded',
        ]);
        $this->assertDatabaseHas('batches', [
            'id' => $batch->id,
            'deletion_status' => 'deleting_remote',
        ]);
    }

    public function test_analysis_per_domain_retry_allows_pending_with_attempts(): void
    {
        Queue::fake();
        [$user, $batch, $domain] = $this->completedBatch();
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 2,
            'remote_delete_error' => 'Temporary remote delete failure.',
            'next_attempt_at' => now()->addMinutes(10),
        ]);

        $this->actingAs($user)
            ->post(route('admin.batches.domains.retry-remote-delete', [$batch, $domain]), [
                'q' => '',
                'status' => 'all',
                'per_page' => 25,
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('pending', $batchDomain->remote_delete_status);
        $this->assertNull($batchDomain->next_attempt_at);
        Queue::assertPushed(DeleteBatchFromDomain::class);
    }

    /**
     * @return array{0: User, 1: Batch, 2: Domain, 3: Domain}
     */
    private function completedBatchWithTwoDomainsForWipe(): array
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domainA = $this->domainFor($user, $category, $group, [
            'name' => 'wipe-a.test',
            'api_url' => 'https://wipe-a.test/api/status',
            'api_key' => 'key-a',
        ]);
        $domainB = $this->domainFor($user, $category, $group, [
            'name' => 'wipe-b.test',
            'api_url' => 'https://wipe-b.test/api/status',
            'api_key' => 'key-b',
        ]);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Two domain wipe batch',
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
        ])->save();

        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'completed_links' => 1,
            'failed_links' => 0,
            'completed_at' => now(),
        ]);

        return [$user, $batch->fresh(), $domainA, $domainB];
    }

    /**
     * @return array{0: User, 1: Batch, 2: Domain}
     */
    private function completedBatch(int $completedLinks = 1): array
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Remote delete batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $batch->forceFill([
            'completed_at' => now(),
            'processed_count' => 1,
            'success_count' => $completedLinks > 0 ? 1 : 0,
            'failed_count' => $completedLinks > 0 ? 0 : 1,
        ])->save();

        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'completed_links' => $completedLinks,
            'failed_links' => $completedLinks > 0 ? 0 : 1,
            'completed_at' => now(),
        ]);

        return [$user, $batch->fresh(), $domain];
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

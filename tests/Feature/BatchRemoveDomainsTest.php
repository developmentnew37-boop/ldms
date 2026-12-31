<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\ContinueRemoveBatchDomain;
use App\Jobs\RemoveBatchDomain;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Services\DeleteRemoteBatchLinks;
use App\Services\SyncBatchDeletionWave;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BatchRemoveDomainsTest extends TestCase
{
    use RefreshDatabase;

    public function test_remove_domains_allows_incomplete_batch_and_stops_distribution(): void
    {
        Queue::fake();
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['completed_at' => null])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'completed_at' => null,
            'completed_links' => 0,
            'failed_links' => 0,
            'completed_chunks' => 0,
            'failed_chunks' => 0,
            'chunk_results' => null,
            'failed_links_chunks_data' => null,
            'next_attempt_at' => now()->addMinutes(10),
            'last_error' => 'waiting for retry',
        ]);

        $this->actingAs($user)
            ->from(route('admin.batches.analysis', $batch))
            ->post(route('admin.batches.remove-domains', $batch), [
                'domain_ids' => [$domain->id],
                'removal_mode' => 'wipe',
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $batchDomain = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domain->id)
            ->firstOrFail();

        $this->assertNotNull($batchDomain->completed_at);
        $this->assertNull($batchDomain->next_attempt_at);
        $this->assertSame('removing_domains', $batch->fresh()->deletion_status);
        Queue::assertPushed(RemoveBatchDomain::class);
    }

    public function test_remove_domains_local_mode_detaches_without_wipe_job(): void
    {
        Queue::fake();
        [$user, $batch, $keepDomain, $removeDomain] = $this->completedBatchWithTwoDomains();
        $batch->forceFill(['completed_at' => null])->save();
        BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $keepDomain->id)
            ->update([
                'completed_at' => null,
                'completed_links' => 0,
                'failed_links' => 0,
                'completed_chunks' => 0,
                'failed_chunks' => 0,
                'chunk_results' => null,
                'failed_links_chunks_data' => null,
                'next_attempt_at' => now()->addMinutes(5),
            ]);
        BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $removeDomain->id)
            ->update([
                'completed_links' => 1,
                'failed_links' => 0,
                'completed_at' => now(),
            ]);

        $this->actingAs($user)
            ->from(route('admin.batches.analysis', $batch))
            ->post(route('admin.batches.remove-domains', $batch), [
                'domain_ids' => [$removeDomain->id],
                'removal_mode' => 'local',
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertNull($batch->fresh()->deletion_status);
        $this->assertDatabaseMissing('batch_domains', [
            'batch_id' => $batch->id,
            'domain_id' => $removeDomain->id,
        ]);
        $this->assertDatabaseHas('batch_domains', [
            'batch_id' => $batch->id,
            'domain_id' => $keepDomain->id,
        ]);
        $this->assertDatabaseHas('batches', [
            'id' => $batch->id,
            'total_domains' => 1,
        ]);
        Queue::assertNotPushed(RemoveBatchDomain::class);
    }

    public function test_remove_domains_refuses_when_deletion_work_active(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();

        $this->actingAs($user)
            ->from(route('admin.batches.analysis', $batch))
            ->post(route('admin.batches.remove-domains', $batch), [
                'domain_ids' => [$domain->id],
                'removal_mode' => 'local',
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'warning');

        $this->assertDatabaseHas('batch_domains', [
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
        ]);
    }

    public function test_remove_domains_dispatches_jobs_on_batch_deletion_queue(): void
    {
        Queue::fake();
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);

        $this->actingAs($user)
            ->from(route('admin.batches.analysis', $batch))
            ->post(route('admin.batches.remove-domains', $batch), [
                'domain_ids' => [$domain->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertSame('removing_domains', $batch->fresh()->deletion_status);

        Queue::assertPushed(RemoveBatchDomain::class, function (RemoveBatchDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id
                && $job->queue === 'batch-deletion';
        });
    }

    public function test_analysis_shows_bulk_remove_and_per_row_trash_when_allowed(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', ['batch' => $batch, 'tab' => 'domains']))
            ->assertOk()
            ->assertSeeText('Remove from batch')
            ->assertSeeText('Detach only (site dead)')
            ->assertSeeText('Actions')
            ->assertSee('removeSingleDomain('.(int) $domain->id, false)
            ->assertSee('domain-delete-action', false);
    }

    public function test_analysis_shows_remove_controls_on_incomplete_batch(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['completed_at' => null])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update(['completed_at' => null]);

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', ['batch' => $batch, 'tab' => 'domains']))
            ->assertOk()
            ->assertSeeText('Remove from batch')
            ->assertSee('removeSingleDomain('.(int) $domain->id, false);
    }

    public function test_remove_domain_job_detaches_domain_and_keeps_batch_when_others_remain(): void
    {
        [$user, $batch, $keepDomain, $removeDomain] = $this->completedBatchWithTwoDomains();

        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $removeDomain->id)
            ->update([
                'remote_delete_status' => 'pending',
                'remote_delete_expected' => 1,
                'remote_delete_attempts' => 0,
            ]);

        Http::fake([
            'https://remove-me.test/api/hidden-links/by-batch-id' => Http::response([
                'status' => true,
                'deleted_count' => 1,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveBatchDomain((int) $batch->id, (int) $removeDomain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://remove-me.test/api/hidden-links/by-batch-id'
            && $request['batch_id'] === $batch->id);

        $this->assertDatabaseMissing('batch_domains', [
            'batch_id' => $batch->id,
            'domain_id' => $removeDomain->id,
        ]);
        $this->assertDatabaseHas('batch_domains', [
            'batch_id' => $batch->id,
            'domain_id' => $keepDomain->id,
        ]);
        $this->assertDatabaseHas('batches', [
            'id' => $batch->id,
            'total_domains' => 1,
            'deletion_status' => null,
        ]);
        $this->assertDatabaseCount('links', 1);
    }

    public function test_remove_last_domain_deletes_batch(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);

        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 0,
        ]);

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-batch-id' => Http::response([
                'status' => true,
                'deleted_count' => 1,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveBatchDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        $this->assertDatabaseCount('batches', 0);
        $this->assertDatabaseCount('batch_domains', 0);
        $this->assertDatabaseCount('links', 0);
    }

    public function test_remove_domain_with_zero_expected_links_detaches_without_http(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1, 0);

        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 0,
            'completed_links' => 0,
            'remote_delete_attempts' => 0,
        ]);

        Http::fake();
        $this->bindPublicHostResolver();

        (new RemoveBatchDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        Http::assertNothingSent();
        $this->assertDatabaseCount('batches', 0);
    }

    public function test_remove_domain_permanent_failure_keeps_failed_status(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);

        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 0,
        ]);

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-batch-id' => Http::response(['message' => 'Unauthorized'], 401),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveBatchDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $batchDomain->remote_delete_status);
        $this->assertSame('removing_domains_failed', $batch->fresh()->deletion_status);
        $this->assertModelExists($batch);
    }

    public function test_remove_domain_soft_failure_schedules_continue(): void
    {
        $this->freezeTime();
        config(['batch_deletion.soft_transient_backoff' => [60, 120, 300, 600]]);

        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);

        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 0,
            'next_attempt_at' => null,
        ]);

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-batch-id' => Http::response(['message' => 'Busy'], 508),
        ]);
        $this->bindPublicHostResolver();
        Queue::fake();

        (new RemoveBatchDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('pending', $batchDomain->remote_delete_status);
        $this->assertSame(1, $batchDomain->remote_delete_attempts);
        $this->assertNotNull($batchDomain->next_attempt_at);

        Queue::assertPushed(ContinueRemoveBatchDomain::class, function (ContinueRemoveBatchDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id;
        });
        $this->assertInstanceOf(ShouldBeUnique::class, new RemoveBatchDomain((int) $batch->id, (int) $domain->id));
        $this->assertNotInstanceOf(ShouldBeUnique::class, new ContinueRemoveBatchDomain((int) $batch->id, (int) $domain->id));
    }

    public function test_cancel_domain_removal_clears_in_flight_rows(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_delete_error' => 'waiting',
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.batches.cancel-remote-delete', $batch))
            ->assertOk()
            ->assertJsonPath('message', 'Domain removal cancelled.');

        $this->assertNull($batch->fresh()->deletion_status);
        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertNull($batchDomain->remote_delete_status);
        $this->assertNull($batchDomain->remote_delete_error);
    }

    public function test_job_noops_after_cancel(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => null])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
        ]);

        Http::fake();
        $this->bindPublicHostResolver();

        (new RemoveBatchDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        Http::assertNothingSent();
        $this->assertDatabaseHas('batch_domains', [
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
        ]);
    }

    public function test_retry_domain_removal_resets_attempts_when_exhausted(): void
    {
        Queue::fake();
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains_failed'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 5,
            'remote_delete_error' => 'Remote delete attempts exhausted.',
        ]);

        $this->actingAs($user)
            ->post(route('admin.batches.domains.retry-remote-delete', [$batch, $domain]), [
                'q' => '',
                'status' => 'delete_failed',
                'per_page' => 25,
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('pending', $batchDomain->remote_delete_status);
        $this->assertSame(0, (int) $batchDomain->remote_delete_attempts);
        $this->assertSame('removing_domains', $batch->fresh()->deletion_status);
        Queue::assertPushed(RemoveBatchDomain::class);
    }

    public function test_force_abandon_detaches_failed_domain_during_removal_wave(): void
    {
        [$user, $batch, $keepDomain, $removeDomain] = $this->completedBatchWithTwoDomains();
        $batch->forceFill(['deletion_status' => 'removing_domains_failed'])->save();

        BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $keepDomain->id)
            ->update([
                'remote_delete_status' => null,
            ]);
        BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $removeDomain->id)
            ->update([
                'remote_delete_status' => 'failed',
                'remote_delete_expected' => 1,
                'remote_delete_attempts' => 5,
                'remote_delete_error' => 'The domain name could not be resolved.',
            ]);

        $this->actingAs($user)
            ->from(route('admin.batches.analysis', ['batch' => $batch, 'tab' => 'domains']))
            ->post(route('admin.batches.domains.force-abandon-remote-delete', [$batch, $removeDomain]), [
                'q' => '',
                'status' => 'delete_failed',
                'per_page' => 25,
                'tab' => 'domains',
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertDatabaseMissing('batch_domains', [
            'batch_id' => $batch->id,
            'domain_id' => $removeDomain->id,
        ]);
        $this->assertDatabaseHas('batch_domains', [
            'batch_id' => $batch->id,
            'domain_id' => $keepDomain->id,
        ]);
        $this->assertDatabaseHas('batches', [
            'id' => $batch->id,
            'total_domains' => 1,
            'deletion_status' => null,
        ]);
    }

    public function test_force_abandon_last_failed_domain_deletes_batch(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains_failed'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 5,
        ]);

        $this->actingAs($user)
            ->post(route('admin.batches.domains.force-abandon-remote-delete', [$batch, $domain]))
            ->assertRedirect(route('admin.batches.index'))
            ->assertSessionHas('toast.type', 'success');

        $this->assertDatabaseCount('batches', 0);
    }

    public function test_force_abandon_refuses_when_not_failed(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_attempts' => 1,
        ]);

        $this->actingAs($user)
            ->post(route('admin.batches.domains.force-abandon-remote-delete', [$batch, $domain]))
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'warning');

        $this->assertDatabaseHas('batch_domains', [
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
            'remote_delete_status' => 'pending',
        ]);
    }

    public function test_job_noops_after_force_abandon_detach(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains_failed'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 5,
        ]);

        $this->actingAs($user)
            ->post(route('admin.batches.domains.force-abandon-remote-delete', [$batch, $domain]))
            ->assertRedirect(route('admin.batches.index'));

        Http::fake();
        $this->bindPublicHostResolver();

        (new RemoveBatchDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinks::class), app(SyncBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        Http::assertNothingSent();
    }

    public function test_analysis_shows_force_abandon_for_failed_domain(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains_failed'])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 5,
            'remote_delete_error' => 'The domain name could not be resolved.',
        ]);

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', ['batch' => $batch, 'tab' => 'domains', 'status' => 'delete_failed']))
            ->assertOk()
            ->assertDontSeeText('No more retries')
            ->assertSee('domain-force-abandon-action', false)
            ->assertSee('Abandon wipe for '.$domain->name, false);
    }

    /**
     * @return array{0: User, 1: Batch, 2: Domain}
     */
    private function completedBatchWithDomains(int $domainCount = 1, int $completedLinks = 1): array
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Remove domains batch',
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
            'total_domains' => $domainCount,
        ])->save();

        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'completed_links' => $completedLinks,
            'failed_links' => $completedLinks > 0 ? 0 : 1,
            'completed_at' => now(),
        ]);

        return [$user, $batch->fresh(), $domain];
    }

    /**
     * @return array{0: User, 1: Batch, 2: Domain, 3: Domain}
     */
    private function completedBatchWithTwoDomains(): array
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $keepDomain = $this->domainFor($user, $category, $group, [
            'name' => 'keep-me.test',
            'api_url' => 'https://keep-me.test/api/status',
        ]);
        $removeDomain = $this->domainFor($user, $category, $group, [
            'name' => 'remove-me.test',
            'api_url' => 'https://remove-me.test/api/status',
            'api_key' => 'remove-key',
        ]);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Two domain batch',
            'chunksize' => 100,
            'domain_ids' => [$keepDomain->id, $removeDomain->id],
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

        return [$user, $batch->fresh(), $keepDomain, $removeDomain];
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

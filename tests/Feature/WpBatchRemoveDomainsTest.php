<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\ContinueRemoveWpBatchDomain;
use App\Jobs\RemoveWpBatchDomain;
use App\Models\User;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Services\DeleteRemoteWpBatchLinks;
use App\Services\SyncWpBatchDeletionWave;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WpBatchRemoveDomainsTest extends TestCase
{
    use RefreshDatabase;

    public function test_remove_domains_allows_incomplete_batch_and_stops_distribution(): void
    {
        Queue::fake();
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['completed_at' => null])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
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
            ->from(route('admin.wp-batches.analysis', $batch))
            ->post(route('admin.wp-batches.remove-domains', $batch), [
                'domain_ids' => [$domain->id],
                'removal_mode' => 'wipe',
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $batchDomain = WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $domain->id)
            ->firstOrFail();

        $this->assertNotNull($batchDomain->completed_at);
        $this->assertNull($batchDomain->next_attempt_at);
        $this->assertSame('removing_domains', $batch->fresh()->deletion_status);
        Queue::assertPushed(RemoveWpBatchDomain::class);
    }

    public function test_remove_domains_local_mode_detaches_without_wipe_job(): void
    {
        Queue::fake();
        [$user, $batch, $keepDomain, $removeDomain] = $this->completedBatchWithTwoDomains();
        $batch->forceFill(['completed_at' => null])->save();
        WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $keepDomain->id)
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
        WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $removeDomain->id)
            ->update([
                'completed_links' => 1,
                'failed_links' => 0,
                'completed_at' => now(),
            ]);

        $this->actingAs($user)
            ->from(route('admin.wp-batches.analysis', $batch))
            ->post(route('admin.wp-batches.remove-domains', $batch), [
                'domain_ids' => [$removeDomain->id],
                'removal_mode' => 'local',
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertNull($batch->fresh()->deletion_status);
        $this->assertDatabaseMissing('wp_batch_domains', [
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $removeDomain->id,
        ]);
        $this->assertDatabaseHas('wp_batch_domains', [
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $keepDomain->id,
        ]);
        $this->assertDatabaseHas('wp_batches', [
            'id' => $batch->id,
            'total_domains' => 1,
        ]);
        Queue::assertNotPushed(RemoveWpBatchDomain::class);
    }

    public function test_remove_domains_refuses_when_deletion_work_active(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();

        $this->actingAs($user)
            ->from(route('admin.wp-batches.analysis', $batch))
            ->post(route('admin.wp-batches.remove-domains', $batch), [
                'domain_ids' => [$domain->id],
                'removal_mode' => 'local',
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'warning');

        $this->assertDatabaseHas('wp_batch_domains', [
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $domain->id,
        ]);
    }

    public function test_remove_domains_dispatches_jobs_on_wp_deletion_queue(): void
    {
        Queue::fake();
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);

        $this->actingAs($user)
            ->from(route('admin.wp-batches.analysis', $batch))
            ->post(route('admin.wp-batches.remove-domains', $batch), [
                'domain_ids' => [$domain->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertSame('removing_domains', $batch->fresh()->deletion_status);

        Queue::assertPushed(RemoveWpBatchDomain::class, function (RemoveWpBatchDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id
                && $job->queue === 'wp-deletion';
        });
    }

    public function test_analysis_shows_bulk_remove_and_per_row_trash_when_allowed(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', ['batch' => $batch, 'tab' => 'domains']))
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
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update(['completed_at' => null]);

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', ['batch' => $batch, 'tab' => 'domains']))
            ->assertOk()
            ->assertSeeText('Remove from batch')
            ->assertSee('removeSingleDomain('.(int) $domain->id, false);
    }

    public function test_remove_domain_job_detaches_domain_and_keeps_batch_when_others_remain(): void
    {
        [$user, $batch, $keepDomain, $removeDomain] = $this->completedBatchWithTwoDomains();

        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $removeDomain->id)
            ->update([
                'remote_delete_status' => 'pending',
                'remote_delete_expected' => 1,
                'remote_delete_attempts' => 0,
            ]);

        Http::fake([
            'https://remove-me.test/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-batch-id' => Http::response([
                'status' => true,
                'deleted_count' => 1,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveWpBatchDomain((int) $batch->id, (int) $removeDomain->id))
            ->handle(app(DeleteRemoteWpBatchLinks::class), app(SyncWpBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://remove-me.test/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-batch-id'
            && $request['batch_id'] === $batch->id);

        $this->assertDatabaseMissing('wp_batch_domains', [
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $removeDomain->id,
        ]);
        $this->assertDatabaseHas('wp_batch_domains', [
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $keepDomain->id,
        ]);
        $this->assertDatabaseHas('wp_batches', [
            'id' => $batch->id,
            'total_domains' => 1,
            'deletion_status' => null,
        ]);
        $this->assertDatabaseCount('wp_links', 1);
    }

    public function test_remove_last_domain_deletes_batch(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);

        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 0,
        ]);

        Http::fake([
            'https://aangankrafts.shop/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-batch-id' => Http::response([
                'status' => true,
                'deleted_count' => 1,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveWpBatchDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinks::class), app(SyncWpBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        $this->assertDatabaseCount('wp_batches', 0);
        $this->assertDatabaseCount('wp_batch_domains', 0);
        $this->assertDatabaseCount('wp_links', 0);
    }

    public function test_remove_domain_with_zero_expected_links_detaches_without_http(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1, 0);

        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 0,
            'completed_links' => 0,
            'remote_delete_attempts' => 0,
        ]);

        Http::fake();
        $this->bindPublicHostResolver();

        (new RemoveWpBatchDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinks::class), app(SyncWpBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        Http::assertNothingSent();
        $this->assertDatabaseCount('wp_batches', 0);
    }

    public function test_remove_domain_permanent_failure_keeps_failed_status(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);

        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 0,
        ]);

        Http::fake([
            'https://aangankrafts.shop/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-batch-id' => Http::response(['message' => 'Unauthorized'], 401),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveWpBatchDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinks::class), app(SyncWpBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        $batchDomain = WpBatchDomain::query()->where('wp_batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $batchDomain->remote_delete_status);
        $this->assertSame('removing_domains_failed', $batch->fresh()->deletion_status);
        $this->assertModelExists($batch);
    }

    public function test_remove_domain_soft_failure_schedules_continue(): void
    {
        $this->freezeTime();
        config(['wp_deletion.soft_transient_backoff' => [60, 120, 300, 600]]);

        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);

        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 0,
            'next_attempt_at' => null,
        ]);

        Http::fake([
            'https://aangankrafts.shop/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-batch-id' => Http::response(['message' => 'Busy'], 508),
        ]);
        $this->bindPublicHostResolver();
        Queue::fake();

        (new RemoveWpBatchDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinks::class), app(SyncWpBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        $batchDomain = WpBatchDomain::query()->where('wp_batch_id', $batch->id)->firstOrFail();
        $this->assertSame('pending', $batchDomain->remote_delete_status);
        $this->assertSame(1, $batchDomain->remote_delete_attempts);
        $this->assertNotNull($batchDomain->next_attempt_at);

        Queue::assertPushed(ContinueRemoveWpBatchDomain::class, function (ContinueRemoveWpBatchDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id;
        });
        $this->assertInstanceOf(ShouldBeUnique::class, new RemoveWpBatchDomain((int) $batch->id, (int) $domain->id));
        $this->assertNotInstanceOf(ShouldBeUnique::class, new ContinueRemoveWpBatchDomain((int) $batch->id, (int) $domain->id));
    }

    public function test_cancel_domain_removal_clears_in_flight_rows(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_delete_error' => 'waiting',
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.wp-batches.cancel-remote-delete', $batch))
            ->assertOk()
            ->assertJsonPath('message', 'Domain removal cancelled.');

        $this->assertNull($batch->fresh()->deletion_status);
        $batchDomain = WpBatchDomain::query()->where('wp_batch_id', $batch->id)->firstOrFail();
        $this->assertNull($batchDomain->remote_delete_status);
        $this->assertNull($batchDomain->remote_delete_error);
    }

    public function test_job_noops_after_cancel(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => null])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
        ]);

        Http::fake();
        $this->bindPublicHostResolver();

        (new RemoveWpBatchDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinks::class), app(SyncWpBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        Http::assertNothingSent();
        $this->assertDatabaseHas('wp_batch_domains', [
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $domain->id,
        ]);
    }

    public function test_retry_domain_removal_resets_attempts_when_exhausted(): void
    {
        Queue::fake();
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains_failed'])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 5,
            'remote_delete_error' => 'Remote delete attempts exhausted.',
        ]);

        $this->actingAs($user)
            ->post(route('admin.wp-batches.domains.retry-remote-delete', [$batch, $domain]), [
                'q' => '',
                'status' => 'delete_failed',
                'per_page' => 25,
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $batchDomain = WpBatchDomain::query()->where('wp_batch_id', $batch->id)->firstOrFail();
        $this->assertSame('pending', $batchDomain->remote_delete_status);
        $this->assertSame(0, (int) $batchDomain->remote_delete_attempts);
        $this->assertSame('removing_domains', $batch->fresh()->deletion_status);
        Queue::assertPushed(RemoveWpBatchDomain::class);
    }

    public function test_force_abandon_detaches_failed_domain_during_removal_wave(): void
    {
        [$user, $batch, $keepDomain, $removeDomain] = $this->completedBatchWithTwoDomains();
        $batch->forceFill(['deletion_status' => 'removing_domains_failed'])->save();

        WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $keepDomain->id)
            ->update([
                'remote_delete_status' => null,
            ]);
        WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $removeDomain->id)
            ->update([
                'remote_delete_status' => 'failed',
                'remote_delete_expected' => 1,
                'remote_delete_attempts' => 5,
                'remote_delete_error' => 'The domain name could not be resolved.',
            ]);

        $this->actingAs($user)
            ->from(route('admin.wp-batches.analysis', ['batch' => $batch, 'tab' => 'domains']))
            ->post(route('admin.wp-batches.domains.force-abandon-remote-delete', [$batch, $removeDomain]), [
                'q' => '',
                'status' => 'delete_failed',
                'per_page' => 25,
                'tab' => 'domains',
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertDatabaseMissing('wp_batch_domains', [
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $removeDomain->id,
        ]);
        $this->assertDatabaseHas('wp_batch_domains', [
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $keepDomain->id,
        ]);
        $this->assertDatabaseHas('wp_batches', [
            'id' => $batch->id,
            'total_domains' => 1,
            'deletion_status' => null,
        ]);
    }

    public function test_force_abandon_last_failed_domain_deletes_batch(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains_failed'])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 5,
        ]);

        $this->actingAs($user)
            ->post(route('admin.wp-batches.domains.force-abandon-remote-delete', [$batch, $domain]))
            ->assertRedirect(route('admin.wp-batches.index'))
            ->assertSessionHas('toast.type', 'success');

        $this->assertDatabaseCount('wp_batches', 0);
    }

    public function test_force_abandon_refuses_when_not_failed(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_attempts' => 1,
        ]);

        $this->actingAs($user)
            ->post(route('admin.wp-batches.domains.force-abandon-remote-delete', [$batch, $domain]))
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'warning');

        $this->assertDatabaseHas('wp_batch_domains', [
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $domain->id,
            'remote_delete_status' => 'pending',
        ]);
    }

    public function test_job_noops_after_force_abandon_detach(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains_failed'])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 5,
        ]);

        $this->actingAs($user)
            ->post(route('admin.wp-batches.domains.force-abandon-remote-delete', [$batch, $domain]))
            ->assertRedirect(route('admin.wp-batches.index'));

        Http::fake();
        $this->bindPublicHostResolver();

        (new RemoveWpBatchDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinks::class), app(SyncWpBatchDeletionWave::class), app(RemoteBatchIdCollision::class));

        Http::assertNothingSent();
    }

    public function test_analysis_shows_force_abandon_for_failed_domain(): void
    {
        [$user, $batch, $domain] = $this->completedBatchWithDomains(1);
        $batch->forceFill(['deletion_status' => 'removing_domains_failed'])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => 5,
            'remote_delete_error' => 'The domain name could not be resolved.',
        ]);

        $this->actingAs($user)
            ->get(route('admin.wp-batches.analysis', ['batch' => $batch, 'tab' => 'domains', 'status' => 'delete_failed']))
            ->assertOk()
            ->assertDontSeeText('No more retries')
            ->assertSee('domain-force-abandon-action', false)
            ->assertSee('Abandon wipe for '.$domain->name, false);
    }

    /**
     * @return array{0: User, 1: WpBatch, 2: WpDomain}
     */
    private function completedBatchWithDomains(int $domainCount = 1, int $completedLinks = 1): array
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Remove domains batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batch->forceFill([
            'completed_at' => now(),
            'processed_count' => 1,
            'success_count' => $completedLinks > 0 ? 1 : 0,
            'failed_count' => $completedLinks > 0 ? 0 : 1,
            'total_domains' => $domainCount,
        ])->save();

        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'completed_links' => $completedLinks,
            'failed_links' => $completedLinks > 0 ? 0 : 1,
            'completed_at' => now(),
        ]);

        return [$user, $batch->fresh(), $domain];
    }

    /**
     * @return array{0: User, 1: WpBatch, 2: WpDomain, 3: WpDomain}
     */
    private function completedBatchWithTwoDomains(): array
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $keepDomain = $this->domainFor($user, $category, $group, [
            'name' => 'keep-me.test',
            'api_url' => 'https://keep-me.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);
        $removeDomain = $this->domainFor($user, $category, $group, [
            'name' => 'remove-me.test',
            'api_url' => 'https://remove-me.test/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'remove-key',
        ]);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Two domain batch',
            'chunksize' => 100,
            'domain_ids' => [$keepDomain->id, $removeDomain->id],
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
        ])->save();

        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'completed_links' => 1,
            'failed_links' => 0,
            'completed_at' => now(),
        ]);

        return [$user, $batch->fresh(), $keepDomain, $removeDomain];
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

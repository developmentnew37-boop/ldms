<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\AutoRetryPartialBatches;
use App\Jobs\DeleteBatchFromDomain;
use App\Jobs\DispatchFailedBatchDomainRetries;
use App\Jobs\RemoveBatchDomain;
use App\Jobs\RemoveBatchLinksFromDomain;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\BatchLinkRemoval;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\Link;
use App\Models\User;
use App\Services\ProbeDomainStatus;
use App\Services\RetryPartialBatchWork;
use App\Support\AutoRetryLastRun;
use App\Support\DomainHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class AutoRetryPartialBatchesTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduled_pass_retries_connected_hard_failed_distribution_and_stamps_batch(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::preventStrayRequests();
        $this->bindPublicHostResolver();
        Queue::fake([DispatchFailedBatchDomainRetries::class]);

        [$batch, $domain] = $this->failedDistributionCampaign();
        $this->fakeStatus($domain, true);

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame('started', $summary['status']);
        $this->assertSame(1, $summary['batches_considered']);
        $this->assertSame(1, $summary['distribution_retried']);
        $this->assertNotNull($batch->fresh()->last_auto_retried_at);
        $this->assertNull($batch->fresh()->completed_at);
        Queue::assertPushed(DispatchFailedBatchDomainRetries::class, function (DispatchFailedBatchDomainRetries $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainIds === [(int) $domain->id];
        });
    }

    public function test_partial_in_chunk_failures_are_not_auto_retried(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Queue::fake([DispatchFailedBatchDomainRetries::class]);

        [$batch] = $this->failedDistributionCampaign(partialInChunk: true);

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame('nothing_eligible', $summary['status']);
        $this->assertNull($batch->fresh()->last_auto_retried_at);
        $this->assertNotNull($batch->fresh()->completed_at);
        Queue::assertNotPushed(DispatchFailedBatchDomainRetries::class);
        Http::assertNothingSent();
    }

    public function test_down_sites_are_not_retried_and_all_down_batch_is_stamped(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::preventStrayRequests();
        $this->bindPublicHostResolver();
        Queue::fake([DispatchFailedBatchDomainRetries::class]);

        [$batch, $domain] = $this->failedDistributionCampaign();
        $this->fakeStatus($domain, false);

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame(1, $summary['batches_considered']);
        $this->assertSame(0, $summary['domains_retried']);
        $this->assertNotNull($batch->fresh()->last_auto_retried_at);
        $this->assertNotNull($batch->fresh()->completed_at);
        Queue::assertNotPushed(DispatchFailedBatchDomainRetries::class);
    }

    public function test_checking_domain_leaves_batch_unstamped(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Queue::fake([DispatchFailedBatchDomainRetries::class]);

        [$batch, $domain] = $this->failedDistributionCampaign();
        $domain->forceFill(['connection_status' => Domain::CONNECTION_CHECKING])->save();

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame(0, $summary['batches_considered']);
        $this->assertNull($batch->fresh()->last_auto_retried_at);
        Queue::assertNotPushed(DispatchFailedBatchDomainRetries::class);
        Http::assertNothingSent();
    }

    public function test_shared_domain_is_probed_once_across_distribution_and_wipe(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::preventStrayRequests();
        $this->bindPublicHostResolver();
        Queue::fake([
            DispatchFailedBatchDomainRetries::class,
            DeleteBatchFromDomain::class,
        ]);

        $user = User::factory()->create(['role' => 'admin']);
        $domain = $this->connectedDomain($user, 'shared.example.test');
        $distribution = $this->failedDistributionCampaign(user: $user, domain: $domain)[0];
        $wipe = $this->failedWipeCampaign(user: $user, domain: $domain)[0];
        $this->fakeStatus($domain, true);

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame(2, $summary['batches_considered']);
        $this->assertSame(1, $summary['distribution_retried']);
        $this->assertSame(1, $summary['wipe_retried']);
        $this->assertNotNull($distribution->fresh()->last_auto_retried_at);
        $this->assertNotNull($wipe->fresh()->last_auto_retried_at);
        Http::assertSentCount(1);
    }

    public function test_mixed_wipe_wave_with_running_row_is_not_retried(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Queue::fake([DeleteBatchFromDomain::class]);

        [$batch] = $this->failedWipeCampaign();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'running',
        ]);

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame('nothing_eligible', $summary['status']);
        $this->assertSame('running', BatchDomain::query()->where('batch_id', $batch->id)->value('remote_delete_status'));
        $this->assertNull($batch->fresh()->last_auto_retried_at);
        Queue::assertNotPushed(DeleteBatchFromDomain::class);
        Http::assertNothingSent();
    }

    public function test_wipe_auto_retry_resets_attempts_and_does_not_immediately_exhaust(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::preventStrayRequests();
        $this->bindPublicHostResolver();
        Queue::fake([DeleteBatchFromDomain::class]);

        [$batch, $domain] = $this->failedWipeCampaign(attempts: 5, error: 'Remote delete attempts exhausted.');
        $this->fakeStatus($domain, true);

        app(RetryPartialBatchWork::class)->handle(false);

        $batchDomain = BatchDomain::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('pending', $batchDomain->remote_delete_status);
        $this->assertSame(0, (int) $batchDomain->remote_delete_attempts);
        $this->assertSame('deleting_remote', $batch->fresh()->deletion_status);
        Queue::assertPushed(DeleteBatchFromDomain::class);
    }

    public function test_permanent_wipe_errors_are_skipped_without_probing(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Queue::fake([DeleteBatchFromDomain::class]);

        [$batch] = $this->failedWipeCampaign(error: 'Invalid API key.');

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame('nothing_eligible', $summary['status']);
        $this->assertSame('failed', BatchDomain::query()->where('batch_id', $batch->id)->value('remote_delete_status'));
        Queue::assertNotPushed(DeleteBatchFromDomain::class);
        Http::assertNothingSent();
    }

    public function test_domain_removal_and_link_removal_failures_are_retried_when_connected(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::preventStrayRequests();
        $this->bindPublicHostResolver();
        Queue::fake([
            RemoveBatchDomain::class,
            RemoveBatchLinksFromDomain::class,
        ]);

        [$removalBatch, $removalDomain] = $this->failedDomainRemovalCampaign();
        [$linkBatch, $linkDomain, $removal] = $this->failedLinkRemovalCampaign();
        $this->fakeStatuses([
            $removalDomain->name => true,
            $linkDomain->name => true,
        ]);

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame(1, $summary['domain_removal_retried']);
        $this->assertSame(1, $summary['link_removal_retried']);
        $this->assertSame('removing_domains', $removalBatch->fresh()->deletion_status);
        $this->assertSame('removing_links', $linkBatch->fresh()->deletion_status);
        $this->assertSame(0, (int) BatchDomain::query()->where('batch_id', $removalBatch->id)->value('remote_delete_attempts'));
        $this->assertSame('pending', $removal->fresh()->status);
        $this->assertSame(0, (int) $removal->fresh()->attempts);
        Queue::assertPushed(RemoveBatchDomain::class);
        Queue::assertPushed(RemoveBatchLinksFromDomain::class);
    }

    public function test_mixed_link_removal_wave_with_pending_row_is_not_retried(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Queue::fake([RemoveBatchLinksFromDomain::class]);

        [$batch, $domain, $failed] = $this->failedLinkRemovalCampaign();
        $pendingLink = Link::factory()->create([
            'batch_id' => $batch->id,
            'user_id' => $batch->user_id,
            'chunk_id' => 1,
        ]);
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $pendingLink->id,
            'domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 0,
        ]);

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame('nothing_eligible', $summary['status']);
        $this->assertSame('failed', $failed->fresh()->status);
        Queue::assertNotPushed(RemoveBatchLinksFromDomain::class);
        Http::assertNothingSent();
    }

    public function test_pass_uses_total_cap_and_round_robins_kinds(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::preventStrayRequests();
        $this->bindPublicHostResolver();
        Queue::fake([
            DispatchFailedBatchDomainRetries::class,
            DeleteBatchFromDomain::class,
        ]);
        config(['ldms.auto_retry_batch_limit' => 2]);

        $user = User::factory()->create(['role' => 'admin']);
        $firstDistribution = $this->failedDistributionCampaign(user: $user, host: 'dist-a.example.test')[0];
        $secondDistribution = $this->failedDistributionCampaign(user: $user, host: 'dist-b.example.test')[0];
        $wipe = $this->failedWipeCampaign(user: $user, host: 'wipe-a.example.test');
        $this->fakeStatuses([
            'dist-a.example.test' => true,
            'dist-b.example.test' => true,
            'wipe-a.example.test' => true,
        ]);

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame(2, $summary['batches_considered']);
        $this->assertNotNull($firstDistribution->fresh()->last_auto_retried_at);
        $this->assertNull($secondDistribution->fresh()->last_auto_retried_at);
        $this->assertNotNull($wipe[0]->fresh()->last_auto_retried_at);
    }

    public function test_scheduled_pass_skips_batch_already_considered_today(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Queue::fake([DispatchFailedBatchDomainRetries::class]);

        [$batch] = $this->failedDistributionCampaign();
        $batch->forceFill(['last_auto_retried_at' => now()])->save();

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame('nothing_eligible', $summary['status']);
        Queue::assertNotPushed(DispatchFailedBatchDomainRetries::class);
        Http::assertNothingSent();
    }

    public function test_manual_pass_ignores_once_per_day_stamp(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::preventStrayRequests();
        $this->bindPublicHostResolver();
        Queue::fake([DispatchFailedBatchDomainRetries::class]);

        [$batch, $domain] = $this->failedDistributionCampaign();
        $batch->forceFill(['last_auto_retried_at' => now()])->save();
        $this->fakeStatus($domain, true);

        $summary = app(RetryPartialBatchWork::class)->handle(true);

        $this->assertSame(1, $summary['batches_considered']);
        Queue::assertPushed(DispatchFailedBatchDomainRetries::class);
    }

    public function test_cache_clear_does_not_reselect_batch_stamped_today(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Queue::fake([
            AutoRetryPartialBatches::class,
            DispatchFailedBatchDomainRetries::class,
        ]);

        [$batch] = $this->failedDistributionCampaign();
        $batch->forceFill(['last_auto_retried_at' => now()])->save();
        AutoRetryLastRun::markDayFinished();
        Cache::flush();

        $this->assertTrue(app(RetryPartialBatchWork::class)->scheduledDue());

        Artisan::call('batches:auto-retry-partial');

        Queue::assertPushed(AutoRetryPartialBatches::class, 1);

        app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame('nothing_eligible', AutoRetryLastRun::get()['status'] ?? null);
        Queue::assertNotPushed(DispatchFailedBatchDomainRetries::class);
        Http::assertNothingSent();
    }

    public function test_busy_distribution_queue_skips_probes_and_does_not_block_deletion_retry(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::preventStrayRequests();
        $this->bindPublicHostResolver();
        $this->useDatabaseQueue();
        config(['ldms.auto_retry_max_pending_jobs' => 0]);
        $this->fillQueue('batch-distribution', 1);

        $user = User::factory()->create(['role' => 'admin']);
        [$distribution] = $this->failedDistributionCampaign(user: $user, host: 'busy-dist.example.test');
        [$wipe, $wipeDomain] = $this->failedWipeCampaign(user: $user, host: 'idle-wipe.example.test');
        $this->fakeStatus($wipeDomain, true);

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame(1, $summary['wipe_retried']);
        $this->assertSame(0, $summary['distribution_retried']);
        $this->assertNull($distribution->fresh()->last_auto_retried_at);
        $this->assertNotNull($wipe->fresh()->last_auto_retried_at);
        Http::assertSent(fn ($request): bool => $request->url() === DomainHost::statusUrl($wipeDomain->name));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'busy-dist.example.test'));
    }

    public function test_busy_deletion_queue_does_not_block_distribution_retry(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::preventStrayRequests();
        $this->bindPublicHostResolver();
        $this->useDatabaseQueue();
        config(['ldms.auto_retry_max_pending_deletion_jobs' => 0]);
        $this->fillQueue('batch-deletion', 1);

        $user = User::factory()->create(['role' => 'admin']);
        [$distribution, $distributionDomain] = $this->failedDistributionCampaign(user: $user, host: 'idle-dist.example.test');
        [$wipe] = $this->failedWipeCampaign(user: $user, host: 'busy-wipe.example.test');
        $this->fakeStatus($distributionDomain, true);

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame(1, $summary['distribution_retried']);
        $this->assertSame(0, $summary['wipe_retried']);
        $this->assertNotNull($distribution->fresh()->last_auto_retried_at);
        $this->assertNull($wipe->fresh()->last_auto_retried_at);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'busy-wipe.example.test'));
    }

    public function test_busy_queues_produce_no_status_probes(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $this->useDatabaseQueue();
        config([
            'ldms.auto_retry_max_pending_jobs' => 0,
            'ldms.auto_retry_max_pending_deletion_jobs' => 0,
        ]);
        $this->fillQueue('batch-distribution', 1);
        $this->fillQueue('batch-deletion', 1);

        [$batch] = $this->failedDistributionCampaign();

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame('both_busy', $summary['status']);
        $this->assertNull($batch->fresh()->last_auto_retried_at);
        Http::assertNothingSent();
    }

    public function test_enqueue_stops_when_queue_reaches_cap_and_leftover_batch_stays_unstamped(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::preventStrayRequests();
        $this->bindPublicHostResolver();
        $this->useDatabaseQueue();
        config(['ldms.auto_retry_max_pending_jobs' => 0]);

        $user = User::factory()->create(['role' => 'admin']);
        [$first, $firstDomain] = $this->failedDistributionCampaign(user: $user, host: 'cap-a.example.test');
        [$second] = $this->failedDistributionCampaign(user: $user, host: 'cap-b.example.test');
        $this->fakeStatuses([
            'cap-a.example.test' => true,
            'cap-b.example.test' => true,
        ]);

        app(RetryPartialBatchWork::class)->handle(false);

        $this->assertNotNull($first->fresh()->last_auto_retried_at);
        $this->assertNull($second->fresh()->last_auto_retried_at);
        $this->assertGreaterThan(0, Queue::size('batch-distribution'));
    }

    public function test_batch_cancelled_after_selection_is_not_retried(): void
    {
        $this->freezeTime();
        Queue::fake([DeleteBatchFromDomain::class]);

        [$batch, $domain] = $this->failedWipeCampaign();

        $this->mock(ProbeDomainStatus::class, function ($mock) use ($batch, $domain): void {
            $mock->shouldReceive('probe')
                ->once()
                ->andReturnUsing(function () use ($batch, $domain): array {
                    $batch->forceFill(['deletion_status' => null])->save();

                    return [(int) $domain->id => ProbeDomainStatus::STATE_CONNECTED];
                });
        });

        $summary = app(RetryPartialBatchWork::class)->handle(false);

        $this->assertSame(0, $summary['batches_considered']);
        $this->assertSame('failed', BatchDomain::query()->where('batch_id', $batch->id)->value('remote_delete_status'));
        Queue::assertNotPushed(DeleteBatchFromDomain::class);
    }

    public function test_scheduled_command_waits_until_configured_time_and_runs_after_a_missed_minute(): void
    {
        $this->freezeTime();
        $this->travelTo('2026-12-19 00:30:00');
        config(['ldms.auto_retry_at' => '01:00']);
        Queue::fake([AutoRetryPartialBatches::class]);

        $this->artisan('batches:auto-retry-partial')
            ->expectsOutput('Auto-retry is not due.')
            ->assertSuccessful();
        Queue::assertNothingPushed();

        $this->travelTo('2026-12-19 01:15:00');

        $this->artisan('batches:auto-retry-partial')
            ->expectsOutput('Auto-retry dispatched.')
            ->assertSuccessful();
        Queue::assertPushed(AutoRetryPartialBatches::class, function (AutoRetryPartialBatches $job): bool {
            return $job->manual === false && $job->queue === 'default';
        });
    }

    public function test_scheduled_command_skips_when_disabled_and_manual_post_still_starts(): void
    {
        $this->freezeTime();
        config(['ldms.auto_retry_enabled' => false]);
        Queue::fake([AutoRetryPartialBatches::class]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->artisan('batches:auto-retry-partial')
            ->expectsOutput('Auto-retry is not due.')
            ->assertSuccessful();
        Queue::assertNothingPushed();

        $this->actingAs($admin)
            ->post(route('admin.batches.auto-retry-partial'))
            ->assertRedirect(route('admin.batches.index'))
            ->assertSessionHas('toast.message', 'Auto-retry started.');

        Queue::assertPushed(AutoRetryPartialBatches::class, function (AutoRetryPartialBatches $job): bool {
            return $job->manual === true;
        });
    }

    public function test_scheduled_command_does_not_run_twice_after_day_window_finishes(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Queue::fake([AutoRetryPartialBatches::class]);

        app(RetryPartialBatchWork::class)->handle(false);

        $this->assertFalse(app(RetryPartialBatchWork::class)->scheduledDue());

        $this->artisan('batches:auto-retry-partial')
            ->expectsOutput('Auto-retry is not due.')
            ->assertSuccessful();
        Queue::assertNothingPushed();
    }

    public function test_editor_cannot_start_manual_auto_retry_and_does_not_see_the_button(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($editor)
            ->get(route('admin.batches.index'))
            ->assertOk()
            ->assertDontSee('Retry partial batches');

        $this->actingAs($editor)
            ->post(route('admin.batches.auto-retry-partial'))
            ->assertForbidden();
    }

    public function test_guest_cannot_start_manual_auto_retry(): void
    {
        $this->post(route('admin.batches.auto-retry-partial'))
            ->assertRedirect(route('login'));
    }

    public function test_admin_sees_manual_button_and_overlapping_dispatch_stays_unique(): void
    {
        Queue::fake([AutoRetryPartialBatches::class]);
        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin)
            ->get(route('admin.batches.index'))
            ->assertOk()
            ->assertSee('Retry partial batches');

        AutoRetryPartialBatches::dispatch(true);
        AutoRetryPartialBatches::dispatch(false);

        Queue::assertPushed(AutoRetryPartialBatches::class, 1);
    }

    public function test_manual_post_reports_already_running(): void
    {
        Cache::put('auto_retry.running', true, 60);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->post(route('admin.batches.auto-retry-partial'))
            ->assertRedirect(route('admin.batches.index'))
            ->assertSessionHas('toast.message', 'Auto-retry is already running.');
    }

    /**
     * @return array{0: Batch, 1: Domain}
     */
    private function failedDistributionCampaign(
        ?User $user = null,
        ?Domain $domain = null,
        string $host = 'failed.example.test',
        bool $partialInChunk = false,
    ): array {
        $user ??= User::factory()->create(['role' => 'admin']);
        $domain ??= $this->connectedDomain($user, $host);
        $batch = Batch::factory()->for($user)->create([
            'total_links' => 1,
            'total_domains' => 1,
            'processed_count' => 1,
            'success_count' => 0,
            'failed_count' => 1,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
        ]);
        Link::factory()->for($user)->create([
            'batch_id' => $batch->id,
            'chunk_id' => 1,
        ]);
        BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_chunks' => $partialInChunk ? 2 : 1,
            'completed_chunks' => $partialInChunk ? 1 : 0,
            'failed_chunks' => 1,
            'total_links' => 1,
            'completed_links' => 0,
            'failed_links' => 1,
            'failed_links_chunks_data' => [
                '1' => ['reason' => 'The remote host timed out.', 'http_status' => 504],
            ],
            'chunk_results' => $partialInChunk ? ['1' => []] : null,
            'completed_at' => now(),
        ]);

        return [$batch->fresh(), $domain];
    }

    /**
     * @return array{0: Batch, 1: Domain}
     */
    private function failedWipeCampaign(
        ?User $user = null,
        ?Domain $domain = null,
        string $host = 'wipe.example.test',
        int $attempts = 3,
        string $error = 'The remote host timed out.',
    ): array {
        $user ??= User::factory()->create(['role' => 'admin']);
        $domain ??= $this->connectedDomain($user, $host);
        $batch = Batch::factory()->for($user)->create([
            'total_links' => 1,
            'total_domains' => 1,
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
        ]);
        $batch->forceFill(['deletion_status' => 'remote_failed'])->save();
        BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_chunks' => 1,
            'completed_chunks' => 1,
            'failed_chunks' => 0,
            'total_links' => 1,
            'completed_links' => 1,
            'failed_links' => 0,
            'completed_at' => now(),
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_delete_attempts' => $attempts,
            'remote_delete_error' => $error,
        ]);

        return [$batch->fresh(), $domain];
    }

    /**
     * @return array{0: Batch, 1: Domain}
     */
    private function failedDomainRemovalCampaign(): array
    {
        [$batch, $domain] = $this->failedWipeCampaign(host: 'remove.example.test');
        $batch->forceFill(['deletion_status' => 'removing_domains_failed'])->save();

        return [$batch->fresh(), $domain];
    }

    /**
     * @return array{0: Batch, 1: Domain, 2: BatchLinkRemoval}
     */
    private function failedLinkRemovalCampaign(): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $domain = $this->connectedDomain($user, 'links.example.test');
        $batch = Batch::factory()->for($user)->create([
            'total_links' => 1,
            'total_domains' => 1,
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
        ]);
        $batch->forceFill(['deletion_status' => 'removing_links_failed'])->save();
        $link = Link::factory()->for($user)->create([
            'batch_id' => $batch->id,
            'chunk_id' => 1,
        ]);
        BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_chunks' => 1,
            'completed_chunks' => 1,
            'total_links' => 1,
            'completed_links' => 1,
            'completed_at' => now(),
        ]);
        $removal = BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'failed',
            'attempts' => 3,
            'last_error' => 'Remote host timed out (HTTP 504)',
        ]);

        return [$batch->fresh(), $domain, $removal];
    }

    private function connectedDomain(User $user, string $host): Domain
    {
        [$category, $group] = $this->defaults();

        $domain = Domain::factory()->for($user)->create([
            'name' => $host,
            'api_url' => DomainHost::statusUrl($host),
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
            'connection_status' => Domain::CONNECTION_CONNECTED,
        ]);
        $domain->forceFill([
            'last_checked_at' => now(),
            'check_generation' => 1,
        ])->save();

        return $domain->fresh();
    }

    private function fakeStatus(Domain $domain, bool $connected): void
    {
        $this->fakeStatuses([$domain->name => $connected]);
    }

    /**
     * @param  array<string, bool>  $hosts
     */
    private function fakeStatuses(array $hosts): void
    {
        $fakes = [];

        foreach ($hosts as $host => $connected) {
            $fakes[DomainHost::statusUrl($host)] = Http::response(
                ['status' => $connected],
                $connected ? 200 : 503,
            );
        }

        Http::fake($fakes);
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

    private function useDatabaseQueue(): void
    {
        config(['queue.default' => 'database']);
        $this->app->forgetInstance('queue');
        Queue::clearResolvedInstances();
    }

    private function fillQueue(string $queue, int $count): void
    {
        for ($index = 0; $index < $count; $index++) {
            DB::table('jobs')->insert([
                'queue' => $queue,
                'payload' => '{}',
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => now()->timestamp,
                'created_at' => now()->timestamp,
            ]);
        }
    }

    /**
     * @return array{0: Category, 1: Group}
     */
    private function defaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);
        $category = Category::query()->where('is_default', true)->first();
        $group = Group::query()->where('is_default', true)->first();

        if ($category instanceof Category && $group instanceof Group) {
            return [$category, $group];
        }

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
}

<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\DispatchBatchDistribution;
use App\Jobs\DistributeBatchToDomain;
use App\Jobs\FlushBatchProgressBroadcasts;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Services\RecordBatchDomainChunkResult;
use App\Support\GroupConcurrencyLimiter;
use App\Support\PresentBatchProgress;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BatchPauseTest extends TestCase
{
    use RefreshDatabase;

    public function test_pause_sets_paused_at_and_schedules_progress_flush(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'started_at' => now(),
            'completed_at' => null,
            'paused_at' => null,
            'total_links' => 2,
            'total_domains' => 1,
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.batches.pause', $batch))
            ->assertOk()
            ->assertJsonPath('message', 'Distribution paused.')
            ->assertJsonPath('batch.status', 'Paused')
            ->assertJsonPath('batch.is_paused', true)
            ->assertJsonPath('batch.can_pause', false)
            ->assertJsonPath('batch.can_resume', true);

        $this->assertNotNull($batch->refresh()->paused_at);
        Queue::assertPushedOn('broadcasts', FlushBatchProgressBroadcasts::class);
    }

    public function test_cannot_pause_completed_batch(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.batches.pause', $batch))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Completed batches cannot be paused.');

        $this->assertNull($batch->refresh()->paused_at);
    }

    public function test_cannot_pause_during_deletion_work(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'started_at' => now(),
            'completed_at' => null,
        ]);
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();

        $this->actingAs($user)
            ->postJson(route('admin.batches.pause', $batch))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Finish or cancel deletion work before pausing distribution.');

        $this->assertNull($batch->refresh()->paused_at);
    }

    public function test_pause_is_rejected_when_already_paused(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.batches.pause', $batch))
            ->assertStatus(422)
            ->assertJsonPath('message', 'This batch is already paused.');
    }

    public function test_resume_clears_pause_and_dispatches_incomplete_domain_jobs(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $open = $this->domainFor($user, $category, $group, [
            'name' => 'open.example.test',
            'api_url' => 'https://open.example.test/api/status',
        ]);
        $done = $this->domainFor($user, $category, $group, [
            'name' => 'done.example.test',
            'api_url' => 'https://done.example.test/api/status',
        ]);

        $batch = Batch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
            'total_domains' => 2,
            'total_links' => 1,
        ]);

        BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'domain_id' => $open->id,
            'user_id' => $user->id,
            'completed_at' => null,
        ]);
        BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'domain_id' => $done->id,
            'user_id' => $user->id,
            'completed_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.batches.resume', $batch))
            ->assertOk()
            ->assertJsonPath('message', 'Distribution resumed.')
            ->assertJsonPath('batch.is_paused', false)
            ->assertJsonPath('batch.can_pause', true)
            ->assertJsonPath('batch.can_resume', false);

        $this->assertNull($batch->refresh()->paused_at);

        Queue::assertPushed(DistributeBatchToDomain::class, 1);
        Queue::assertPushed(
            DistributeBatchToDomain::class,
            fn (DistributeBatchToDomain $job): bool => $job->batchId === $batch->id && $job->domainId === $open->id,
        );
        Queue::assertNotPushed(
            DistributeBatchToDomain::class,
            fn (DistributeBatchToDomain $job): bool => $job->domainId === $done->id,
        );
        Queue::assertPushedOn('broadcasts', FlushBatchProgressBroadcasts::class);
    }

    public function test_resume_without_started_at_dispatches_fan_out(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'started_at' => null,
            'paused_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.batches.resume', $batch))
            ->assertOk();

        Queue::assertPushed(
            DispatchBatchDistribution::class,
            fn (DispatchBatchDistribution $job): bool => $job->batchId === $batch->id,
        );
    }

    public function test_distribute_job_returns_without_posting_when_paused(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $batch = Batch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
            'total_links' => 1,
            'total_domains' => 1,
        ]);

        BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_links' => 1,
            'total_chunks' => 1,
        ]);

        Http::fake();
        $this->bindPublicHostResolver();

        (new DistributeBatchToDomain($batch->id, $domain->id))->handle(
            app(HostResolver::class),
            app(GroupConcurrencyLimiter::class),
            app(RecordBatchDomainChunkResult::class),
            app(RemoteBatchIdCollision::class),
        );

        Http::assertNothingSent();
        $this->assertNull(BatchDomain::query()->where('domain_id', $domain->id)->value('completed_at'));
    }

    public function test_failed_callback_skips_fail_remaining_when_paused(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $batch = Batch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
        ]);

        $batchDomain = BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_links' => 1,
            'total_chunks' => 1,
            'failed_chunks' => 0,
            'failed_links' => 0,
            'completed_at' => null,
        ]);

        (new DistributeBatchToDomain($batch->id, $domain->id))->failed(null);

        $batchDomain->refresh();
        $this->assertSame(0, $batchDomain->failed_chunks);
        $this->assertSame(0, $batchDomain->failed_links);
        $this->assertNull($batchDomain->completed_at);
    }

    public function test_dispatch_batch_distribution_skips_fan_out_when_paused(): void
    {
        Queue::fake([DistributeBatchToDomain::class]);

        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'paused_at' => now(),
        ]);
        BatchDomain::factory()->create([
            'batch_id' => $batch->id,
            'user_id' => $user->id,
        ]);

        (new DispatchBatchDistribution($batch->id))->handle();

        Queue::assertNothingPushed();
    }

    public function test_distribute_job_is_unique_per_batch_and_domain(): void
    {
        $job = new DistributeBatchToDomain(12, 34);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame('12:34', $job->uniqueId());
        $this->assertSame(3600, $job->uniqueFor);
    }

    public function test_retry_failed_is_blocked_while_paused(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
        ]);

        $this->actingAs($user)
            ->from(route('admin.batches.analysis', $batch))
            ->post(route('admin.batches.retry-failed', $batch))
            ->assertRedirect()
            ->assertSessionHas('toast.message', 'Resume distribution before retrying failed domains.');
    }

    public function test_remote_wipe_is_blocked_while_paused(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
            'completed_at' => null,
        ]);

        $this->actingAs($user)
            ->deleteJson(route('admin.batches.destroy', $batch), ['mode' => 'remote'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Resume or finish distribution before deleting from remote sites.');
    }

    public function test_present_progress_reports_paused_status(): void
    {
        $batch = Batch::factory()->create([
            'started_at' => now(),
            'paused_at' => now(),
            'processed_count' => 2,
            'success_count' => 2,
            'failed_count' => 0,
            'total_links' => 5,
            'total_domains' => 1,
        ]);

        $payload = PresentBatchProgress::from($batch);

        $this->assertSame('Paused', $payload['status']);
        $this->assertTrue($payload['is_paused']);
        $this->assertFalse($payload['can_pause']);
        $this->assertTrue($payload['can_resume']);
    }

    public function test_analysis_page_exposes_pause_controls(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => null,
            'name' => 'Pause UI batch',
        ]);

        $this->actingAs($user)
            ->get(route('admin.batches.analysis', $batch))
            ->assertOk()
            ->assertSee('pauseUrl:', false)
            ->assertSee('canPause: true', false)
            ->assertSeeText('Pause');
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

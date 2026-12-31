<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\DispatchWpBatchDistribution;
use App\Jobs\DistributeWpBatchToDomain;
use App\Models\User;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Services\RecordWpBatchDomainChunkResult;
use App\Support\GroupConcurrencyLimiter;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WpBatchPauseTest extends TestCase
{
    use RefreshDatabase;

    public function test_pause_sets_paused_at(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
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
            ->postJson(route('admin.wp-batches.pause', $batch))
            ->assertOk()
            ->assertJsonPath('message', 'Distribution paused.')
            ->assertJsonPath('batch.status', 'Paused')
            ->assertJsonPath('batch.is_paused', true)
            ->assertJsonPath('batch.can_pause', false)
            ->assertJsonPath('batch.can_resume', true);

        $this->assertNotNull($batch->refresh()->paused_at);
    }

    public function test_cannot_pause_completed_batch(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.wp-batches.pause', $batch))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Completed batches cannot be paused.');

        $this->assertNull($batch->refresh()->paused_at);
    }

    public function test_cannot_pause_during_deletion_work(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'started_at' => now(),
            'completed_at' => null,
            'paused_at' => null,
        ]);
        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();

        $this->actingAs($user)
            ->postJson(route('admin.wp-batches.pause', $batch))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Finish or cancel deletion work before pausing distribution.');

        $this->assertNull($batch->refresh()->paused_at);
    }

    public function test_pause_is_rejected_when_already_paused(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.wp-batches.pause', $batch))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This batch is already paused.');
    }

    public function test_resume_clears_pause_and_dispatches_incomplete_domain_jobs(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $open = $this->domainFor($user, $category, $group, [
            'name' => 'open.example.test',
            'api_url' => 'https://open.example.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);
        $done = $this->domainFor($user, $category, $group, [
            'name' => 'done.example.test',
            'api_url' => 'https://done.example.test/wp-json/pbn-hidden-link-manager/v1/status',
        ]);

        $batch = WpBatch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
            'total_domains' => 2,
            'total_links' => 1,
        ]);

        WpBatchDomain::factory()->create([
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $open->id,
            'user_id' => $user->id,
            'completed_at' => null,
        ]);
        WpBatchDomain::factory()->create([
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $done->id,
            'user_id' => $user->id,
            'completed_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.wp-batches.resume', $batch))
            ->assertOk()
            ->assertJsonPath('message', 'Distribution resumed.')
            ->assertJsonPath('batch.is_paused', false)
            ->assertJsonPath('batch.can_pause', true)
            ->assertJsonPath('batch.can_resume', false);

        $this->assertNull($batch->refresh()->paused_at);

        Queue::assertPushed(DistributeWpBatchToDomain::class, 1);
        Queue::assertPushed(
            DistributeWpBatchToDomain::class,
            fn (DistributeWpBatchToDomain $job): bool => $job->batchId === $batch->id && $job->domainId === $open->id,
        );
        Queue::assertNotPushed(
            DistributeWpBatchToDomain::class,
            fn (DistributeWpBatchToDomain $job): bool => $job->domainId === $done->id,
        );
    }

    public function test_resume_without_started_at_dispatches_fan_out(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'started_at' => null,
            'paused_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.wp-batches.resume', $batch))
            ->assertOk();

        Queue::assertPushed(
            DispatchWpBatchDistribution::class,
            fn (DispatchWpBatchDistribution $job): bool => $job->batchId === $batch->id,
        );
    }

    public function test_distribute_job_returns_without_posting_when_paused(): void
    {
        Queue::fake();

        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group);

        $batch = WpBatch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => now(),
            'total_links' => 1,
            'total_domains' => 1,
        ]);

        WpBatchDomain::factory()->create([
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $domain->id,
            'user_id' => $user->id,
            'total_links' => 1,
            'total_chunks' => 1,
        ]);

        Http::fake();
        $this->bindPublicHostResolver();

        (new DistributeWpBatchToDomain($batch->id, $domain->id))->handle(
            app(HostResolver::class),
            app(GroupConcurrencyLimiter::class),
            app(RecordWpBatchDomainChunkResult::class),
            app(RemoteBatchIdCollision::class),
        );

        Http::assertNothingSent();
        $this->assertNull(WpBatchDomain::query()->where('wp_domain_id', $domain->id)->value('completed_at'));
    }

    public function test_resume_is_rejected_when_not_paused(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'started_at' => now(),
            'paused_at' => null,
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.wp-batches.resume', $batch))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This batch is not paused.');
    }

    public function test_editor_cannot_pause_another_users_wp_batch(): void
    {
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $batch = WpBatch::factory()->for($owner)->create([
            'started_at' => now(),
            'paused_at' => null,
        ]);

        $this->actingAs($editor)
            ->postJson(route('admin.wp-batches.pause', $batch))
            ->assertNotFound();

        $this->assertNull($batch->refresh()->paused_at);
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

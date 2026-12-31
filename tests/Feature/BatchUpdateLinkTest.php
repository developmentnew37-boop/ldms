<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\ContinueUpdateBatchLinkOnDomain;
use App\Jobs\UpdateBatchLinkOnDomain;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\BatchLinkUpdate;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\Link;
use App\Models\User;
use App\Services\FinalizeBatchLinkUpdate;
use App\Services\UpdateRemoteBatchLinkUrl;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BatchUpdateLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_update_link_refuses_incomplete_batch(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $batch->forceFill(['completed_at' => null])->save();

        $this->actingAs($user)
            ->from(route('admin.batches.analysis', ['batch' => $batch, 'tab' => 'links']))
            ->post(route('admin.batches.update-link', $batch), [
                'link_id' => $link->id,
                'updated_url' => 'https://example.test/updated',
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'warning');

        $this->assertNull($batch->fresh()->deletion_status);
        $this->assertSame($link->link, $link->fresh()->link);
    }

    public function test_update_link_dispatches_one_job_per_eligible_domain(): void
    {
        Queue::fake();
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();

        $this->actingAs($user)
            ->post(route('admin.batches.update-link', $batch), [
                'link_id' => $link->id,
                'updated_url' => 'https://example.test/updated',
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertSame('updating_links', $batch->fresh()->deletion_status);
        $this->assertSame(2, BatchLinkUpdate::query()->where('batch_id', $batch->id)->count());
        $this->assertSame($link->link, $link->fresh()->link);

        Queue::assertPushed(UpdateBatchLinkOnDomain::class, 2);
        Queue::assertPushed(UpdateBatchLinkOnDomain::class, function (UpdateBatchLinkOnDomain $job) use ($batch, $domainA): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domainA->id
                && $job->queue === 'batch-deletion';
        });
    }

    public function test_update_link_local_only_when_no_domain_had_success(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'completed_links' => 0,
            'failed_links' => 1,
        ]);
        $batch->forceFill([
            'success_count' => 0,
            'failed_count' => 1,
            'processed_count' => 1,
        ])->save();

        Queue::fake();

        $this->actingAs($user)
            ->post(route('admin.batches.update-link', $batch), [
                'link_id' => $link->id,
                'updated_url' => 'https://example.test/updated-local',
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        Queue::assertNotPushed(UpdateBatchLinkOnDomain::class);
        $this->assertSame('https://example.test/updated-local', $link->fresh()->link);
        $this->assertNull($batch->fresh()->deletion_status);
        $this->assertDatabaseCount('batch_link_updates', 0);
    }

    public function test_job_posts_update_body_and_updates_local_after_all_domains_succeed(): void
    {
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();
        $fromUrl = (string) $link->link;
        $toUrl = 'https://example.test/updated';

        $batch->forceFill(['deletion_status' => 'updating_links'])->save();

        foreach ([$domainA->id, $domainB->id] as $domainId) {
            BatchLinkUpdate::query()->create([
                'batch_id' => $batch->id,
                'link_id' => $link->id,
                'domain_id' => $domainId,
                'from_url' => $fromUrl,
                'to_url' => $toUrl,
                'status' => 'pending',
                'attempts' => 0,
            ]);
        }

        Http::fake([
            'https://site-a.test/api/hidden-links/update-url' => Http::response(['status' => true], 200),
            'https://site-b.test/api/hidden-links/update-url' => Http::response(['status' => true], 200),
        ]);
        $this->bindPublicHostResolver();

        (new UpdateBatchLinkOnDomain((int) $batch->id, (int) $domainA->id))
            ->handle(app(UpdateRemoteBatchLinkUrl::class), app(FinalizeBatchLinkUpdate::class), app(RemoteBatchIdCollision::class));

        $this->assertSame($fromUrl, $link->fresh()->link);

        Http::assertSent(function ($request) use ($batch, $fromUrl, $toUrl, $domainA): bool {
            return $request->url() === 'https://site-a.test/api/hidden-links/update-url'
                && $request->method() === 'POST'
                && $request['url'] === $fromUrl
                && $request['updated_url'] === $toUrl
                && (int) $request['batch_id'] === (int) $batch->id
                && $request->hasHeader('Authorization', 'Bearer '.$domainA->api_key);
        });

        (new UpdateBatchLinkOnDomain((int) $batch->id, (int) $domainB->id))
            ->handle(app(UpdateRemoteBatchLinkUrl::class), app(FinalizeBatchLinkUpdate::class), app(RemoteBatchIdCollision::class));

        $this->assertSame($toUrl, $link->fresh()->link);
        $this->assertNull($batch->fresh()->deletion_status);
        $this->assertDatabaseCount('batch_link_updates', 0);
    }

    public function test_permanent_failure_marks_updating_links_failed(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $fromUrl = (string) $link->link;

        $batch->forceFill(['deletion_status' => 'updating_links'])->save();
        BatchLinkUpdate::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'from_url' => $fromUrl,
            'to_url' => 'https://example.test/updated',
            'status' => 'pending',
            'attempts' => 0,
        ]);

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/update-url' => Http::response(['message' => 'Unauthorized'], 401),
        ]);
        $this->bindPublicHostResolver();

        (new UpdateBatchLinkOnDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(UpdateRemoteBatchLinkUrl::class), app(FinalizeBatchLinkUpdate::class), app(RemoteBatchIdCollision::class));

        $row = BatchLinkUpdate::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $row->status);
        $this->assertSame('updating_links_failed', $batch->fresh()->deletion_status);
        $this->assertSame($fromUrl, $link->fresh()->link);
    }

    public function test_soft_failure_schedules_continue_and_keeps_local_url(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $fromUrl = (string) $link->link;

        $batch->forceFill(['deletion_status' => 'updating_links'])->save();
        BatchLinkUpdate::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'from_url' => $fromUrl,
            'to_url' => 'https://example.test/updated',
            'status' => 'pending',
            'attempts' => 0,
        ]);

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/update-url' => Http::response(['message' => 'Server error'], 500),
        ]);
        $this->bindPublicHostResolver();
        Queue::fake();

        (new UpdateBatchLinkOnDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(UpdateRemoteBatchLinkUrl::class), app(FinalizeBatchLinkUpdate::class), app(RemoteBatchIdCollision::class));

        Queue::assertPushed(ContinueUpdateBatchLinkOnDomain::class, 1);
        Queue::assertPushed(ContinueUpdateBatchLinkOnDomain::class, function (ContinueUpdateBatchLinkOnDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id
                && $job->delay !== null
                && $job->delay->getTimestamp() >= now()->addSeconds(55)->getTimestamp();
        });

        $row = BatchLinkUpdate::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNotNull($row->next_attempt_at);
        $this->assertSame($fromUrl, $link->fresh()->link);
        $this->assertSame('updating_links', $batch->fresh()->deletion_status);
    }

    public function test_cancel_with_no_success_keeps_local_url(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $fromUrl = (string) $link->link;

        $batch->forceFill(['deletion_status' => 'updating_links'])->save();
        BatchLinkUpdate::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'from_url' => $fromUrl,
            'to_url' => 'https://example.test/updated',
            'status' => 'pending',
            'attempts' => 0,
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.batches.cancel-remote-delete', $batch))
            ->assertOk()
            ->assertJsonPath('reload_links', true);

        $this->assertNull($batch->fresh()->deletion_status);
        $this->assertDatabaseCount('batch_link_updates', 0);
        $this->assertSame($fromUrl, $link->fresh()->link);
    }

    public function test_cancel_after_partial_success_sets_local_to_url(): void
    {
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();
        $fromUrl = (string) $link->link;
        $toUrl = 'https://example.test/updated';

        $batch->forceFill(['deletion_status' => 'updating_links'])->save();

        BatchLinkUpdate::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domainA->id,
            'from_url' => $fromUrl,
            'to_url' => $toUrl,
            'status' => 'succeeded',
            'attempts' => 0,
        ]);
        BatchLinkUpdate::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domainB->id,
            'from_url' => $fromUrl,
            'to_url' => $toUrl,
            'status' => 'failed',
            'attempts' => 1,
            'last_error' => 'boom',
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.batches.cancel-remote-delete', $batch))
            ->assertOk();

        $this->assertSame($toUrl, $link->fresh()->link);
        $this->assertNull($batch->fresh()->deletion_status);
        $this->assertDatabaseCount('batch_link_updates', 0);
    }

    public function test_retry_link_updates_redispatches_failed_domains(): void
    {
        Queue::fake();
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        $batch->forceFill(['deletion_status' => 'updating_links_failed'])->save();
        BatchLinkUpdate::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'from_url' => (string) $link->link,
            'to_url' => 'https://example.test/updated',
            'status' => 'failed',
            'attempts' => 3,
            'last_error' => 'boom',
        ]);

        $this->actingAs($user)
            ->post(route('admin.batches.retry-link-updates', $batch), [
                'tab' => 'links',
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertSame('updating_links', $batch->fresh()->deletion_status);
        $this->assertSame('pending', BatchLinkUpdate::query()->where('batch_id', $batch->id)->value('status'));
        Queue::assertPushed(UpdateBatchLinkOnDomain::class, 1);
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
            'name' => 'Update link batch',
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
            'name' => 'Two site update batch',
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

<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\ContinueRemoveBatchLinksFromDomain;
use App\Jobs\RemoveBatchLinksFromDomain;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\BatchLinkRemoval;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\Link;
use App\Models\User;
use App\Services\DeleteRemoteBatchLinkByUrl;
use App\Services\FinalizeBatchLinkRemoval;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BatchRemoveLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_remove_links_refuses_incomplete_batch(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $batch->forceFill(['completed_at' => null])->save();

        $this->actingAs($user)
            ->from(route('admin.batches.analysis', ['batch' => $batch, 'tab' => 'links']))
            ->post(route('admin.batches.remove-links', $batch), [
                'link_ids' => [$link->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'warning');

        $this->assertNull($batch->fresh()->deletion_status);
    }

    public function test_remove_links_dispatches_one_job_per_domain_on_batch_deletion_queue(): void
    {
        Queue::fake();
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();

        $this->actingAs($user)
            ->post(route('admin.batches.remove-links', $batch), [
                'link_ids' => [$link->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertSame('removing_links', $batch->fresh()->deletion_status);
        $this->assertSame(2, BatchLinkRemoval::query()->where('batch_id', $batch->id)->count());

        Queue::assertPushed(RemoveBatchLinksFromDomain::class, 2);
        Queue::assertPushed(RemoveBatchLinksFromDomain::class, function (RemoveBatchLinksFromDomain $job) use ($batch, $domainA): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domainA->id
                && $job->queue === 'batch-deletion';
        });
        Queue::assertPushed(RemoveBatchLinksFromDomain::class, function (RemoveBatchLinksFromDomain $job) use ($batch, $domainB): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domainB->id
                && $job->queue === 'batch-deletion';
        });
    }

    public function test_remove_links_skips_domains_with_zero_completed_links(): void
    {
        Queue::fake();
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();

        BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domainB->id)
            ->update([
                'completed_links' => 0,
                'failed_links' => 1,
            ]);

        $batch->forceFill([
            'success_count' => 1,
            'failed_count' => 1,
            'processed_count' => 2,
        ])->save();

        $this->actingAs($user)
            ->post(route('admin.batches.remove-links', $batch), [
                'link_ids' => [$link->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertSame('removing_links', $batch->fresh()->deletion_status);
        $this->assertSame(1, BatchLinkRemoval::query()->where('batch_id', $batch->id)->count());
        $this->assertDatabaseHas('batch_link_removals', [
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domainA->id,
        ]);
        $this->assertDatabaseMissing('batch_link_removals', [
            'batch_id' => $batch->id,
            'domain_id' => $domainB->id,
        ]);

        Queue::assertPushed(RemoveBatchLinksFromDomain::class, 1);
        Queue::assertPushed(RemoveBatchLinksFromDomain::class, function (RemoveBatchLinksFromDomain $job) use ($batch, $domainA): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domainA->id;
        });
    }

    public function test_remove_links_deletes_locally_when_no_domain_had_success(): void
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
            ->post(route('admin.batches.remove-links', $batch), [
                'link_ids' => [$link->id],
            ])
            ->assertRedirect(route('admin.batches.index'))
            ->assertSessionHas('toast.type', 'success');

        Queue::assertNotPushed(RemoveBatchLinksFromDomain::class);
        $this->assertDatabaseCount('batches', 0);
        $this->assertDatabaseCount('links', 0);
        $this->assertDatabaseCount('batch_link_removals', 0);
    }

    public function test_remove_links_local_only_keeps_batch_when_other_links_remain(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $keep = Link::factory()->create([
            'batch_id' => $batch->id,
            'user_id' => $user->id,
            'keyword' => 'keep',
            'link' => 'https://example.test/keep',
            'chunk_id' => 1,
        ]);

        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'total_links' => 2,
            'completed_links' => 0,
            'failed_links' => 2,
        ]);
        $batch->forceFill([
            'total_links' => 2,
            'success_count' => 0,
            'failed_count' => 2,
            'processed_count' => 2,
        ])->save();

        Queue::fake();

        $this->actingAs($user)
            ->post(route('admin.batches.remove-links', $batch), [
                'link_ids' => [$link->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        Queue::assertNotPushed(RemoveBatchLinksFromDomain::class);
        $this->assertDatabaseMissing('links', ['id' => $link->id]);
        $this->assertDatabaseHas('links', ['id' => $keep->id]);
        $this->assertDatabaseHas('batches', [
            'id' => $batch->id,
            'total_links' => 1,
            'deletion_status' => null,
        ]);
        $this->assertDatabaseHas('batch_domains', [
            'batch_id' => $batch->id,
            'total_links' => 1,
            'completed_links' => 0,
            'failed_links' => 1,
        ]);
    }

    public function test_skip_failed_domain_still_decrements_its_counters_after_remote_success(): void
    {
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();

        BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domainB->id)
            ->update([
                'completed_links' => 0,
                'failed_links' => 1,
            ]);

        $batch->forceFill([
            'deletion_status' => 'removing_links',
            'success_count' => 1,
            'failed_count' => 1,
            'processed_count' => 2,
        ])->save();

        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domainA->id,
            'status' => 'pending',
            'attempts' => 0,
        ]);

        Http::fake([
            'https://site-a.test/api/hidden-links/by-url' => Http::response([
                'status' => true,
                'deleted_count' => 1,
                'url' => $link->link,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domainA->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($link): bool {
            return $request->url() === 'https://site-a.test/api/hidden-links/by-url'
                && $request['urls'] === [$link->link];
        });
        $this->assertDatabaseCount('batches', 0);
        $this->assertDatabaseCount('links', 0);
    }

    public function test_job_sends_all_pending_urls_in_one_request_per_domain(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'name' => 'site-a.test',
            'api_url' => 'https://site-a.test/api/status',
            'api_key' => 'key-a',
        ]);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Bulk urls batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $batch->forceFill([
            'completed_at' => now(),
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
            'total_links' => 2,
            'deletion_status' => 'removing_links',
        ])->save();

        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'completed_links' => 2,
            'failed_links' => 0,
            'total_links' => 2,
            'completed_at' => now(),
        ]);

        $links = Link::query()->where('batch_id', $batch->id)->orderBy('id')->get();
        $this->assertCount(2, $links);

        foreach ($links as $link) {
            BatchLinkRemoval::query()->create([
                'batch_id' => $batch->id,
                'link_id' => $link->id,
                'domain_id' => $domain->id,
                'status' => 'pending',
                'attempts' => 0,
            ]);
        }

        Http::fake([
            'https://site-a.test/api/hidden-links/by-url' => Http::response([
                'status' => true,
                'deleted_count' => 2,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($links): bool {
            $urls = $request['urls'] ?? null;

            if (! is_array($urls)) {
                return false;
            }

            $expected = $links->pluck('link')->all();
            sort($urls);
            sort($expected);

            return $request->url() === 'https://site-a.test/api/hidden-links/by-url'
                && $urls === $expected;
        });

        $this->assertDatabaseCount('batches', 0);
        $this->assertDatabaseCount('links', 0);
    }

    public function test_soft_failure_bumps_all_chunk_rows_and_schedules_continue(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'name' => 'site-a.test',
            'api_url' => 'https://site-a.test/api/status',
            'api_key' => 'key-a',
        ]);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Soft fail bulk',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();
        $batch->forceFill([
            'completed_at' => now(),
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
            'total_links' => 2,
            'deletion_status' => 'removing_links',
        ])->save();

        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'completed_links' => 2,
            'failed_links' => 0,
            'total_links' => 2,
            'completed_at' => now(),
        ]);

        $links = Link::query()->where('batch_id', $batch->id)->orderBy('id')->get();

        foreach ($links as $link) {
            BatchLinkRemoval::query()->create([
                'batch_id' => $batch->id,
                'link_id' => $link->id,
                'domain_id' => $domain->id,
                'status' => 'pending',
                'attempts' => 0,
            ]);
        }

        Http::fake([
            'https://site-a.test/api/hidden-links/by-url' => Http::response(['message' => 'Server error'], 500),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertSentCount(1);
        Queue::assertPushed(ContinueRemoveBatchLinksFromDomain::class, 1);
        Queue::assertPushed(ContinueRemoveBatchLinksFromDomain::class, function (ContinueRemoveBatchLinksFromDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id
                && $job->delay !== null
                && $job->delay->getTimestamp() >= now()->addSeconds(55)->getTimestamp();
        });

        foreach (BatchLinkRemoval::query()->where('batch_id', $batch->id)->get() as $row) {
            $this->assertSame('pending', $row->status);
            $this->assertSame(1, (int) $row->attempts);
            $this->assertNotNull($row->last_error);
            $this->assertNotNull($row->next_attempt_at);
        }

        $this->assertSame('removing_links', $batch->fresh()->deletion_status);
        $this->assertDatabaseCount('links', 2);
    }

    public function test_host_pressure_schedules_continue_after_thirty_minutes(): void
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

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-url' => Http::response(['message' => 'Too many requests'], 429),
        ]);
        $this->bindPublicHostResolver();
        Queue::fake();

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        $row = BatchLinkRemoval::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNotNull($row->next_attempt_at);
        $this->assertTrue(
            $row->next_attempt_at->greaterThanOrEqualTo(now()->addSeconds(1790)),
        );

        Queue::assertPushed(ContinueRemoveBatchLinksFromDomain::class, function (ContinueRemoveBatchLinksFromDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id
                && $job->delay !== null
                && $job->delay->getTimestamp() >= now()->addSeconds(1790)->getTimestamp();
        });
    }

    public function test_third_soft_failure_marks_row_failed_permanently(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 2,
        ]);

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-url' => Http::response(['message' => 'Loop detected'], 508),
        ]);
        $this->bindPublicHostResolver();
        Queue::fake();

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        $row = BatchLinkRemoval::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $row->status);
        $this->assertSame(3, (int) $row->attempts);
        $this->assertNull($row->next_attempt_at);
        $this->assertSame('removing_links_failed', $batch->fresh()->deletion_status);
        Queue::assertNotPushed(ContinueRemoveBatchLinksFromDomain::class);
    }

    public function test_422_is_permanent_without_continue(): void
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

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-url' => Http::response(['message' => 'Unprocessable'], 422),
        ]);
        $this->bindPublicHostResolver();
        Queue::fake();

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        $row = BatchLinkRemoval::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNull($row->next_attempt_at);
        $this->assertSame('removing_links_failed', $batch->fresh()->deletion_status);
        Queue::assertNotPushed(ContinueRemoveBatchLinksFromDomain::class);
    }

    public function test_job_deletes_local_link_after_all_domains_succeed(): void
    {
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();
        $keep = Link::factory()->create([
            'batch_id' => $batch->id,
            'user_id' => $user->id,
            'keyword' => 'keep',
            'link' => 'https://example.test/keep',
            'chunk_id' => 1,
        ]);
        $batch->forceFill(['total_links' => 2])->save();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'total_links' => 2,
            'completed_links' => 2,
        ]);

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        foreach ([$domainA->id, $domainB->id] as $domainId) {
            BatchLinkRemoval::query()->create([
                'batch_id' => $batch->id,
                'link_id' => $link->id,
                'domain_id' => $domainId,
                'status' => 'pending',
                'attempts' => 0,
            ]);
        }

        Http::fake([
            'https://site-a.test/api/hidden-links/by-url' => Http::response([
                'status' => true,
                'deleted_count' => 1,
                'url' => $link->link,
            ], 200),
            'https://site-b.test/api/hidden-links/by-url' => Http::response([
                'status' => true,
                'deleted_count' => 1,
                'url' => $link->link,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domainA->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));
        $this->assertDatabaseHas('links', ['id' => $link->id]);
        Http::assertSent(function ($request) use ($link): bool {
            return $request->url() === 'https://site-a.test/api/hidden-links/by-url'
                && $request['urls'] === [$link->link];
        });

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domainB->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        $this->assertDatabaseMissing('links', ['id' => $link->id]);
        $this->assertDatabaseHas('links', ['id' => $keep->id]);
        $this->assertDatabaseHas('batches', [
            'id' => $batch->id,
            'total_links' => 1,
            'deletion_status' => null,
        ]);
    }

    public function test_removing_last_link_deletes_batch(): void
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

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-url' => Http::response([
                'status' => true,
                'deleted_count' => 1,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertSent(function ($request) use ($link): bool {
            return $request->url() === 'https://aangankrafts.shop/api/hidden-links/by-url'
                && $request['urls'] === [$link->link];
        });
        $this->assertDatabaseCount('batches', 0);
        $this->assertDatabaseCount('links', 0);
    }

    public function test_permanent_failure_marks_removing_links_failed(): void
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

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-url' => Http::response(['message' => 'Unauthorized'], 401),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertSent(function ($request) use ($link): bool {
            return $request->url() === 'https://aangankrafts.shop/api/hidden-links/by-url'
                && $request['urls'] === [$link->link];
        });

        $row = BatchLinkRemoval::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $row->status);
        $this->assertSame('removing_links_failed', $batch->fresh()->deletion_status);
        $this->assertDatabaseHas('links', ['id' => $link->id]);
    }

    public function test_finalize_decrements_failed_links_when_completed_is_zero(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'total_links' => 1,
            'completed_links' => 0,
            'failed_links' => 1,
        ]);
        $batch->forceFill([
            'deletion_status' => 'removing_links',
            'success_count' => 0,
            'failed_count' => 1,
            'processed_count' => 1,
        ])->save();
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 0,
        ]);

        Http::fake([
            'https://aangankrafts.shop/api/hidden-links/by-url' => Http::response([
                'status' => true,
                'deleted_count' => 0,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        $this->assertDatabaseCount('batches', 0);
    }

    public function test_job_does_not_auto_retry_failed_rows_without_retry_action(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $link->id,
            'domain_id' => $domain->id,
            'status' => 'failed',
            'attempts' => 1,
            'last_error' => 'Invalid API key.',
        ]);

        Http::fake();
        $this->bindPublicHostResolver();

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertNothingSent();
        $this->assertSame('failed', BatchLinkRemoval::query()->where('batch_id', $batch->id)->value('status'));
        $this->assertSame('removing_links_failed', $batch->fresh()->deletion_status);
    }

    public function test_cancel_clears_removals_and_job_noops(): void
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
            ->postJson(route('admin.batches.cancel-remote-delete', $batch))
            ->assertOk()
            ->assertJsonPath('message', 'Link removal cancelled. Already-wiped remote sites are not restored.');

        $this->assertNull($batch->fresh()->deletion_status);
        $this->assertSame(0, BatchLinkRemoval::query()->where('batch_id', $batch->id)->count());

        Http::fake();
        $this->bindPublicHostResolver();

        (new RemoveBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteBatchLinkByUrl::class), app(FinalizeBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertNothingSent();
        $this->assertDatabaseHas('links', ['id' => $link->id]);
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
            'name' => 'Remove links batch',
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
            'name' => 'Two site link batch',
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

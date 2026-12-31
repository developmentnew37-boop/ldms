<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\ContinueRemoveWpBatchLinksFromDomain;
use App\Jobs\RemoveWpBatchLinksFromDomain;
use App\Models\User;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpBatchLinkRemoval;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Models\WpLink;
use App\Services\DeleteRemoteWpBatchLinkByUrl;
use App\Services\FinalizeWpBatchLinkRemoval;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WpBatchRemoveLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_remove_links_refuses_incomplete_batch(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $batch->forceFill(['completed_at' => null])->save();

        $this->actingAs($user)
            ->from(route('admin.wp-batches.analysis', ['batch' => $batch, 'tab' => 'links']))
            ->post(route('admin.wp-batches.remove-links', $batch), [
                'link_ids' => [$link->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'warning');

        $this->assertNull($batch->fresh()->deletion_status);
    }

    public function test_remove_links_dispatches_one_job_per_domain_on_wp_deletion_queue(): void
    {
        Queue::fake();
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();

        $this->actingAs($user)
            ->post(route('admin.wp-batches.remove-links', $batch), [
                'link_ids' => [$link->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertSame('removing_links', $batch->fresh()->deletion_status);
        $this->assertSame(2, WpBatchLinkRemoval::query()->where('wp_batch_id', $batch->id)->count());

        Queue::assertPushed(RemoveWpBatchLinksFromDomain::class, 2);
        Queue::assertPushed(RemoveWpBatchLinksFromDomain::class, function (RemoveWpBatchLinksFromDomain $job) use ($batch, $domainA): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domainA->id
                && $job->queue === 'wp-deletion';
        });
        Queue::assertPushed(RemoveWpBatchLinksFromDomain::class, function (RemoveWpBatchLinksFromDomain $job) use ($batch, $domainB): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domainB->id
                && $job->queue === 'wp-deletion';
        });
    }

    public function test_remove_links_skips_domains_with_zero_completed_links(): void
    {
        Queue::fake();
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();

        WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $domainB->id)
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
            ->post(route('admin.wp-batches.remove-links', $batch), [
                'link_ids' => [$link->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        $this->assertSame('removing_links', $batch->fresh()->deletion_status);
        $this->assertSame(1, WpBatchLinkRemoval::query()->where('wp_batch_id', $batch->id)->count());
        $this->assertDatabaseHas('wp_batch_link_removals', [
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domainA->id,
        ]);
        $this->assertDatabaseMissing('wp_batch_link_removals', [
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $domainB->id,
        ]);

        Queue::assertPushed(RemoveWpBatchLinksFromDomain::class, 1);
        Queue::assertPushed(RemoveWpBatchLinksFromDomain::class, function (RemoveWpBatchLinksFromDomain $job) use ($batch, $domainA): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domainA->id;
        });
    }

    public function test_remove_links_deletes_locally_when_no_domain_had_success(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();

        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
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
            ->post(route('admin.wp-batches.remove-links', $batch), [
                'link_ids' => [$link->id],
            ])
            ->assertRedirect(route('admin.wp-batches.index'))
            ->assertSessionHas('toast.type', 'success');

        Queue::assertNotPushed(RemoveWpBatchLinksFromDomain::class);
        $this->assertDatabaseCount('wp_batches', 0);
        $this->assertDatabaseCount('wp_links', 0);
        $this->assertDatabaseCount('wp_batch_link_removals', 0);
    }

    public function test_remove_links_local_only_keeps_batch_when_other_links_remain(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $keep = WpLink::factory()->create([
            'wp_batch_id' => $batch->id,
            'user_id' => $user->id,
            'keyword' => 'keep',
            'link' => 'https://example.test/keep',
            'chunk_id' => 1,
        ]);

        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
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
            ->post(route('admin.wp-batches.remove-links', $batch), [
                'link_ids' => [$link->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'success');

        Queue::assertNotPushed(RemoveWpBatchLinksFromDomain::class);
        $this->assertDatabaseMissing('wp_links', ['id' => $link->id]);
        $this->assertDatabaseHas('wp_links', ['id' => $keep->id]);
        $this->assertDatabaseHas('wp_batches', [
            'id' => $batch->id,
            'total_links' => 1,
            'deletion_status' => null,
        ]);
        $this->assertDatabaseHas('wp_batch_domains', [
            'wp_batch_id' => $batch->id,
            'total_links' => 1,
            'completed_links' => 0,
            'failed_links' => 1,
        ]);
    }

    public function test_skip_failed_domain_still_decrements_its_counters_after_remote_success(): void
    {
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();

        WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $domainB->id)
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

        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domainA->id,
            'status' => 'pending',
            'attempts' => 0,
        ]);

        Http::fake([
            'https://site-a.test/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url' => Http::response([
                'status' => true,
                'deleted_count' => 1,
                'url' => $link->link,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domainA->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($link): bool {
            return $request->url() === 'https://site-a.test/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url'
                && $request['urls'] === [$link->link];
        });
        $this->assertDatabaseCount('wp_batches', 0);
        $this->assertDatabaseCount('wp_links', 0);
    }

    public function test_job_sends_all_pending_urls_in_one_request_per_domain(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'name' => 'site-a.test',
            'api_url' => 'https://site-a.test/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'key-a',
        ]);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Bulk urls batch',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batch->forceFill([
            'completed_at' => now(),
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
            'total_links' => 2,
            'deletion_status' => 'removing_links',
        ])->save();

        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'completed_links' => 2,
            'failed_links' => 0,
            'total_links' => 2,
            'completed_at' => now(),
        ]);

        $links = WpLink::query()->where('wp_batch_id', $batch->id)->orderBy('id')->get();
        $this->assertCount(2, $links);

        foreach ($links as $link) {
            WpBatchLinkRemoval::query()->create([
                'wp_batch_id' => $batch->id,
                'wp_link_id' => $link->id,
                'wp_domain_id' => $domain->id,
                'status' => 'pending',
                'attempts' => 0,
            ]);
        }

        Http::fake([
            'https://site-a.test/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url' => Http::response([
                'status' => true,
                'deleted_count' => 2,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($links): bool {
            $urls = $request['urls'] ?? null;

            if (! is_array($urls)) {
                return false;
            }

            $expected = $links->pluck('link')->all();
            sort($urls);
            sort($expected);

            return $request->url() === 'https://site-a.test/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url'
                && $urls === $expected;
        });

        $this->assertDatabaseCount('wp_batches', 0);
        $this->assertDatabaseCount('wp_links', 0);
    }

    public function test_soft_failure_bumps_all_chunk_rows_and_schedules_continue(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'name' => 'site-a.test',
            'api_url' => 'https://site-a.test/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'key-a',
        ]);

        Queue::fake();

        $this->actingAs($user)->postJson(route('admin.wp-batches.store'), [
            'name' => 'Soft fail bulk',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $batch = WpBatch::query()->firstOrFail();
        $batch->forceFill([
            'completed_at' => now(),
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
            'total_links' => 2,
            'deletion_status' => 'removing_links',
        ])->save();

        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'completed_links' => 2,
            'failed_links' => 0,
            'total_links' => 2,
            'completed_at' => now(),
        ]);

        $links = WpLink::query()->where('wp_batch_id', $batch->id)->orderBy('id')->get();

        foreach ($links as $link) {
            WpBatchLinkRemoval::query()->create([
                'wp_batch_id' => $batch->id,
                'wp_link_id' => $link->id,
                'wp_domain_id' => $domain->id,
                'status' => 'pending',
                'attempts' => 0,
            ]);
        }

        Http::fake([
            'https://site-a.test/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url' => Http::response(['message' => 'Server error'], 500),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertSentCount(1);
        Queue::assertPushed(ContinueRemoveWpBatchLinksFromDomain::class, 1);
        Queue::assertPushed(ContinueRemoveWpBatchLinksFromDomain::class, function (ContinueRemoveWpBatchLinksFromDomain $job) use ($batch, $domain): bool {
            return $job->batchId === (int) $batch->id
                && $job->domainId === (int) $domain->id
                && $job->delay !== null
                && $job->delay->getTimestamp() >= now()->addSeconds(55)->getTimestamp();
        });

        foreach (WpBatchLinkRemoval::query()->where('wp_batch_id', $batch->id)->get() as $row) {
            $this->assertSame('pending', $row->status);
            $this->assertSame(1, (int) $row->attempts);
            $this->assertNotNull($row->last_error);
            $this->assertNotNull($row->next_attempt_at);
        }

        $this->assertSame('removing_links', $batch->fresh()->deletion_status);
        $this->assertDatabaseCount('wp_links', 2);
    }

    public function test_host_pressure_schedules_continue_after_thirty_minutes(): void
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

        Http::fake([
            'https://aangankrafts.shop/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url' => Http::response(['message' => 'Too many requests'], 429),
        ]);
        $this->bindPublicHostResolver();
        Queue::fake();

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        $row = WpBatchLinkRemoval::query()->where('wp_batch_id', $batch->id)->firstOrFail();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNotNull($row->next_attempt_at);
        $this->assertTrue(
            $row->next_attempt_at->greaterThanOrEqualTo(now()->addSeconds(1790)),
        );

        Queue::assertPushed(ContinueRemoveWpBatchLinksFromDomain::class, function (ContinueRemoveWpBatchLinksFromDomain $job) use ($batch, $domain): bool {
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
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 2,
        ]);

        Http::fake([
            'https://aangankrafts.shop/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url' => Http::response(['message' => 'Loop detected'], 508),
        ]);
        $this->bindPublicHostResolver();
        Queue::fake();

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        $row = WpBatchLinkRemoval::query()->where('wp_batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $row->status);
        $this->assertSame(3, (int) $row->attempts);
        $this->assertNull($row->next_attempt_at);
        $this->assertSame('removing_links_failed', $batch->fresh()->deletion_status);
        Queue::assertNotPushed(ContinueRemoveWpBatchLinksFromDomain::class);
    }

    public function test_422_is_permanent_without_continue(): void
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

        Http::fake([
            'https://aangankrafts.shop/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url' => Http::response(['message' => 'Unprocessable'], 422),
        ]);
        $this->bindPublicHostResolver();
        Queue::fake();

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        $row = WpBatchLinkRemoval::query()->where('wp_batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNull($row->next_attempt_at);
        $this->assertSame('removing_links_failed', $batch->fresh()->deletion_status);
        Queue::assertNotPushed(ContinueRemoveWpBatchLinksFromDomain::class);
    }

    public function test_job_deletes_local_link_after_all_domains_succeed(): void
    {
        [$user, $batch, $domainA, $link, $domainB] = $this->completedBatchWithTwoDomainsAndLink();
        $keep = WpLink::factory()->create([
            'wp_batch_id' => $batch->id,
            'user_id' => $user->id,
            'keyword' => 'keep',
            'link' => 'https://example.test/keep',
            'chunk_id' => 1,
        ]);
        $batch->forceFill(['total_links' => 2])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'total_links' => 2,
            'completed_links' => 2,
        ]);

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        foreach ([$domainA->id, $domainB->id] as $domainId) {
            WpBatchLinkRemoval::query()->create([
                'wp_batch_id' => $batch->id,
                'wp_link_id' => $link->id,
                'wp_domain_id' => $domainId,
                'status' => 'pending',
                'attempts' => 0,
            ]);
        }

        Http::fake([
            'https://site-a.test/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url' => Http::response([
                'status' => true,
                'deleted_count' => 1,
                'url' => $link->link,
            ], 200),
            'https://site-b.test/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url' => Http::response([
                'status' => true,
                'deleted_count' => 1,
                'url' => $link->link,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domainA->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));
        $this->assertDatabaseHas('wp_links', ['id' => $link->id]);
        Http::assertSent(function ($request) use ($link): bool {
            return $request->url() === 'https://site-a.test/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url'
                && $request['urls'] === [$link->link];
        });

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domainB->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        $this->assertDatabaseMissing('wp_links', ['id' => $link->id]);
        $this->assertDatabaseHas('wp_links', ['id' => $keep->id]);
        $this->assertDatabaseHas('wp_batches', [
            'id' => $batch->id,
            'total_links' => 1,
            'deletion_status' => null,
        ]);
    }

    public function test_removing_last_link_deletes_batch(): void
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

        Http::fake([
            'https://aangankrafts.shop/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url' => Http::response([
                'status' => true,
                'deleted_count' => 1,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertSent(function ($request) use ($link): bool {
            return $request->url() === 'https://aangankrafts.shop/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url'
                && $request['urls'] === [$link->link];
        });
        $this->assertDatabaseCount('wp_batches', 0);
        $this->assertDatabaseCount('wp_links', 0);
    }

    public function test_permanent_failure_marks_removing_links_failed(): void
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

        Http::fake([
            'https://aangankrafts.shop/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url' => Http::response(['message' => 'Unauthorized'], 401),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertSent(function ($request) use ($link): bool {
            return $request->url() === 'https://aangankrafts.shop/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url'
                && $request['urls'] === [$link->link];
        });

        $row = WpBatchLinkRemoval::query()->where('wp_batch_id', $batch->id)->firstOrFail();
        $this->assertSame('failed', $row->status);
        $this->assertSame('removing_links_failed', $batch->fresh()->deletion_status);
        $this->assertDatabaseHas('wp_links', ['id' => $link->id]);
    }

    public function test_finalize_decrements_failed_links_when_completed_is_zero(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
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
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domain->id,
            'status' => 'pending',
            'attempts' => 0,
        ]);

        Http::fake([
            'https://aangankrafts.shop/wp-json/pbn-hidden-link-manager/v1/hidden-links/by-url' => Http::response([
                'status' => true,
                'deleted_count' => 0,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        $this->assertDatabaseCount('wp_batches', 0);
    }

    public function test_job_does_not_auto_retry_failed_rows_without_retry_action(): void
    {
        [$user, $batch, $domain, $link] = $this->completedBatchWithLink();
        $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        WpBatchLinkRemoval::query()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $link->id,
            'wp_domain_id' => $domain->id,
            'status' => 'failed',
            'attempts' => 1,
            'last_error' => 'Invalid API key.',
        ]);

        Http::fake();
        $this->bindPublicHostResolver();

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertNothingSent();
        $this->assertSame('failed', WpBatchLinkRemoval::query()->where('wp_batch_id', $batch->id)->value('status'));
        $this->assertSame('removing_links_failed', $batch->fresh()->deletion_status);
    }

    public function test_cancel_clears_removals_and_job_noops(): void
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
            ->postJson(route('admin.wp-batches.cancel-remote-delete', $batch))
            ->assertOk()
            ->assertJsonPath('message', 'Link removal cancelled. Already-wiped remote sites are not restored.');

        $this->assertNull($batch->fresh()->deletion_status);
        $this->assertSame(0, WpBatchLinkRemoval::query()->where('wp_batch_id', $batch->id)->count());

        Http::fake();
        $this->bindPublicHostResolver();

        (new RemoveWpBatchLinksFromDomain((int) $batch->id, (int) $domain->id))
            ->handle(app(DeleteRemoteWpBatchLinkByUrl::class), app(FinalizeWpBatchLinkRemoval::class), app(RemoteBatchIdCollision::class));

        Http::assertNothingSent();
        $this->assertDatabaseHas('wp_links', ['id' => $link->id]);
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
            'name' => 'Remove links batch',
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
            'name' => 'Two site link batch',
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

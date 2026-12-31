<?php

namespace Tests\Feature;

use App\Domains\HostResolver;
use App\Jobs\DeleteBatchFromDomain;
use App\Jobs\DeleteCampaignFromSite;
use App\Jobs\RemoveCampaignLinksFromSite;
use App\Jobs\UpdateCampaignLinkOnSite;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\Campaign;
use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\CampaignLink;
use App\Models\CampaignLinkRemoval;
use App\Models\CampaignLinkUpdate;
use App\Models\CampaignSite;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Services\DeleteRemoteBatchLinks;
use App\Services\DeleteRemoteCampaignLinks;
use App\Services\SyncBatchDeletionWave;
use App\Services\SyncCampaignDeletionWave;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignRemoteDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_remote_delete_sends_the_campaign_id_as_batch_id(): void
    {
        [$user, $campaign, $domain] = $this->completedCampaign();
        $campaign->forceFill(['deletion_status' => 'deleting_remote'])->save();
        CampaignSite::query()->where('campaign_id', $campaign->id)->update([
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
            'remote_deleted_count' => 0,
            'remote_delete_attempts' => 0,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://campaign.example.test/api/hidden-links/by-batch-id' => Http::response([
                'status' => true,
                'deleted_count' => 1,
                'batch_id' => $campaign->id,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new DeleteCampaignFromSite((int) $campaign->id, (int) $domain->id))
            ->handle(
                app(DeleteRemoteCampaignLinks::class),
                app(SyncCampaignDeletionWave::class),
                app(RemoteBatchIdCollision::class),
            );

        Http::assertSent(function ($request) use ($campaign): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://campaign.example.test/api/hidden-links/by-batch-id'
                && $request['batch_id'] === $campaign->id;
        });

        $this->assertDatabaseCount('campaigns', 0);
        $this->assertDatabaseCount('campaign_sites', 0);
    }

    public function test_full_wipe_cancel_clears_succeeded_and_failed_site_remote_delete_state(): void
    {
        [$user, $campaign] = $this->completedSplitCampaign();
        $campaign->forceFill(['deletion_status' => 'remote_failed'])->save();
        $sites = CampaignSite::query()->where('campaign_id', $campaign->id)->orderBy('id')->get();

        $sites[0]->forceFill([
            'remote_delete_status' => 'succeeded',
            'remote_delete_expected' => 1,
            'remote_deleted_count' => 1,
            'remote_delete_attempts' => 1,
            'remote_delete_error' => null,
            'remote_deleted_at' => now(),
            'next_attempt_at' => null,
        ])->save();
        $sites[1]->forceFill([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_deleted_count' => 0,
            'remote_delete_attempts' => 5,
            'remote_delete_error' => 'Remote delete attempts exhausted.',
            'remote_deleted_at' => null,
            'next_attempt_at' => now()->addMinute(),
        ])->save();

        $this->actingAs($user)
            ->postJson(route('admin.campaigns.cancel-remote-delete', $campaign))
            ->assertOk()
            ->assertJsonPath('message', 'Remote deletion cancelled.')
            ->assertJsonPath('campaign.deletion_status', null)
            ->assertJsonPath('campaign.remote_delete', null);

        foreach (CampaignSite::query()->where('campaign_id', $campaign->id)->get() as $site) {
            $this->assertNull($site->remote_delete_status);
            $this->assertSame(0, (int) $site->remote_delete_expected);
            $this->assertSame(0, (int) $site->remote_deleted_count);
            $this->assertSame(0, (int) $site->remote_delete_attempts);
            $this->assertNull($site->remote_delete_error);
            $this->assertNull($site->remote_deleted_at);
            $this->assertNull($site->next_attempt_at);
        }
    }

    public function test_campaign_wipe_retry_resets_exhausted_attempts_and_lets_the_job_run(): void
    {
        Queue::fake();
        [$user, $campaign, $domain] = $this->completedCampaign();
        $campaign->forceFill(['deletion_status' => 'remote_failed'])->save();
        CampaignSite::query()->where('campaign_id', $campaign->id)->update([
            'remote_delete_status' => 'failed',
            'remote_delete_expected' => 1,
            'remote_deleted_count' => 0,
            'remote_delete_attempts' => 5,
            'remote_delete_error' => 'Remote delete attempts exhausted.',
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.campaigns.retry-remote-delete', $campaign))
            ->assertOk()
            ->assertJsonPath('campaign.deletion_status', 'deleting_remote');

        $site = CampaignSite::query()->where('campaign_id', $campaign->id)->firstOrFail();
        $this->assertSame('pending', $site->remote_delete_status);
        $this->assertSame(0, (int) $site->remote_delete_attempts);
        $this->assertNull($site->remote_delete_error);

        Queue::assertPushed(DeleteCampaignFromSite::class, function (DeleteCampaignFromSite $job) use ($campaign, $domain): bool {
            return $job->campaignId === (int) $campaign->id
                && $job->domainId === (int) $domain->id
                && $job->queue === 'campaign-deletion';
        });

        Http::preventStrayRequests();
        Http::fake([
            'https://campaign.example.test/api/hidden-links/by-batch-id' => Http::response([
                'status' => true,
                'deleted_count' => 1,
                'batch_id' => $campaign->id,
            ], 200),
        ]);
        $this->bindPublicHostResolver();

        (new DeleteCampaignFromSite((int) $campaign->id, (int) $domain->id))
            ->handle(
                app(DeleteRemoteCampaignLinks::class),
                app(SyncCampaignDeletionWave::class),
                app(RemoteBatchIdCollision::class),
            );

        Http::assertSent(function ($request) use ($campaign): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://campaign.example.test/api/hidden-links/by-batch-id'
                && $request['batch_id'] === $campaign->id;
        });
        $this->assertDatabaseMissing('campaign_sites', [
            'campaign_id' => $campaign->id,
            'remote_delete_error' => 'Remote delete attempts exhausted.',
        ]);
        $this->assertDatabaseCount('campaigns', 0);
    }

    public function test_selected_link_remove_runs_only_on_assigned_sites(): void
    {
        Queue::fake();
        [$user, $campaign] = $this->completedSplitCampaign();
        $link = CampaignLink::query()->where('campaign_id', $campaign->id)->orderBy('id')->firstOrFail();
        $assignedSiteIds = array_map(
            fn (array $entry): int => (int) $entry['site_id'],
            $link->assigned_sites,
        );
        $assignedDomainIds = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('id', $assignedSiteIds)
            ->orderBy('campaign_domain_id')
            ->pluck('campaign_domain_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $unassignedDomainIds = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->whereNotIn('campaign_domain_id', $assignedDomainIds)
            ->pluck('campaign_domain_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->assertNotSame([], $assignedDomainIds);
        $this->assertNotSame([], $unassignedDomainIds);

        $this->actingAs($user)
            ->from(route('admin.campaigns.analysis', ['campaign' => $campaign, 'tab' => 'links']))
            ->post(route('admin.campaigns.remove-links', $campaign), [
                'link_ids' => [$link->id],
            ])
            ->assertRedirect();

        $this->assertSame(
            $assignedDomainIds,
            CampaignLinkRemoval::query()
                ->where('campaign_link_id', $link->id)
                ->orderBy('campaign_domain_id')
                ->pluck('campaign_domain_id')
                ->map(fn ($id): int => (int) $id)
                ->all(),
        );

        Queue::assertPushed(RemoveCampaignLinksFromSite::class, count($assignedDomainIds));
        Queue::assertPushed(RemoveCampaignLinksFromSite::class, function (RemoveCampaignLinksFromSite $job) use ($campaign, $assignedDomainIds): bool {
            return $job->campaignId === (int) $campaign->id
                && in_array($job->domainId, $assignedDomainIds, true)
                && $job->queue === 'campaign-deletion';
        });
        Queue::assertNotPushed(RemoveCampaignLinksFromSite::class, function (RemoveCampaignLinksFromSite $job) use ($unassignedDomainIds): bool {
            return in_array($job->domainId, $unassignedDomainIds, true);
        });
    }

    public function test_selected_link_update_runs_only_on_assigned_sites(): void
    {
        Queue::fake();
        [$user, $campaign] = $this->completedSplitCampaign();
        $link = CampaignLink::query()->where('campaign_id', $campaign->id)->orderBy('id')->firstOrFail();
        $assignedSiteIds = array_map(
            fn (array $entry): int => (int) $entry['site_id'],
            $link->assigned_sites,
        );
        $assignedDomainIds = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('id', $assignedSiteIds)
            ->orderBy('campaign_domain_id')
            ->pluck('campaign_domain_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $unassignedDomainIds = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->whereNotIn('campaign_domain_id', $assignedDomainIds)
            ->pluck('campaign_domain_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->actingAs($user)
            ->from(route('admin.campaigns.analysis', ['campaign' => $campaign, 'tab' => 'links']))
            ->post(route('admin.campaigns.update-link', $campaign), [
                'link_id' => $link->id,
                'updated_url' => 'https://example.test/updated',
            ])
            ->assertRedirect();

        $this->assertSame(
            $assignedDomainIds,
            CampaignLinkUpdate::query()
                ->where('campaign_link_id', $link->id)
                ->orderBy('campaign_domain_id')
                ->pluck('campaign_domain_id')
                ->map(fn ($id): int => (int) $id)
                ->all(),
        );

        Queue::assertPushed(UpdateCampaignLinkOnSite::class, count($assignedDomainIds));
        Queue::assertNotPushed(UpdateCampaignLinkOnSite::class, function (UpdateCampaignLinkOnSite $job) use ($unassignedDomainIds): bool {
            return in_array($job->domainId, $unassignedDomainIds, true);
        });
    }

    public function test_campaign_url_update_rejects_a_valid_url_longer_than_1000_characters(): void
    {
        Queue::fake();
        [$user, $campaign] = $this->completedSplitCampaign();
        $link = CampaignLink::query()->where('campaign_id', $campaign->id)->orderBy('id')->firstOrFail();
        $updatedUrl = $this->httpsUrlOfLength(1001);

        $this->actingAs($user)
            ->from(route('admin.campaigns.analysis', ['campaign' => $campaign, 'tab' => 'links']))
            ->post(route('admin.campaigns.update-link', $campaign), [
                'link_id' => $link->id,
                'updated_url' => $updatedUrl,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors([
                'updated_url' => 'The updated url field must not be greater than 1000 characters.',
            ]);

        $this->assertSame(0, CampaignLinkUpdate::query()->where('campaign_id', $campaign->id)->count());
        Queue::assertNotPushed(UpdateCampaignLinkOnSite::class);
    }

    public function test_campaign_url_update_accepts_a_valid_1000_character_url(): void
    {
        Queue::fake();
        [$user, $campaign] = $this->completedSplitCampaign();
        $link = CampaignLink::query()->where('campaign_id', $campaign->id)->orderBy('id')->firstOrFail();
        $updatedUrl = $this->httpsUrlOfLength(1000);

        $this->actingAs($user)
            ->from(route('admin.campaigns.analysis', ['campaign' => $campaign, 'tab' => 'links']))
            ->post(route('admin.campaigns.update-link', $campaign), [
                'link_id' => $link->id,
                'updated_url' => $updatedUrl,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(
            [$updatedUrl],
            CampaignLinkUpdate::query()
                ->where('campaign_link_id', $link->id)
                ->pluck('to_url')
                ->unique()
                ->values()
                ->all(),
        );
        Queue::assertPushed(UpdateCampaignLinkOnSite::class);
    }

    public function test_collision_blocks_campaign_remote_wipe(): void
    {
        $user = User::factory()->create();
        [$campaignCategory, $campaignGroup] = $this->campaignDefaults();
        [$category, $group] = $this->batchDefaults();
        $campaignDomain = $this->campaignDomainFor($user, $campaignCategory, $campaignGroup, [
            'name' => 'shared.example.test',
            'api_url' => 'https://shared.example.test/api/status',
        ]);
        $batchDomain = $this->batchDomainFor($user, $category, $group, [
            'name' => 'shared.example.test',
            'api_url' => 'https://shared.example.test/api/status',
        ]);

        $this->insertCampaignWithId(41, $user);
        $this->insertBatchWithId(41, $user);

        $campaign = Campaign::query()->findOrFail(41);
        $campaign->forceFill([
            'completed_at' => now(),
            'deletion_status' => 'deleting_remote',
            'processed_count' => 1,
            'success_count' => 1,
        ])->save();
        CampaignSite::factory()->create([
            'campaign_id' => $campaign->id,
            'campaign_domain_id' => $campaignDomain->id,
            'user_id' => $user->id,
            'total_links' => 1,
            'completed_links' => 1,
            'completed_at' => now(),
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
        ]);
        BatchDomain::factory()->create([
            'batch_id' => 41,
            'domain_id' => $batchDomain->id,
            'user_id' => $user->id,
            'total_links' => 1,
            'completed_links' => 1,
            'completed_at' => now(),
        ]);

        Http::preventStrayRequests();
        Http::fake();
        $this->bindPublicHostResolver();

        (new DeleteCampaignFromSite(41, (int) $campaignDomain->id))
            ->handle(
                app(DeleteRemoteCampaignLinks::class),
                app(SyncCampaignDeletionWave::class),
                app(RemoteBatchIdCollision::class),
            );

        Http::assertNothingSent();
        $site = CampaignSite::query()->where('campaign_id', 41)->firstOrFail();
        $this->assertSame('failed', $site->remote_delete_status);
        $this->assertSame(RemoteBatchIdCollision::MESSAGE, $site->remote_delete_error);
        $this->assertSame('remote_failed', $campaign->fresh()->deletion_status);
    }

    public function test_collision_blocks_link_batch_remote_wipe(): void
    {
        $user = User::factory()->create();
        [$campaignCategory, $campaignGroup] = $this->campaignDefaults();
        [$category, $group] = $this->batchDefaults();
        $campaignDomain = $this->campaignDomainFor($user, $campaignCategory, $campaignGroup, [
            'name' => 'shared.example.test',
            'api_url' => 'https://shared.example.test/api/status',
        ]);
        $batchDomain = $this->batchDomainFor($user, $category, $group, [
            'name' => 'shared.example.test',
            'api_url' => 'https://shared.example.test/api/status',
        ]);

        $this->insertCampaignWithId(42, $user);
        $this->insertBatchWithId(42, $user);

        $batch = Batch::query()->findOrFail(42);
        $batch->forceFill([
            'completed_at' => now(),
            'deletion_status' => 'deleting_remote',
        ])->save();
        BatchDomain::factory()->create([
            'batch_id' => 42,
            'domain_id' => $batchDomain->id,
            'user_id' => $user->id,
            'total_links' => 1,
            'completed_links' => 1,
            'completed_at' => now(),
            'remote_delete_status' => 'pending',
            'remote_delete_expected' => 1,
        ]);
        CampaignSite::factory()->create([
            'campaign_id' => 42,
            'campaign_domain_id' => $campaignDomain->id,
            'user_id' => $user->id,
            'total_links' => 1,
            'completed_links' => 1,
            'completed_at' => now(),
        ]);

        Http::preventStrayRequests();
        Http::fake();
        $this->bindPublicHostResolver();

        (new DeleteBatchFromDomain(42, (int) $batchDomain->id))
            ->handle(
                app(DeleteRemoteBatchLinks::class),
                app(SyncBatchDeletionWave::class),
                app(RemoteBatchIdCollision::class),
            );

        Http::assertNothingSent();
        $row = BatchDomain::query()->where('batch_id', 42)->firstOrFail();
        $this->assertSame('failed', $row->remote_delete_status);
        $this->assertSame(RemoteBatchIdCollision::MESSAGE, $row->remote_delete_error);
    }

    /**
     * @return array{0: User, 1: Campaign, 2: CampaignDomain}
     */
    private function completedCampaign(): array
    {
        Queue::fake();
        [$category, $group] = $this->campaignDefaults();
        $user = User::factory()->create();
        $domain = $this->campaignDomainFor($user, $category, $group);

        $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Wipe campaign',
            'chunksize' => 100,
            'links_per_site' => 1,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $campaign = Campaign::query()->firstOrFail();
        $campaign->forceFill([
            'completed_at' => now(),
            'processed_count' => 1,
            'success_count' => 1,
        ])->save();
        CampaignSite::query()->where('campaign_id', $campaign->id)->update([
            'completed_links' => 1,
            'failed_links' => 0,
            'completed_at' => now(),
        ]);

        return [$user, $campaign->fresh(), $domain];
    }

    /**
     * @return array{0: User, 1: Campaign}
     */
    private function completedSplitCampaign(): array
    {
        Queue::fake();
        [$category, $group] = $this->campaignDefaults();
        $user = User::factory()->create();
        $first = $this->campaignDomainFor($user, $category, $group, [
            'name' => 'one.example.test',
            'api_url' => 'https://one.example.test/api/status',
        ]);
        $second = $this->campaignDomainFor($user, $category, $group, [
            'name' => 'two.example.test',
            'api_url' => 'https://two.example.test/api/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.campaigns.store'), [
            'name' => 'Split campaign',
            'chunksize' => 100,
            'links_per_site' => 1,
            'domain_ids' => [$first->id, $second->id],
            'keywords' => "alpha\nbeta",
            'urls' => "https://example.test/a\nhttps://example.test/b",
        ])->assertCreated();

        $campaign = Campaign::query()->firstOrFail();
        $campaign->forceFill([
            'completed_at' => now(),
            'processed_count' => 2,
            'success_count' => 2,
        ])->save();
        CampaignSite::query()->where('campaign_id', $campaign->id)->update([
            'completed_links' => 1,
            'failed_links' => 0,
            'completed_at' => now(),
        ]);

        return [$user, $campaign->fresh()];
    }

    /**
     * @return array{0: CampaignCategory, 1: CampaignGroup}
     */
    private function campaignDefaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);

        return [
            CampaignCategory::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'campaign-default',
                'is_default' => true,
                'description' => null,
            ]),
            CampaignGroup::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'campaign-default',
                'is_default' => true,
                'description' => null,
                'total_domains' => 0,
            ]),
        ];
    }

    /**
     * @return array{0: Category, 1: Group}
     */
    private function batchDefaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);

        return [
            Category::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'default',
                'is_default' => true,
                'description' => null,
            ]),
            Group::factory()->for($owner)->create([
                'name' => 'Default',
                'slug' => 'default',
                'is_default' => true,
                'description' => null,
                'total_domains' => 0,
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function campaignDomainFor(User $user, CampaignCategory $category, CampaignGroup $group, array $extra = []): CampaignDomain
    {
        return CampaignDomain::factory()->for($user)->create([
            'name' => 'campaign.example.test',
            'api_url' => 'https://campaign.example.test/api/status',
            'api_key' => 'campaign-secret',
            'campaign_category_id' => $category->id,
            'campaign_group_id' => $group->id,
            'notes' => null,
            ...$extra,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function batchDomainFor(User $user, Category $category, Group $group, array $extra = []): Domain
    {
        return Domain::factory()->for($user)->create([
            'name' => 'batch.example.test',
            'api_url' => 'https://batch.example.test/api/status',
            'api_key' => 'batch-secret',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
            ...$extra,
        ]);
    }

    private function insertCampaignWithId(int $id, User $user): void
    {
        DB::insert(
            'insert into campaigns (id, name, slug, chunksize, links_per_site, total_links, total_domains, processed_count, success_count, failed_count, user_id, created_at, updated_at) overriding system value values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, 'Existing campaign', 'existing-campaign-'.$id, 100, 1, 1, 1, 0, 0, 0, $user->id, now(), now()],
        );
    }

    private function insertBatchWithId(int $id, User $user): void
    {
        DB::insert(
            'insert into batches (id, name, slug, chunksize, total_links, total_domains, processed_count, success_count, failed_count, user_id, created_at, updated_at) overriding system value values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, 'Existing batch', 'existing-batch-'.$id, 100, 1, 1, 0, 0, 0, $user->id, now(), now()],
        );
    }

    private function httpsUrlOfLength(int $length): string
    {
        $prefix = 'https://example.test/';

        return $prefix.str_repeat('a', $length - strlen($prefix));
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

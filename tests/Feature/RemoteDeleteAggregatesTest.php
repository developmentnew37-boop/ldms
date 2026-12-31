<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\BatchLinkRemoval;
use App\Models\BatchLinkUpdate;
use App\Models\Campaign;
use App\Models\CampaignDomain;
use App\Models\CampaignLink;
use App\Models\CampaignLinkRemoval;
use App\Models\CampaignLinkUpdate;
use App\Models\CampaignSite;
use App\Models\Domain;
use App\Models\Link;
use App\Models\User;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpBatchLinkRemoval;
use App\Models\WpDomain;
use App\Models\WpLink;
use App\Support\PresentBatchDeletionProgress;
use App\Support\PresentBatchRemoteDelete;
use App\Support\PresentCampaignDeletionProgress;
use App\Support\PresentCampaignRemoteDelete;
use App\Support\PresentWpBatchDeletionProgress;
use App\Support\PresentWpBatchRemoteDelete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RemoteDeleteAggregatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_batch_wipe_broadcast_matches_loaded_full_summary(): void
    {
        $this->freezeTime();
        [$batch, $domains] = $this->completedBatchWipe(3);
        $nextAttempt = now()->addMinutes(8);

        $batch->forceFill([
            'deletion_status' => 'deleting_remote',
            'deletion_started_at' => now()->subMinutes(12),
            'deletion_sites_total' => 3,
        ])->save();

        $states = [
            ['remote_delete_status' => 'succeeded', 'remote_delete_expected' => 4, 'remote_deleted_count' => 58, 'remote_deleted_at' => now()->subMinutes(2), 'remote_delete_error' => null, 'next_attempt_at' => null],
            ['remote_delete_status' => 'running', 'remote_delete_expected' => 10, 'remote_deleted_count' => 3, 'remote_delete_attempts' => 1, 'remote_delete_error' => null, 'next_attempt_at' => $nextAttempt],
            ['remote_delete_status' => null, 'remote_delete_expected' => 0, 'remote_deleted_count' => 0, 'remote_delete_error' => null, 'next_attempt_at' => null],
        ];

        foreach ($domains as $index => $domain) {
            BatchDomain::query()
                ->where('batch_id', $batch->id)
                ->where('domain_id', $domain->id)
                ->update($states[$index]);
        }

        $dirtyId = (int) $domains[1]->id;
        $loaded = $batch->fresh();
        $unloaded = $batch->fresh();

        $full = PresentBatchRemoteDelete::from($loaded);
        $broadcast = PresentBatchRemoteDelete::broadcastFrom($unloaded, false, [$dirtyId]);

        $this->assertSame($full['remote_delete']['deleted_sum'], $broadcast['remote_delete']['deleted_sum']);
        $this->assertSame($full['remote_delete']['remaining_sum'], $broadcast['remote_delete']['remaining_sum']);
        $this->assertSame($full['remote_delete']['expected_sum'], $broadcast['remote_delete']['expected_sum']);
        $this->assertSame($full['remote_delete']['domains_done'], $broadcast['remote_delete']['domains_done']);
        $this->assertSame($full['remote_delete']['domains_total'], $broadcast['remote_delete']['domains_total']);
        $this->assertSame(7, $broadcast['remote_delete']['deleted_sum']);
        $this->assertSame(7, $broadcast['remote_delete']['remaining_sum']);
        $this->assertSame(14, $broadcast['remote_delete']['expected_sum']);
        $this->assertTrue($broadcast['remote_delete']['domains_partial']);
        $this->assertCount(1, $broadcast['remote_delete']['domains']);
        $this->assertSame($dirtyId, $broadcast['remote_delete']['domains'][0]['id']);
        $this->assertSame($full['deletion_progress'], $broadcast['deletion_progress']);
        $this->assertFalse($unloaded->relationLoaded('batchDomains'));
    }

    public function test_batch_domain_removal_progress_matches_loaded_rows(): void
    {
        $this->freezeTime();
        [$batch, $domains] = $this->completedBatchWipe(2);

        $batch->forceFill([
            'deletion_status' => 'removing_domains',
            'deletion_started_at' => now()->subMinutes(5),
            'deletion_sites_total' => 2,
        ])->save();

        BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domains[0]->id)
            ->update(['remote_delete_status' => null]);
        BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domains[1]->id)
            ->update([
                'remote_delete_status' => 'pending',
                'remote_delete_expected' => 1,
                'remote_delete_error' => 'The connection timed out.',
                'next_attempt_at' => now()->addMinutes(3),
            ]);

        $unloaded = $batch->fresh();
        $loaded = $batch->fresh()->load('batchDomains');

        $this->assertSame(
            PresentBatchDeletionProgress::from($loaded),
            PresentBatchDeletionProgress::from($unloaded),
        );

        $full = PresentBatchRemoteDelete::from($batch->fresh());
        $broadcast = PresentBatchRemoteDelete::broadcastFrom($batch->fresh(), false, [(int) $domains[1]->id]);
        $dirtyFull = array_values(array_filter(
            $full['remote_delete']['domains'],
            fn (array $row): bool => $row['id'] === (int) $domains[1]->id,
        ));

        $this->assertSame($full['remote_delete']['deleted_sum'], $broadcast['remote_delete']['deleted_sum']);
        $this->assertSame($full['remote_delete']['remaining_sum'], $broadcast['remote_delete']['remaining_sum']);
        $this->assertSame($full['remote_delete']['expected_sum'], $broadcast['remote_delete']['expected_sum']);
        $this->assertSame($full['remote_delete']['domains_done'], $broadcast['remote_delete']['domains_done']);
        $this->assertSame($full['remote_delete']['domains_total'], $broadcast['remote_delete']['domains_total']);
        $this->assertSame($dirtyFull, $broadcast['remote_delete']['domains']);
        $this->assertSame($full['deletion_progress'], $broadcast['deletion_progress']);
    }

    public function test_batch_finished_deletion_broadcast_keeps_summary_when_status_is_null(): void
    {
        [$batch, $domains] = $this->completedBatchWipe(1);

        BatchDomain::query()->where('batch_id', $batch->id)->update([
            'remote_delete_status' => 'succeeded',
            'remote_delete_expected' => 1,
            'remote_deleted_count' => 1,
            'remote_deleted_at' => now(),
        ]);

        $unloaded = $batch->fresh();

        $this->assertNull($unloaded->deletion_status);
        $this->assertNull(PresentBatchRemoteDelete::remoteDeleteSummary($unloaded));

        $broadcast = PresentBatchRemoteDelete::broadcastFrom($batch->fresh(), false, [(int) $domains[0]->id]);

        $this->assertNotNull($broadcast['remote_delete']);
        $this->assertSame(1, $broadcast['remote_delete']['deleted_sum']);
        $this->assertSame(1, $broadcast['remote_delete']['domains_done']);
        $this->assertNull($broadcast['deletion_progress']);
    }

    public function test_batch_link_removal_and_update_summaries_match_row_counts(): void
    {
        $this->freezeTime();
        [$batch, $domains] = $this->completedBatchWipe(2);
        $linkA = Link::factory()->for($batch)->create(['user_id' => $batch->user_id]);
        $linkB = Link::factory()->for($batch)->create(['user_id' => $batch->user_id]);
        $future = now()->addMinutes(6);
        $later = now()->addMinutes(9);

        $batch->forceFill([
            'deletion_status' => 'removing_links',
            'deletion_started_at' => now(),
            'deletion_sites_total' => 2,
        ])->save();

        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $linkA->id,
            'domain_id' => $domains[0]->id,
            'status' => 'succeeded',
            'attempts' => 1,
        ]);
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $linkB->id,
            'domain_id' => $domains[0]->id,
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => $later,
        ]);
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $linkA->id,
            'domain_id' => $domains[1]->id,
            'status' => 'failed',
            'attempts' => 2,
            'last_error' => 'Invalid API key.',
            'next_attempt_at' => $future,
        ]);
        BatchLinkRemoval::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $linkB->id,
            'domain_id' => $domains[1]->id,
            'status' => 'running',
            'attempts' => 1,
            'next_attempt_at' => now()->subMinute(),
        ]);

        $summary = PresentBatchRemoteDelete::linkRemovalSummary($batch->fresh());
        $progress = PresentBatchDeletionProgress::from($batch->fresh());

        $this->assertSame(1, $summary['pending']);
        $this->assertSame(1, $summary['running']);
        $this->assertSame(1, $summary['succeeded']);
        $this->assertSame(1, $summary['failed']);
        $this->assertSame(4, $summary['total']);
        $this->assertSame(2, $summary['link_count']);
        $this->assertSame($future->clone()->utc()->toIso8601String(), $summary['next_attempt_at']);
        $this->assertSame(2, $progress['sites_total']);
        $this->assertSame(0, $progress['sites_done']);
        $this->assertSame(1, $progress['retry_wait']);
        $this->assertSame(1, $progress['failed']);

        $batch->forceFill([
            'deletion_status' => 'updating_links',
        ])->save();

        BatchLinkUpdate::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $linkA->id,
            'domain_id' => $domains[0]->id,
            'from_url' => 'https://example.test/from',
            'to_url' => 'https://example.test/to',
            'status' => 'succeeded',
            'attempts' => 1,
        ]);
        BatchLinkUpdate::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $linkB->id,
            'domain_id' => $domains[0]->id,
            'status' => 'succeeded',
            'attempts' => 1,
            'from_url' => 'https://example.test/from-b',
            'to_url' => 'https://example.test/to-b',
        ]);
        BatchLinkUpdate::query()->create([
            'batch_id' => $batch->id,
            'link_id' => $linkA->id,
            'domain_id' => $domains[1]->id,
            'from_url' => 'https://example.test/from',
            'to_url' => 'https://example.test/to',
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => $future,
        ]);

        $updateSummary = PresentBatchRemoteDelete::linkUpdateSummary($batch->fresh());
        $updateProgress = PresentBatchDeletionProgress::from($batch->fresh());

        $this->assertSame(1, $updateSummary['pending']);
        $this->assertSame(2, $updateSummary['succeeded']);
        $this->assertSame(3, $updateSummary['total']);
        $this->assertSame(2, $updateSummary['link_count']);
        $this->assertSame($future->clone()->utc()->toIso8601String(), $updateSummary['next_attempt_at']);
        $this->assertSame(1, $updateProgress['sites_done']);
        $this->assertSame(1, $updateProgress['sites_left']);
        $this->assertSame(1, $updateProgress['retry_wait']);
    }

    public function test_campaign_wipe_broadcast_matches_loaded_full_summary(): void
    {
        $this->freezeTime();
        [$campaign, $domains] = $this->completedCampaignWipe(2);
        $nextAttempt = now()->addMinutes(4);

        $campaign->forceFill([
            'deletion_status' => 'deleting_remote',
            'deletion_started_at' => now()->subMinutes(3),
            'deletion_sites_total' => 2,
        ])->save();

        CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->where('campaign_domain_id', $domains[0]->id)
            ->update([
                'remote_delete_status' => 'succeeded',
                'remote_delete_expected' => 2,
                'remote_deleted_count' => 9,
                'remote_deleted_at' => now()->subMinute(),
            ]);
        CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->where('campaign_domain_id', $domains[1]->id)
            ->update([
                'remote_delete_status' => 'pending',
                'remote_delete_expected' => 5,
                'remote_deleted_count' => 1,
                'remote_delete_error' => 'The remote host is under resource pressure.',
                'next_attempt_at' => $nextAttempt,
            ]);

        $full = PresentCampaignRemoteDelete::from($campaign->fresh());
        $broadcast = PresentCampaignRemoteDelete::broadcastFrom($campaign->fresh(), false, [(int) $domains[1]->id]);

        $this->assertSame($full['remote_delete']['deleted_sum'], $broadcast['remote_delete']['deleted_sum']);
        $this->assertSame($full['remote_delete']['remaining_sum'], $broadcast['remote_delete']['remaining_sum']);
        $this->assertSame($full['remote_delete']['expected_sum'], $broadcast['remote_delete']['expected_sum']);
        $this->assertSame($full['remote_delete']['domains_done'], $broadcast['remote_delete']['domains_done']);
        $this->assertSame(3, $broadcast['remote_delete']['deleted_sum']);
        $this->assertSame(4, $broadcast['remote_delete']['remaining_sum']);
        $this->assertSame($full['deletion_progress'], $broadcast['deletion_progress']);
        $this->assertSame(1, $broadcast['deletion_progress']['host_pressure']);
    }

    public function test_campaign_domain_removal_and_finished_summary_match_loaded_path(): void
    {
        [$campaign, $domains] = $this->completedCampaignWipe(2);

        $campaign->forceFill([
            'deletion_status' => 'removing_domains',
            'deletion_started_at' => now(),
            'deletion_sites_total' => 2,
        ])->save();

        CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->where('campaign_domain_id', $domains[0]->id)
            ->update(['remote_delete_status' => null]);
        CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->where('campaign_domain_id', $domains[1]->id)
            ->update([
                'remote_delete_status' => 'failed',
                'remote_delete_expected' => 1,
                'remote_delete_error' => 'Invalid API key.',
            ]);

        $loaded = $campaign->fresh()->load('sites');
        $unloaded = $campaign->fresh();

        $this->assertSame(
            PresentCampaignDeletionProgress::from($loaded),
            PresentCampaignDeletionProgress::from($unloaded),
        );

        $campaign->forceFill([
            'deletion_status' => null,
            'deletion_started_at' => null,
            'deletion_sites_total' => null,
        ])->save();

        $this->assertNull(PresentCampaignRemoteDelete::remoteDeleteSummary($campaign->fresh()));

        $broadcast = PresentCampaignRemoteDelete::broadcastFrom($campaign->fresh(), false, [(int) $domains[1]->id]);

        $this->assertNotNull($broadcast['remote_delete']);
        $this->assertSame(2, $broadcast['remote_delete']['domains_total']);
        $this->assertSame(0, $broadcast['remote_delete']['domains_done']);
    }

    public function test_campaign_link_removal_and_update_summaries_match_row_counts(): void
    {
        $this->freezeTime();
        [$campaign, $domains] = $this->completedCampaignWipe(2);
        $linkA = CampaignLink::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => $campaign->user_id,
        ]);
        $linkB = CampaignLink::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => $campaign->user_id,
        ]);
        $future = now()->addMinutes(7);

        $campaign->forceFill([
            'deletion_status' => 'removing_links',
            'deletion_started_at' => now(),
            'deletion_sites_total' => 2,
        ])->save();

        CampaignLinkRemoval::factory()->create([
            'campaign_id' => $campaign->id,
            'campaign_link_id' => $linkA->id,
            'campaign_domain_id' => $domains[0]->id,
            'status' => 'succeeded',
        ]);
        CampaignLinkRemoval::factory()->create([
            'campaign_id' => $campaign->id,
            'campaign_link_id' => $linkB->id,
            'campaign_domain_id' => $domains[0]->id,
            'status' => 'pending',
            'next_attempt_at' => $future,
        ]);
        CampaignLinkRemoval::factory()->create([
            'campaign_id' => $campaign->id,
            'campaign_link_id' => $linkA->id,
            'campaign_domain_id' => $domains[1]->id,
            'status' => 'succeeded',
        ]);
        CampaignLinkRemoval::factory()->create([
            'campaign_id' => $campaign->id,
            'campaign_link_id' => $linkB->id,
            'campaign_domain_id' => $domains[1]->id,
            'status' => 'succeeded',
        ]);

        $summary = PresentCampaignRemoteDelete::linkRemovalSummary($campaign->fresh());
        $progress = PresentCampaignDeletionProgress::from($campaign->fresh());

        $this->assertSame(1, $summary['pending']);
        $this->assertSame(3, $summary['succeeded']);
        $this->assertSame(4, $summary['total']);
        $this->assertSame(2, $summary['link_count']);
        $this->assertSame($future->clone()->utc()->toIso8601String(), $summary['next_attempt_at']);
        $this->assertSame(1, $progress['sites_done']);
        $this->assertSame(1, $progress['retry_wait']);

        $campaign->forceFill(['deletion_status' => 'updating_links'])->save();

        CampaignLinkUpdate::factory()->create([
            'campaign_id' => $campaign->id,
            'campaign_link_id' => $linkA->id,
            'campaign_domain_id' => $domains[0]->id,
            'status' => 'running',
        ]);
        CampaignLinkUpdate::factory()->create([
            'campaign_id' => $campaign->id,
            'campaign_link_id' => $linkB->id,
            'campaign_domain_id' => $domains[1]->id,
            'status' => 'pending',
            'last_error' => 'The remote site returned a server error. (HTTP 508)',
            'next_attempt_at' => $future,
        ]);

        $updateSummary = PresentCampaignRemoteDelete::linkUpdateSummary($campaign->fresh());
        $updateProgress = PresentCampaignDeletionProgress::from($campaign->fresh());

        $this->assertSame(1, $updateSummary['pending']);
        $this->assertSame(1, $updateSummary['running']);
        $this->assertSame(2, $updateSummary['total']);
        $this->assertSame(1, $updateProgress['running']);
        $this->assertSame(1, $updateProgress['soft_error']);
    }

    public function test_wp_batch_wipe_broadcast_matches_loaded_full_summary(): void
    {
        $this->freezeTime();
        [$batch, $domains] = $this->completedWpBatchWipe(2);

        $batch->forceFill([
            'deletion_status' => 'deleting_remote',
            'deletion_started_at' => now()->subMinutes(2),
            'deletion_sites_total' => 2,
        ])->save();

        WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $domains[0]->id)
            ->update([
                'remote_delete_status' => 'succeeded',
                'remote_delete_expected' => 3,
                'remote_deleted_count' => 11,
                'remote_deleted_at' => now()->subMinute(),
            ]);
        WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $domains[1]->id)
            ->update([
                'remote_delete_status' => 'running',
                'remote_delete_expected' => 6,
                'remote_deleted_count' => 2,
                'remote_delete_attempts' => 1,
            ]);

        $full = PresentWpBatchRemoteDelete::from($batch->fresh());
        $broadcast = PresentWpBatchRemoteDelete::broadcastFrom($batch->fresh(), false, [(int) $domains[1]->id]);

        $this->assertSame($full['remote_delete']['deleted_sum'], $broadcast['remote_delete']['deleted_sum']);
        $this->assertSame($full['remote_delete']['remaining_sum'], $broadcast['remote_delete']['remaining_sum']);
        $this->assertSame($full['remote_delete']['expected_sum'], $broadcast['remote_delete']['expected_sum']);
        $this->assertSame(5, $broadcast['remote_delete']['deleted_sum']);
        $this->assertSame(4, $broadcast['remote_delete']['remaining_sum']);
        $this->assertSame($full['deletion_progress'], $broadcast['deletion_progress']);
    }

    public function test_wp_batch_domain_removal_finished_summary_and_link_removal_match(): void
    {
        $this->freezeTime();
        [$batch, $domains] = $this->completedWpBatchWipe(2);
        $linkA = WpLink::factory()->create([
            'wp_batch_id' => $batch->id,
            'user_id' => $batch->user_id,
        ]);
        $linkB = WpLink::factory()->create([
            'wp_batch_id' => $batch->id,
            'user_id' => $batch->user_id,
        ]);
        $future = now()->addMinutes(5);

        $batch->forceFill([
            'deletion_status' => 'removing_domains',
            'deletion_started_at' => now(),
            'deletion_sites_total' => 2,
        ])->save();

        WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $domains[0]->id)
            ->update(['remote_delete_status' => null]);
        WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $domains[1]->id)
            ->update([
                'remote_delete_status' => 'pending',
                'remote_delete_expected' => 1,
            ]);

        $this->assertSame(
            PresentWpBatchDeletionProgress::from($batch->fresh()->load('wpBatchDomains')),
            PresentWpBatchDeletionProgress::from($batch->fresh()),
        );

        $batch->forceFill([
            'deletion_status' => null,
            'deletion_started_at' => null,
            'deletion_sites_total' => null,
        ])->save();
        WpBatchDomain::query()->where('wp_batch_id', $batch->id)->update([
            'remote_delete_status' => 'succeeded',
            'remote_delete_expected' => 1,
            'remote_deleted_count' => 1,
        ]);

        $this->assertNull(PresentWpBatchRemoteDelete::remoteDeleteSummary($batch->fresh()));
        $this->assertSame(
            2,
            PresentWpBatchRemoteDelete::broadcastFrom($batch->fresh(), false, [])['remote_delete']['domains_done'],
        );

        $batch->forceFill([
            'deletion_status' => 'removing_links',
            'deletion_started_at' => now(),
            'deletion_sites_total' => 2,
        ])->save();

        WpBatchLinkRemoval::factory()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $linkA->id,
            'wp_domain_id' => $domains[0]->id,
            'status' => 'succeeded',
        ]);
        WpBatchLinkRemoval::factory()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $linkB->id,
            'wp_domain_id' => $domains[0]->id,
            'status' => 'pending',
            'next_attempt_at' => $future,
        ]);
        WpBatchLinkRemoval::factory()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $linkA->id,
            'wp_domain_id' => $domains[1]->id,
            'status' => 'succeeded',
        ]);
        WpBatchLinkRemoval::factory()->create([
            'wp_batch_id' => $batch->id,
            'wp_link_id' => $linkB->id,
            'wp_domain_id' => $domains[1]->id,
            'status' => 'succeeded',
        ]);

        $summary = PresentWpBatchRemoteDelete::linkRemovalSummary($batch->fresh());
        $progress = PresentWpBatchDeletionProgress::from($batch->fresh());

        $this->assertSame(1, $summary['pending']);
        $this->assertSame(3, $summary['succeeded']);
        $this->assertSame(4, $summary['total']);
        $this->assertSame(2, $summary['link_count']);
        $this->assertSame($future->clone()->utc()->toIso8601String(), $summary['next_attempt_at']);
        $this->assertSame(1, $progress['sites_done']);
        $this->assertSame(1, $progress['retry_wait']);
    }

    /**
     * @return array{0: Batch, 1: list<Domain>}
     */
    private function completedBatchWipe(int $domainCount): array
    {
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'completed_at' => now(),
            'started_at' => now(),
            'total_links' => 1,
            'total_domains' => $domainCount,
            'processed_count' => $domainCount,
            'success_count' => $domainCount,
            'failed_count' => 0,
        ]);

        $domains = [];

        for ($i = 0; $i < $domainCount; $i++) {
            $domain = Domain::factory()->for($user)->create();
            BatchDomain::factory()->create([
                'batch_id' => $batch->id,
                'domain_id' => $domain->id,
                'user_id' => $user->id,
                'total_links' => 1,
                'completed_links' => 1,
                'failed_links' => 0,
                'completed_at' => now(),
            ]);
            $domains[] = $domain;
        }

        return [$batch->fresh(), $domains];
    }

    /**
     * @return array{0: Campaign, 1: list<CampaignDomain>}
     */
    private function completedCampaignWipe(int $domainCount): array
    {
        $user = User::factory()->create();
        $campaign = Campaign::factory()->for($user)->create([
            'completed_at' => now(),
            'started_at' => now(),
            'total_links' => 1,
            'total_domains' => $domainCount,
            'processed_count' => $domainCount,
            'success_count' => $domainCount,
            'failed_count' => 0,
        ]);

        $domains = [];

        for ($i = 0; $i < $domainCount; $i++) {
            $domain = CampaignDomain::factory()->for($user)->create();
            CampaignSite::factory()->create([
                'campaign_id' => $campaign->id,
                'campaign_domain_id' => $domain->id,
                'user_id' => $user->id,
                'total_links' => 1,
                'completed_links' => 1,
                'failed_links' => 0,
                'completed_at' => now(),
            ]);
            $domains[] = $domain;
        }

        return [$campaign->fresh(), $domains];
    }

    /**
     * @return array{0: WpBatch, 1: list<WpDomain>}
     */
    private function completedWpBatchWipe(int $domainCount): array
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'completed_at' => now(),
            'started_at' => now(),
            'total_links' => 1,
            'total_domains' => $domainCount,
            'processed_count' => $domainCount,
            'success_count' => $domainCount,
            'failed_count' => 0,
        ]);

        $domains = [];

        for ($i = 0; $i < $domainCount; $i++) {
            $domain = WpDomain::factory()->for($user)->create();
            WpBatchDomain::factory()->create([
                'wp_batch_id' => $batch->id,
                'wp_domain_id' => $domain->id,
                'user_id' => $user->id,
                'total_links' => 1,
                'completed_links' => 1,
                'failed_links' => 0,
                'completed_at' => now(),
            ]);
            $domains[] = $domain;
        }

        return [$batch->fresh(), $domains];
    }
}

<?php

namespace App\Support;

use App\Models\Campaign;
use App\Models\CampaignLinkRemoval;
use App\Models\CampaignLinkUpdate;
use App\Models\CampaignSite;

/**
 * Builds wipe / domain-removal / link-removal / link-update summary DTOs for
 * BatchController presenters and realtime coalesce payloads.
 *
 * No DB writes. linkRemovalSummary / linkUpdateSummary include earliest next_attempt_at.
 */
class PresentCampaignRemoteDelete
{
    /**
     * Full deletion-work payload for HTTP / SSR (includes every domain row).
     *
     * @return array<string, mixed>
     */
    public static function from(Campaign $campaign, bool $includeOwner = false): array
    {
        return self::present($campaign, $includeOwner, null);
    }

    /**
     * Compact WebSocket payload: full summary counters, only dirty domain rows.
     *
     * @param  list<int>  $dirtyDomainIds
     * @return array<string, mixed>
     */
    public static function broadcastFrom(Campaign $campaign, bool $includeOwner = false, array $dirtyDomainIds = []): array
    {
        return self::present($campaign, $includeOwner, array_values(array_map('intval', $dirtyDomainIds)));
    }

    /**
     * @param  list<int>|null  $dirtyDomainIds  null = full domain list; list = partial delta
     * @return array<string, mixed>
     */
    private static function present(Campaign $campaign, bool $includeOwner, ?array $dirtyDomainIds): array
    {
        if ($dirtyDomainIds === null) {
            $campaign->loadMissing(['sites.domain:id,name', 'user:id,name']);
        } elseif ($includeOwner) {
            $campaign->loadMissing('user:id,name');
        }

        $item = [
            'id' => (int) $campaign->id,
            'removed' => false,
            'deletion_status' => $campaign->deletion_status,
            'has_active_remote_delete' => $campaign->hasActiveRemoteDelete(),
            'has_active_domain_removal' => $campaign->hasActiveDomainRemoval(),
            'has_active_link_removal' => $campaign->hasActiveLinkRemoval(),
            'has_active_link_update' => $campaign->hasActiveLinkUpdate(),
            'has_active_deletion_work' => $campaign->hasActiveDeletionWork(),
            'can_remove_domains' => ! $campaign->hasActiveDeletionWork(),
            'can_remove_links' => $campaign->completed_at !== null && ! $campaign->hasActiveDeletionWork(),
            'can_update_links' => $campaign->completed_at !== null && ! $campaign->hasActiveDeletionWork(),
            'remote_delete' => self::remoteDeleteSummary($campaign, $dirtyDomainIds),
            'link_removal' => self::linkRemovalSummary($campaign),
            'link_update' => self::linkUpdateSummary($campaign),
            'deletion_progress' => PresentCampaignDeletionProgress::from($campaign),
            'updated_at' => $campaign->updated_at?->clone()->utc()->toIso8601String(),
        ];

        if ($includeOwner) {
            $item['owner'] = $campaign->user?->name ?? '';
        }

        return $item;
    }

    /**
     * @return array{id: int, removed: true}
     */
    public static function removed(int $campaignId): array
    {
        return [
            'id' => $campaignId,
            'removed' => true,
        ];
    }

    /**
     * @param  list<int>|null  $dirtyDomainIds  null = include all domain rows; list = partial delta only
     * @return array<string, mixed>|null
     */
    public static function remoteDeleteSummary(Campaign $campaign, ?array $dirtyDomainIds = null): ?array
    {
        if ($dirtyDomainIds !== null && ! $campaign->relationLoaded('sites')) {
            return self::partialRemoteDeleteSummary($campaign, $dirtyDomainIds);
        }

        if ($campaign->deletion_status === null && ! $campaign->relationLoaded('sites')) {
            return null;
        }

        if (! $campaign->relationLoaded('sites')) {
            $campaign->load('sites.domain:id,name');
        }

        $domains = $campaign->sites;
        $hasRemoteProgress = $domains->contains(
            fn (CampaignSite $row): bool => $row->remote_delete_status !== null,
        );

        if ($campaign->deletion_status === null && ! $hasRemoteProgress) {
            return null;
        }

        $partial = $dirtyDomainIds !== null;
        $dirtySet = $partial ? array_fill_keys($dirtyDomainIds, true) : [];

        $deletedSum = 0;
        $remainingSum = 0;
        $expectedSum = 0;
        $done = 0;
        $presented = [];

        foreach ($domains as $site) {
            $status = $site->remote_delete_status;
            $deleted = (int) $site->remote_deleted_count;
            $expected = max(0, (int) $site->remote_delete_expected);
            // Credit at most this campaign's expected deliveries (WP may report extra rows).
            $credited = $expected > 0 ? min($deleted, $expected) : 0;
            $remaining = $status === 'succeeded'
                ? 0
                : max(0, $expected - $credited);

            if ($status === 'succeeded') {
                $done++;
            }

            $deletedSum += $credited;
            $remainingSum += $remaining;
            $expectedSum += $expected;

            $domainId = (int) $site->campaign_domain_id;

            if ($partial && ! isset($dirtySet[$domainId])) {
                continue;
            }

            $presented[] = self::presentDomainRow($campaign, $site);
        }

        $summary = [
            'deleted_sum' => $deletedSum,
            'remaining_sum' => $remainingSum,
            'expected_sum' => $expectedSum,
            'domains_done' => $done,
            'domains_total' => $domains->count(),
            'domains' => $presented,
        ];

        if ($partial) {
            $summary['domains_partial'] = true;
        }

        return $summary;
    }

    /**
     * @param  list<int>  $dirtyDomainIds
     * @return array<string, mixed>|null
     */
    private static function partialRemoteDeleteSummary(Campaign $campaign, array $dirtyDomainIds): ?array
    {
        $totals = RemoteDeleteAggregates::remoteDeleteTotals(
            (new CampaignSite)->getTable(),
            'campaign_id',
            (int) $campaign->id,
        );

        if ($campaign->deletion_status === null && ! $totals['has_remote_progress']) {
            return null;
        }

        $presented = [];

        if ($dirtyDomainIds !== []) {
            $dirtyRows = CampaignSite::query()
                ->where('campaign_id', $campaign->id)
                ->whereIn('campaign_domain_id', $dirtyDomainIds)
                ->with('domain:id,name')
                ->orderBy('id')
                ->get();

            foreach ($dirtyRows as $site) {
                $presented[] = self::presentDomainRow($campaign, $site);
            }
        }

        return [
            'deleted_sum' => $totals['deleted_sum'],
            'remaining_sum' => $totals['remaining_sum'],
            'expected_sum' => $totals['expected_sum'],
            'domains_done' => $totals['domains_done'],
            'domains_total' => $totals['domains_total'],
            'domains' => $presented,
            'domains_partial' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function presentDomainRow(Campaign $campaign, CampaignSite $site): array
    {
        $status = $site->remote_delete_status;
        $deleted = (int) $site->remote_deleted_count;
        $expected = max(0, (int) $site->remote_delete_expected);
        $credited = $expected > 0 ? min($deleted, $expected) : 0;
        $remaining = $status === 'succeeded'
            ? 0
            : max(0, $expected - $credited);

        return [
            'id' => (int) $site->campaign_domain_id,
            'name' => $site->domain?->name ?: 'domain-'.$site->campaign_domain_id,
            'status' => $status,
            'expected' => $expected,
            'deleted_count' => $credited,
            'remaining' => $remaining,
            'attempts' => (int) $site->remote_delete_attempts,
            'error' => $site->remote_delete_error,
            'deleted_at' => $site->remote_deleted_at?->clone()->utc()->toIso8601String(),
            'next_attempt_at' => $site->next_attempt_at?->clone()->utc()->toIso8601String(),
            'can_retry_remote_delete' => self::canRetryDomainRemoteDelete($site),
            'can_force_abandon_remote_delete' => self::canForceAbandonDomainRemoteDelete($campaign, $site),
        ];
    }

    /**
     * @return array{pending: int, running: int, succeeded: int, failed: int, total: int, link_count: int, next_attempt_at: string|null}|null
     */
    public static function linkRemovalSummary(Campaign $campaign): ?array
    {
        $summary = RemoteDeleteAggregates::linkOperationSummary(
            (new CampaignLinkRemoval)->getTable(),
            'campaign_id',
            (int) $campaign->id,
            'campaign_link_id',
        );

        if ($summary['total'] === 0 && ! $campaign->hasActiveLinkRemoval()) {
            return null;
        }

        return $summary;
    }

    /**
     * @return array{pending: int, running: int, succeeded: int, failed: int, total: int, link_count: int, next_attempt_at: string|null}|null
     */
    public static function linkUpdateSummary(Campaign $campaign): ?array
    {
        $summary = RemoteDeleteAggregates::linkOperationSummary(
            (new CampaignLinkUpdate)->getTable(),
            'campaign_id',
            (int) $campaign->id,
            'campaign_link_id',
        );

        if ($summary['total'] === 0 && ! $campaign->hasActiveLinkUpdate()) {
            return null;
        }

        return $summary;
    }

    private static function canRetryDomainRemoteDelete(CampaignSite $site): bool
    {
        $status = $site->remote_delete_status;

        if ($status === 'failed') {
            return true;
        }

        return in_array($status, ['pending', 'running'], true)
            && (int) $site->remote_delete_attempts > 0;
    }

    private static function canForceAbandonDomainRemoteDelete(Campaign $campaign, CampaignSite $site): bool
    {
        if (! $campaign->hasActiveDomainRemoval() && ! $campaign->hasActiveRemoteDelete()) {
            return false;
        }

        $status = $site->remote_delete_status;
        $maxAttempts = (int) config('campaign_deletion.max_send_attempts', 5);
        $attempts = (int) $site->remote_delete_attempts;

        if ($status === 'failed') {
            return true;
        }

        return in_array($status, ['pending', 'running'], true) && $attempts >= $maxAttempts;
    }
}

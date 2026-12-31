<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignLinkRemoval;
use App\Models\CampaignSite;
use App\Support\AutoRetryPermanentDeleteError;
use App\Support\CampaignAutoRetryLastRun;
use App\Support\CoalesceCampaignProgressUpdates;
use App\Support\DistributionScheduler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Selects settled failed campaigns, probes unique sites, and retries connected work.
 */
class RetryPartialCampaignWork
{
    public const KIND_DISTRIBUTION = 'distribution';

    public const KIND_WIPE = 'wipe';

    public const KIND_DOMAIN_REMOVAL = 'domain_removal';

    public const KIND_LINK_REMOVAL = 'link_removal';

    private const MAX_PROBES = 40;

    /**
     * @var list<string>
     */
    private const KINDS = [
        self::KIND_DISTRIBUTION,
        self::KIND_WIPE,
        self::KIND_DOMAIN_REMOVAL,
        self::KIND_LINK_REMOVAL,
    ];

    public function __construct(
        private ProbeCampaignDomainStatus $probeDomainStatus,
        private RetryFailedCampaignSites $retryFailedCampaignSites,
        private RetryFailedCampaignRemoteWipe $retryFailedRemoteWipe,
        private RetryFailedCampaignSiteRemoval $retryFailedDomainRemoval,
        private RetryFailedCampaignLinkRemovals $retryFailedLinkRemovals,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(bool $manual = false): array
    {
        $distributionBusy = $this->queueOverLimit('campaign-distribution', (int) config('campaign_auto_retry.max_pending_jobs', 25));
        $deletionBusy = $this->queueOverLimit((string) config('campaign_deletion.queue', 'campaign-deletion'), (int) config('campaign_auto_retry.max_pending_deletion_jobs', 25));

        if ($distributionBusy && $deletionBusy) {
            return $this->finish($manual, 'both_busy', 'Distribution and deletion queues are busy.', 0, 0, [], false);
        }

        $candidates = $this->candidates($manual, $distributionBusy, $deletionBusy);
        $selected = $this->roundRobin($candidates, (int) config('campaign_auto_retry.campaign_limit', 10));

        if ($selected === []) {
            $status = $this->busyStatus($distributionBusy, $deletionBusy, $manual);
            $message = $this->emptyMessage($status);

            return $this->finish($manual, $status, $message, 0, 0, [], $this->scheduledWindowComplete($manual, $distributionBusy, $deletionBusy));
        }

        $probeIds = $this->probeDomainIds($selected);
        $probeResults = $probeIds === [] ? [] : $this->probeDomainStatus->probe($probeIds);

        $considered = 0;
        $retried = 0;
        $byKind = [
            self::KIND_DISTRIBUTION => 0,
            self::KIND_WIPE => 0,
            self::KIND_DOMAIN_REMOVAL => 0,
            self::KIND_LINK_REMOVAL => 0,
        ];

        foreach ($selected as $item) {
            $kind = $item['kind'];
            $queue = $this->queueFor($kind);
            $limit = $this->limitFor($kind);

            if ($this->queueOverLimit($queue, $limit)) {
                break;
            }

            $needed = $item['domain_ids'];
            $unprobed = array_values(array_filter(
                $needed,
                static fn (int $id): bool => ! array_key_exists($id, $probeResults),
            ));

            if ($unprobed !== []) {
                continue;
            }

            $checking = array_values(array_filter(
                $needed,
                static fn (int $id): bool => ($probeResults[$id] ?? null) === ProbeCampaignDomainStatus::STATE_CHECKING,
            ));

            if ($checking !== []) {
                continue;
            }

            $campaign = $this->reloadEligible($item['campaign_id'], $kind, $manual);

            if ($campaign === null) {
                continue;
            }

            $connected = array_values(array_filter(
                $needed,
                static fn (int $id): bool => ($probeResults[$id] ?? null) === ProbeCampaignDomainStatus::STATE_CONNECTED,
            ));

            $count = 0;

            if ($connected !== []) {
                $count = $this->retry($campaign, $kind, $connected);

                if ($count > 0) {
                    $this->notify($campaign, $kind);
                }
            }

            $campaign->forceFill(['last_auto_retried_at' => now()])->save();
            $considered++;
            $retried += $count;
            $byKind[$kind] += $count;
        }

        $status = $considered > 0 ? 'started' : $this->busyStatus($distributionBusy, $deletionBusy, $manual);
        $message = $considered > 0
            ? 'Auto-retry considered '.$considered.' campaign(s) and queued '.$retried.' site(s).'
            : $this->emptyMessage($status);

        $complete = $manual
            ? false
            : $this->scheduledWindowComplete(false, $distributionBusy, $deletionBusy);

        return $this->finish($manual, $status, $message, $considered, $retried, $byKind, $complete);
    }

    public function scheduledDue(): bool
    {
        if (! (bool) config('campaign_auto_retry.enabled', true)) {
            return false;
        }

        if (now()->format('H:i') < (string) config('campaign_auto_retry.at', '00:00')) {
            return false;
        }

        if (CampaignAutoRetryLastRun::dayFinished() && ! $this->hasScheduledEligible()) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, list<array{kind: string, campaign_id: int, domain_ids: list<int>}>>
     */
    private function candidates(bool $manual, bool $distributionBusy, bool $deletionBusy): array
    {
        $candidates = [
            self::KIND_DISTRIBUTION => [],
            self::KIND_WIPE => [],
            self::KIND_DOMAIN_REMOVAL => [],
            self::KIND_LINK_REMOVAL => [],
        ];

        if (! $distributionBusy) {
            $candidates[self::KIND_DISTRIBUTION] = $this->distributionCandidates($manual);
        }

        if (! $deletionBusy) {
            $candidates[self::KIND_WIPE] = $this->wipeCandidates($manual);
            $candidates[self::KIND_DOMAIN_REMOVAL] = $this->domainRemovalCandidates($manual);
            $candidates[self::KIND_LINK_REMOVAL] = $this->linkRemovalCandidates($manual);
        }

        return $candidates;
    }

    /**
     * @return list<array{kind: string, campaign_id: int, domain_ids: list<int>}>
     */
    private function distributionCandidates(bool $manual): array
    {
        $campaigns = $this->orderedCampaigns($manual)
            ->whereNotNull('completed_at')
            ->where('failed_count', '>', 0)
            ->whereNull('deletion_status')
            ->with(['sites' => function ($query): void {
                $query->whereNotNull('completed_at')
                    ->where('failed_links', '>', 0);
            }])
            ->get();

        $items = [];

        foreach ($campaigns as $campaign) {
            if ($campaign->isPaused() || $campaign->hasActiveDeletionWork()) {
                continue;
            }

            $domainIds = [];

            foreach ($campaign->sites as $site) {
                if ($this->retryFailedCampaignSites->retryableSiteCountFrom([$site]) > 0) {
                    $domainIds[] = (int) $site->campaign_domain_id;
                }
            }

            if ($domainIds === []) {
                continue;
            }

            $items[] = [
                'kind' => self::KIND_DISTRIBUTION,
                'campaign_id' => (int) $campaign->id,
                'domain_ids' => array_values(array_unique($domainIds)),
            ];
        }

        return $items;
    }

    /**
     * @return list<array{kind: string, campaign_id: int, domain_ids: list<int>}>
     */
    private function wipeCandidates(bool $manual): array
    {
        return $this->remoteDeleteCandidates($manual, 'remote_failed', self::KIND_WIPE);
    }

    /**
     * @return list<array{kind: string, campaign_id: int, domain_ids: list<int>}>
     */
    private function domainRemovalCandidates(bool $manual): array
    {
        return $this->remoteDeleteCandidates($manual, 'removing_domains_failed', self::KIND_DOMAIN_REMOVAL);
    }

    /**
     * @return list<array{kind: string, campaign_id: int, domain_ids: list<int>}>
     */
    private function remoteDeleteCandidates(bool $manual, string $status, string $kind): array
    {
        $campaigns = $this->orderedCampaigns($manual)
            ->where('deletion_status', $status)
            ->with(['sites' => function ($query): void {
                $query->whereIn('remote_delete_status', ['pending', 'running', 'failed']);
            }])
            ->get();

        $items = [];

        foreach ($campaigns as $campaign) {
            $inFlight = $campaign->sites->contains(
                fn (CampaignSite $row): bool => in_array($row->remote_delete_status, ['pending', 'running'], true),
            );

            if ($inFlight) {
                continue;
            }

            $domainIds = [];

            foreach ($campaign->sites as $site) {
                if ($site->remote_delete_status !== 'failed') {
                    continue;
                }

                if (AutoRetryPermanentDeleteError::matches($site->remote_delete_error)) {
                    continue;
                }

                $domainIds[] = (int) $site->campaign_domain_id;
            }

            if ($domainIds === []) {
                continue;
            }

            $items[] = [
                'kind' => $kind,
                'campaign_id' => (int) $campaign->id,
                'domain_ids' => array_values(array_unique($domainIds)),
            ];
        }

        return $items;
    }

    /**
     * @return list<array{kind: string, campaign_id: int, domain_ids: list<int>}>
     */
    private function linkRemovalCandidates(bool $manual): array
    {
        $campaigns = $this->orderedCampaigns($manual)
            ->where('deletion_status', 'removing_links_failed')
            ->with('linkRemovals')
            ->get();

        $items = [];

        foreach ($campaigns as $campaign) {
            $inFlight = $campaign->linkRemovals->contains(
                fn (CampaignLinkRemoval $row): bool => in_array($row->status, ['pending', 'running'], true),
            );

            if ($inFlight) {
                continue;
            }

            $domainIds = [];

            foreach ($campaign->linkRemovals as $row) {
                if ($row->status !== 'failed') {
                    continue;
                }

                if (AutoRetryPermanentDeleteError::matches($row->last_error)) {
                    continue;
                }

                $domainIds[] = (int) $row->campaign_domain_id;
            }

            if ($domainIds === []) {
                continue;
            }

            $items[] = [
                'kind' => self::KIND_LINK_REMOVAL,
                'campaign_id' => (int) $campaign->id,
                'domain_ids' => array_values(array_unique($domainIds)),
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, list<array{kind: string, campaign_id: int, domain_ids: list<int>}>>  $candidates
     * @return list<array{kind: string, campaign_id: int, domain_ids: list<int>}>
     */
    private function roundRobin(array $candidates, int $limit): array
    {
        $selected = [];
        $indexes = array_fill_keys(self::KINDS, 0);

        while (count($selected) < $limit) {
            $progress = false;

            foreach (self::KINDS as $kind) {
                $index = $indexes[$kind];

                if (! isset($candidates[$kind][$index])) {
                    continue;
                }

                $selected[] = $candidates[$kind][$index];
                $indexes[$kind]++;
                $progress = true;

                if (count($selected) >= $limit) {
                    break;
                }
            }

            if (! $progress) {
                break;
            }
        }

        return $selected;
    }

    /**
     * @param  list<array{kind: string, campaign_id: int, domain_ids: list<int>}>  $selected
     * @return list<int>
     */
    private function probeDomainIds(array $selected): array
    {
        $ids = [];

        foreach ($selected as $item) {
            foreach ($item['domain_ids'] as $domainId) {
                if (! in_array($domainId, $ids, true)) {
                    $ids[] = $domainId;
                }

                if (count($ids) >= self::MAX_PROBES) {
                    return $ids;
                }
            }
        }

        return $ids;
    }

    private function reloadEligible(int $campaignId, string $kind, bool $manual): ?Campaign
    {
        return DB::transaction(function () use ($campaignId, $kind, $manual): ?Campaign {
            $campaign = Campaign::query()->whereKey($campaignId)->lockForUpdate()->first();

            if ($campaign === null) {
                return null;
            }

            if (! $manual && $this->consideredToday($campaign)) {
                return null;
            }

            return match ($kind) {
                self::KIND_DISTRIBUTION => $this->stillEligibleDistribution($campaign) ? $campaign : null,
                self::KIND_WIPE => $this->stillEligibleRemote($campaign, 'remote_failed') ? $campaign : null,
                self::KIND_DOMAIN_REMOVAL => $this->stillEligibleRemote($campaign, 'removing_domains_failed') ? $campaign : null,
                self::KIND_LINK_REMOVAL => $this->stillEligibleLinkRemoval($campaign) ? $campaign : null,
                default => null,
            };
        });
    }

    private function stillEligibleDistribution(Campaign $campaign): bool
    {
        return $campaign->completed_at !== null
            && (int) $campaign->failed_count > 0
            && ! $campaign->isPaused()
            && ! $campaign->hasActiveDeletionWork()
            && $this->retryFailedCampaignSites->retryableSiteCount($campaign) > 0;
    }

    private function stillEligibleRemote(Campaign $campaign, string $status): bool
    {
        if ($campaign->deletion_status !== $status) {
            return false;
        }

        $inFlight = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('remote_delete_status', ['pending', 'running'])
            ->exists();

        if ($inFlight) {
            return false;
        }

        return CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->where('remote_delete_status', 'failed')
            ->exists();
    }

    private function stillEligibleLinkRemoval(Campaign $campaign): bool
    {
        if ($campaign->deletion_status !== 'removing_links_failed') {
            return false;
        }

        $inFlight = CampaignLinkRemoval::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('status', ['pending', 'running'])
            ->exists();

        if ($inFlight) {
            return false;
        }

        return CampaignLinkRemoval::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', 'failed')
            ->exists();
    }

    /**
     * @param  list<int>  $domainIds
     */
    private function retry(Campaign $campaign, string $kind, array $domainIds): int
    {
        return match ($kind) {
            self::KIND_DISTRIBUTION => $this->retryFailedCampaignSites->handle($campaign, $domainIds),
            self::KIND_WIPE => $this->retryFailedRemoteWipe->handle($campaign, $domainIds),
            self::KIND_DOMAIN_REMOVAL => $this->retryFailedDomainRemoval->handle($campaign, $domainIds),
            self::KIND_LINK_REMOVAL => $this->retryFailedLinkRemovals->handle($campaign, $domainIds),
            default => 0,
        };
    }

    private function notify(Campaign $campaign, string $kind): void
    {
        if ($kind === self::KIND_DISTRIBUTION) {
            app(CoalesceCampaignProgressUpdates::class)->push((int) $campaign->id);
        }
    }

    /**
     * @return Builder<Campaign>
     */
    private function orderedCampaigns(bool $manual): Builder
    {
        $query = Campaign::query()
            ->orderByRaw('last_auto_retried_at is null desc')
            ->orderBy('last_auto_retried_at')
            ->orderBy('completed_at')
            ->orderBy('id');

        if (! $manual) {
            $start = now()->copy()->startOfDay();
            $query->where(function ($inner) use ($start): void {
                $inner->whereNull('last_auto_retried_at')
                    ->orWhere('last_auto_retried_at', '<', $start);
            });
        }

        return $query;
    }

    private function consideredToday(Campaign $campaign): bool
    {
        return $campaign->last_auto_retried_at !== null
            && $campaign->last_auto_retried_at->gte(now()->copy()->startOfDay());
    }

    private function queueOverLimit(string $queue, int $limit): bool
    {
        if (Queue::size($queue) > $limit) {
            return true;
        }

        return $queue === 'campaign-distribution' && DistributionScheduler::forCampaigns()->backlog() > $limit;
    }

    private function queueFor(string $kind): string
    {
        return $kind === self::KIND_DISTRIBUTION
            ? 'campaign-distribution'
            : (string) config('campaign_deletion.queue', 'campaign-deletion');
    }

    private function limitFor(string $kind): int
    {
        return $kind === self::KIND_DISTRIBUTION
            ? (int) config('campaign_auto_retry.max_pending_jobs', 25)
            : (int) config('campaign_auto_retry.max_pending_deletion_jobs', 25);
    }

    private function busyStatus(bool $distributionBusy, bool $deletionBusy, bool $manual): string
    {
        if ($distributionBusy && $deletionBusy) {
            return 'both_busy';
        }

        if ($distributionBusy) {
            return 'distribution_busy';
        }

        if ($deletionBusy) {
            return 'deletion_busy';
        }

        return 'nothing_eligible';
    }

    private function emptyMessage(string $status): string
    {
        return match ($status) {
            'both_busy' => 'Distribution and deletion queues are busy.',
            'distribution_busy' => 'Distribution queue is busy.',
            'deletion_busy' => 'Deletion queue is busy.',
            default => 'No partial campaigns are eligible for auto-retry.',
        };
    }

    private function scheduledWindowComplete(bool $manual, bool $distributionBusy, bool $deletionBusy): bool
    {
        if ($manual || $distributionBusy || $deletionBusy) {
            return false;
        }

        return ! $this->hasScheduledEligible();
    }

    private function hasScheduledEligible(): bool
    {
        $candidates = $this->candidates(false, false, false);

        foreach ($candidates as $items) {
            if ($items !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, int>  $byKind
     * @return array<string, mixed>
     */
    private function finish(
        bool $manual,
        string $status,
        string $message,
        int $considered,
        int $retried,
        array $byKind,
        bool $markFinished,
    ): array {
        $summary = [
            'ran_at' => now()->toIso8601String(),
            'manual' => $manual,
            'status' => $status,
            'message' => $message,
            'campaigns_considered' => $considered,
            'domains_retried' => $retried,
            'distribution_retried' => $byKind[self::KIND_DISTRIBUTION] ?? 0,
            'wipe_retried' => $byKind[self::KIND_WIPE] ?? 0,
            'domain_removal_retried' => $byKind[self::KIND_DOMAIN_REMOVAL] ?? 0,
            'link_removal_retried' => $byKind[self::KIND_LINK_REMOVAL] ?? 0,
        ];

        CampaignAutoRetryLastRun::put($summary);

        if ($markFinished) {
            CampaignAutoRetryLastRun::markDayFinished();
        } elseif (! $manual) {
            CampaignAutoRetryLastRun::clearDayFinished();
        }

        return $summary;
    }
}

<?php

namespace App\Services;

use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpBatchLinkRemoval;
use App\Support\AutoRetryPermanentDeleteError;
use App\Support\CoalesceWpBatchProgressUpdates;
use App\Support\DistributionScheduler;
use App\Support\WpBatchAutoRetryLastRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Selects settled failed batches, probes unique domains, and retries connected work.
 */
class RetryPartialWpBatchWork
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
        private ProbeWpDomainStatus $probeDomainStatus,
        private RetryFailedWpBatchDomains $retryFailedWpBatchDomains,
        private RetryFailedWpRemoteWipe $retryFailedRemoteWipe,
        private RetryFailedWpDomainRemoval $retryFailedDomainRemoval,
        private RetryFailedWpLinkRemovals $retryFailedLinkRemovals,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(bool $manual = false): array
    {
        $distributionBusy = $this->queueOverLimit('wp-distribution', (int) config('wp_auto_retry.max_pending_jobs', 25));
        $deletionBusy = $this->queueOverLimit((string) config('wp_deletion.queue', 'wp-deletion'), (int) config('wp_auto_retry.max_pending_deletion_jobs', 25));

        if ($distributionBusy && $deletionBusy) {
            return $this->finish($manual, 'both_busy', 'Distribution and deletion queues are busy.', 0, 0, [], false);
        }

        $candidates = $this->candidates($manual, $distributionBusy, $deletionBusy);
        $selected = $this->roundRobin($candidates, (int) config('wp_auto_retry.batch_limit', 10));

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
                static fn (int $id): bool => ($probeResults[$id] ?? null) === ProbeWpDomainStatus::STATE_CHECKING,
            ));

            if ($checking !== []) {
                continue;
            }

            $batch = $this->reloadEligible($item['wp_batch_id'], $kind, $manual);

            if ($batch === null) {
                continue;
            }

            $connected = array_values(array_filter(
                $needed,
                static fn (int $id): bool => ($probeResults[$id] ?? null) === ProbeWpDomainStatus::STATE_CONNECTED,
            ));

            $count = 0;

            if ($connected !== []) {
                $count = $this->retry($batch, $kind, $connected);

                if ($count > 0) {
                    $this->notify($batch, $kind);
                }
            }

            $batch->forceFill(['last_auto_retried_at' => now()])->save();
            $considered++;
            $retried += $count;
            $byKind[$kind] += $count;
        }

        $status = $considered > 0 ? 'started' : $this->busyStatus($distributionBusy, $deletionBusy, $manual);
        $message = $considered > 0
            ? 'Auto-retry considered '.$considered.' batch(es) and queued '.$retried.' domain(s).'
            : $this->emptyMessage($status);

        $complete = $manual
            ? false
            : $this->scheduledWindowComplete(false, $distributionBusy, $deletionBusy);

        return $this->finish($manual, $status, $message, $considered, $retried, $byKind, $complete);
    }

    public function scheduledDue(): bool
    {
        if (! (bool) config('wp_auto_retry.enabled', true)) {
            return false;
        }

        if (now()->format('H:i') < (string) config('wp_auto_retry.at', '00:00')) {
            return false;
        }

        if (WpBatchAutoRetryLastRun::dayFinished() && ! $this->hasScheduledEligible()) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, list<array{kind: string, batch_id: int, domain_ids: list<int>}>>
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
     * @return list<array{kind: string, batch_id: int, domain_ids: list<int>}>
     */
    private function distributionCandidates(bool $manual): array
    {
        $batches = $this->orderedBatches($manual)
            ->whereNotNull('completed_at')
            ->where('failed_count', '>', 0)
            ->whereNull('deletion_status')
            ->with(['wpBatchDomains' => function ($query): void {
                $query->whereNotNull('completed_at')
                    ->where('failed_links', '>', 0);
            }])
            ->get();

        $items = [];

        foreach ($batches as $batch) {
            if ($batch->isPaused() || $batch->hasActiveDeletionWork()) {
                continue;
            }

            $domainIds = [];

            foreach ($batch->wpBatchDomains as $batchDomain) {
                if ($this->retryFailedWpBatchDomains->retryableDomainCountFrom([$batchDomain]) > 0) {
                    $domainIds[] = (int) $batchDomain->wp_domain_id;
                }
            }

            if ($domainIds === []) {
                continue;
            }

            $items[] = [
                'kind' => self::KIND_DISTRIBUTION,
                'wp_batch_id' => (int) $batch->id,
                'domain_ids' => array_values(array_unique($domainIds)),
            ];
        }

        return $items;
    }

    /**
     * @return list<array{kind: string, batch_id: int, domain_ids: list<int>}>
     */
    private function wipeCandidates(bool $manual): array
    {
        return $this->remoteDeleteCandidates($manual, 'remote_failed', self::KIND_WIPE);
    }

    /**
     * @return list<array{kind: string, batch_id: int, domain_ids: list<int>}>
     */
    private function domainRemovalCandidates(bool $manual): array
    {
        return $this->remoteDeleteCandidates($manual, 'removing_domains_failed', self::KIND_DOMAIN_REMOVAL);
    }

    /**
     * @return list<array{kind: string, batch_id: int, domain_ids: list<int>}>
     */
    private function remoteDeleteCandidates(bool $manual, string $status, string $kind): array
    {
        $batches = $this->orderedBatches($manual)
            ->where('deletion_status', $status)
            ->with(['wpBatchDomains' => function ($query): void {
                $query->whereIn('remote_delete_status', ['pending', 'running', 'failed']);
            }])
            ->get();

        $items = [];

        foreach ($batches as $batch) {
            $inFlight = $batch->wpBatchDomains->contains(
                fn (WpBatchDomain $row): bool => in_array($row->remote_delete_status, ['pending', 'running'], true),
            );

            if ($inFlight) {
                continue;
            }

            $domainIds = [];

            foreach ($batch->wpBatchDomains as $batchDomain) {
                if ($batchDomain->remote_delete_status !== 'failed') {
                    continue;
                }

                if (AutoRetryPermanentDeleteError::matches($batchDomain->remote_delete_error)) {
                    continue;
                }

                $domainIds[] = (int) $batchDomain->wp_domain_id;
            }

            if ($domainIds === []) {
                continue;
            }

            $items[] = [
                'kind' => $kind,
                'wp_batch_id' => (int) $batch->id,
                'domain_ids' => array_values(array_unique($domainIds)),
            ];
        }

        return $items;
    }

    /**
     * @return list<array{kind: string, batch_id: int, domain_ids: list<int>}>
     */
    private function linkRemovalCandidates(bool $manual): array
    {
        $batches = $this->orderedBatches($manual)
            ->where('deletion_status', 'removing_links_failed')
            ->with('linkRemovals')
            ->get();

        $items = [];

        foreach ($batches as $batch) {
            $inFlight = $batch->linkRemovals->contains(
                fn (WpBatchLinkRemoval $row): bool => in_array($row->status, ['pending', 'running'], true),
            );

            if ($inFlight) {
                continue;
            }

            $domainIds = [];

            foreach ($batch->linkRemovals as $row) {
                if ($row->status !== 'failed') {
                    continue;
                }

                if (AutoRetryPermanentDeleteError::matches($row->last_error)) {
                    continue;
                }

                $domainIds[] = (int) $row->wp_domain_id;
            }

            if ($domainIds === []) {
                continue;
            }

            $items[] = [
                'kind' => self::KIND_LINK_REMOVAL,
                'wp_batch_id' => (int) $batch->id,
                'domain_ids' => array_values(array_unique($domainIds)),
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, list<array{kind: string, batch_id: int, domain_ids: list<int>}>>  $candidates
     * @return list<array{kind: string, batch_id: int, domain_ids: list<int>}>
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
     * @param  list<array{kind: string, batch_id: int, domain_ids: list<int>}>  $selected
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

    private function reloadEligible(int $batchId, string $kind, bool $manual): ?WpBatch
    {
        return DB::transaction(function () use ($batchId, $kind, $manual): ?WpBatch {
            $batch = WpBatch::query()->whereKey($batchId)->lockForUpdate()->first();

            if ($batch === null) {
                return null;
            }

            if (! $manual && $this->consideredToday($batch)) {
                return null;
            }

            return match ($kind) {
                self::KIND_DISTRIBUTION => $this->stillEligibleDistribution($batch) ? $batch : null,
                self::KIND_WIPE => $this->stillEligibleRemote($batch, 'remote_failed') ? $batch : null,
                self::KIND_DOMAIN_REMOVAL => $this->stillEligibleRemote($batch, 'removing_domains_failed') ? $batch : null,
                self::KIND_LINK_REMOVAL => $this->stillEligibleLinkRemoval($batch) ? $batch : null,
                default => null,
            };
        });
    }

    private function stillEligibleDistribution(WpBatch $batch): bool
    {
        return $batch->completed_at !== null
            && (int) $batch->failed_count > 0
            && ! $batch->isPaused()
            && ! $batch->hasActiveDeletionWork()
            && $this->retryFailedWpBatchDomains->retryableDomainCount($batch) > 0;
    }

    private function stillEligibleRemote(WpBatch $batch, string $status): bool
    {
        if ($batch->deletion_status !== $status) {
            return false;
        }

        $inFlight = WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->whereIn('remote_delete_status', ['pending', 'running'])
            ->exists();

        if ($inFlight) {
            return false;
        }

        return WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('remote_delete_status', 'failed')
            ->exists();
    }

    private function stillEligibleLinkRemoval(WpBatch $batch): bool
    {
        if ($batch->deletion_status !== 'removing_links_failed') {
            return false;
        }

        $inFlight = WpBatchLinkRemoval::query()
            ->where('wp_batch_id', $batch->id)
            ->whereIn('status', ['pending', 'running'])
            ->exists();

        if ($inFlight) {
            return false;
        }

        return WpBatchLinkRemoval::query()
            ->where('wp_batch_id', $batch->id)
            ->where('status', 'failed')
            ->exists();
    }

    /**
     * @param  list<int>  $domainIds
     */
    private function retry(WpBatch $batch, string $kind, array $domainIds): int
    {
        return match ($kind) {
            self::KIND_DISTRIBUTION => $this->retryFailedWpBatchDomains->handle($batch, $domainIds),
            self::KIND_WIPE => $this->retryFailedRemoteWipe->handle($batch, $domainIds),
            self::KIND_DOMAIN_REMOVAL => $this->retryFailedDomainRemoval->handle($batch, $domainIds),
            self::KIND_LINK_REMOVAL => $this->retryFailedLinkRemovals->handle($batch, $domainIds),
            default => 0,
        };
    }

    private function notify(WpBatch $batch, string $kind): void
    {
        if ($kind === self::KIND_DISTRIBUTION) {
            app(CoalesceWpBatchProgressUpdates::class)->push((int) $batch->id);
        }
    }

    /**
     * @return Builder<WpBatch>
     */
    private function orderedBatches(bool $manual): Builder
    {
        $query = WpBatch::query()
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

    private function consideredToday(WpBatch $batch): bool
    {
        return $batch->last_auto_retried_at !== null
            && $batch->last_auto_retried_at->gte(now()->copy()->startOfDay());
    }

    private function queueOverLimit(string $queue, int $limit): bool
    {
        if (Queue::size($queue) > $limit) {
            return true;
        }

        return $queue === 'wp-distribution' && DistributionScheduler::forWpBatches()->backlog() > $limit;
    }

    private function queueFor(string $kind): string
    {
        return $kind === self::KIND_DISTRIBUTION
            ? 'wp-distribution'
            : (string) config('wp_deletion.queue', 'wp-deletion');
    }

    private function limitFor(string $kind): int
    {
        return $kind === self::KIND_DISTRIBUTION
            ? (int) config('wp_auto_retry.max_pending_jobs', 25)
            : (int) config('wp_auto_retry.max_pending_deletion_jobs', 25);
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
            default => 'No partial WP batches are eligible for auto-retry.',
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
            'batches_considered' => $considered,
            'domains_retried' => $retried,
            'distribution_retried' => $byKind[self::KIND_DISTRIBUTION] ?? 0,
            'wipe_retried' => $byKind[self::KIND_WIPE] ?? 0,
            'domain_removal_retried' => $byKind[self::KIND_DOMAIN_REMOVAL] ?? 0,
            'link_removal_retried' => $byKind[self::KIND_LINK_REMOVAL] ?? 0,
        ];

        WpBatchAutoRetryLastRun::put($summary);

        if ($markFinished) {
            WpBatchAutoRetryLastRun::markDayFinished();
        } elseif (! $manual) {
            WpBatchAutoRetryLastRun::clearDayFinished();
        }

        return $summary;
    }
}

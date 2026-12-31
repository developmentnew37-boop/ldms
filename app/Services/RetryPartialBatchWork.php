<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\BatchLinkRemoval;
use App\Support\AppSettings;
use App\Support\AutoRetryLastRun;
use App\Support\AutoRetryPermanentDeleteError;
use App\Support\CoalesceBatchProgressUpdates;
use App\Support\DistributionScheduler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Selects settled failed batches, probes unique domains, and retries connected work.
 */
class RetryPartialBatchWork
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
        private ProbeDomainStatus $probeDomainStatus,
        private RetryFailedBatchDomains $retryFailedBatchDomains,
        private RetryFailedRemoteWipe $retryFailedRemoteWipe,
        private RetryFailedDomainRemoval $retryFailedDomainRemoval,
        private RetryFailedLinkRemovals $retryFailedLinkRemovals,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(bool $manual = false): array
    {
        $distributionBusy = $this->queueOverLimit('batch-distribution', AppSettings::autoRetryMaxPendingJobs());
        $deletionBusy = $this->queueOverLimit((string) config('batch_deletion.queue', 'batch-deletion'), AppSettings::autoRetryMaxPendingDeletionJobs());

        if ($distributionBusy && $deletionBusy) {
            return $this->finish($manual, 'both_busy', 'Distribution and deletion queues are busy.', 0, 0, [], false);
        }

        $candidates = $this->candidates($manual, $distributionBusy, $deletionBusy);
        $selected = $this->roundRobin($candidates, AppSettings::autoRetryBatchLimit());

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
                static fn (int $id): bool => ($probeResults[$id] ?? null) === ProbeDomainStatus::STATE_CHECKING,
            ));

            if ($checking !== []) {
                continue;
            }

            $batch = $this->reloadEligible($item['batch_id'], $kind, $manual);

            if ($batch === null) {
                continue;
            }

            $connected = array_values(array_filter(
                $needed,
                static fn (int $id): bool => ($probeResults[$id] ?? null) === ProbeDomainStatus::STATE_CONNECTED,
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
        if (! AppSettings::autoRetryEnabled()) {
            return false;
        }

        if (now()->format('H:i') < AppSettings::autoRetryAt()) {
            return false;
        }

        if (AutoRetryLastRun::dayFinished() && ! $this->hasScheduledEligible()) {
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
            ->with(['batchDomains' => function ($query): void {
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

            foreach ($batch->batchDomains as $batchDomain) {
                if ($this->retryFailedBatchDomains->retryableDomainCountFrom([$batchDomain]) > 0) {
                    $domainIds[] = (int) $batchDomain->domain_id;
                }
            }

            if ($domainIds === []) {
                continue;
            }

            $items[] = [
                'kind' => self::KIND_DISTRIBUTION,
                'batch_id' => (int) $batch->id,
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
            ->with(['batchDomains' => function ($query): void {
                $query->whereIn('remote_delete_status', ['pending', 'running', 'failed']);
            }])
            ->get();

        $items = [];

        foreach ($batches as $batch) {
            $inFlight = $batch->batchDomains->contains(
                fn (BatchDomain $row): bool => in_array($row->remote_delete_status, ['pending', 'running'], true),
            );

            if ($inFlight) {
                continue;
            }

            $domainIds = [];

            foreach ($batch->batchDomains as $batchDomain) {
                if ($batchDomain->remote_delete_status !== 'failed') {
                    continue;
                }

                if (AutoRetryPermanentDeleteError::matches($batchDomain->remote_delete_error)) {
                    continue;
                }

                $domainIds[] = (int) $batchDomain->domain_id;
            }

            if ($domainIds === []) {
                continue;
            }

            $items[] = [
                'kind' => $kind,
                'batch_id' => (int) $batch->id,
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
                fn (BatchLinkRemoval $row): bool => in_array($row->status, ['pending', 'running'], true),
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

                $domainIds[] = (int) $row->domain_id;
            }

            if ($domainIds === []) {
                continue;
            }

            $items[] = [
                'kind' => self::KIND_LINK_REMOVAL,
                'batch_id' => (int) $batch->id,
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

    private function reloadEligible(int $batchId, string $kind, bool $manual): ?Batch
    {
        return DB::transaction(function () use ($batchId, $kind, $manual): ?Batch {
            $batch = Batch::query()->whereKey($batchId)->lockForUpdate()->first();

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

    private function stillEligibleDistribution(Batch $batch): bool
    {
        return $batch->completed_at !== null
            && (int) $batch->failed_count > 0
            && ! $batch->isPaused()
            && ! $batch->hasActiveDeletionWork()
            && $this->retryFailedBatchDomains->retryableDomainCount($batch) > 0;
    }

    private function stillEligibleRemote(Batch $batch, string $status): bool
    {
        if ($batch->deletion_status !== $status) {
            return false;
        }

        $inFlight = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->whereIn('remote_delete_status', ['pending', 'running'])
            ->exists();

        if ($inFlight) {
            return false;
        }

        return BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('remote_delete_status', 'failed')
            ->exists();
    }

    private function stillEligibleLinkRemoval(Batch $batch): bool
    {
        if ($batch->deletion_status !== 'removing_links_failed') {
            return false;
        }

        $inFlight = BatchLinkRemoval::query()
            ->where('batch_id', $batch->id)
            ->whereIn('status', ['pending', 'running'])
            ->exists();

        if ($inFlight) {
            return false;
        }

        return BatchLinkRemoval::query()
            ->where('batch_id', $batch->id)
            ->where('status', 'failed')
            ->exists();
    }

    /**
     * @param  list<int>  $domainIds
     */
    private function retry(Batch $batch, string $kind, array $domainIds): int
    {
        return match ($kind) {
            self::KIND_DISTRIBUTION => $this->retryFailedBatchDomains->handle($batch, $domainIds),
            self::KIND_WIPE => $this->retryFailedRemoteWipe->handle($batch, $domainIds),
            self::KIND_DOMAIN_REMOVAL => $this->retryFailedDomainRemoval->handle($batch, $domainIds),
            self::KIND_LINK_REMOVAL => $this->retryFailedLinkRemovals->handle($batch, $domainIds),
            default => 0,
        };
    }

    private function notify(Batch $batch, string $kind): void
    {
        if ($kind === self::KIND_DISTRIBUTION) {
            app(CoalesceBatchProgressUpdates::class)->push((int) $batch->id);
        }
    }

    /**
     * @return Builder<Batch>
     */
    private function orderedBatches(bool $manual): Builder
    {
        $query = Batch::query()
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

    private function consideredToday(Batch $batch): bool
    {
        return $batch->last_auto_retried_at !== null
            && $batch->last_auto_retried_at->gte(now()->copy()->startOfDay());
    }

    private function queueOverLimit(string $queue, int $limit): bool
    {
        if (Queue::size($queue) > $limit) {
            return true;
        }

        return $queue === 'batch-distribution' && DistributionScheduler::forBatches()->backlog() > $limit;
    }

    private function queueFor(string $kind): string
    {
        return $kind === self::KIND_DISTRIBUTION
            ? 'batch-distribution'
            : (string) config('batch_deletion.queue', 'batch-deletion');
    }

    private function limitFor(string $kind): int
    {
        return $kind === self::KIND_DISTRIBUTION
            ? AppSettings::autoRetryMaxPendingJobs()
            : AppSettings::autoRetryMaxPendingDeletionJobs();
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
            default => 'No partial batches are eligible for auto-retry.',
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

        AutoRetryLastRun::put($summary);

        if ($markFinished) {
            AutoRetryLastRun::markDayFinished();
        } elseif (! $manual) {
            AutoRetryLastRun::clearDayFinished();
        }

        return $summary;
    }
}

<?php

namespace App\Support;

use App\Jobs\DistributeBatchToDomain;
use App\Jobs\DistributeCampaignToSite;
use App\Jobs\DistributeWpBatchToDomain;
use App\Models\BatchDomain;
use App\Models\CampaignSite;
use App\Models\WpBatchDomain;
use App\Services\RecordBatchDomainChunkResult;
use App\Services\RecordCampaignSiteChunkResult;
use App\Services\RecordWpBatchDomainChunkResult;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Hands out distribution work one group slot at a time.
 *
 * Unfinished rows wait in the database. Only as many rows per group as the
 * concurrency limit allows are claimed and queued, and each finished job
 * claims the next one. The stored claim token carries a state prefix so
 * recovery can tell a job that never started from one that died mid-run.
 */
final class DistributionScheduler
{
    private const QUEUED = 'queued:';

    private const RUNNING = 'running:';

    private const WAKE_TOLERANCE_SECONDS = 2;

    /**
     * Jobs waiting to be dispatched, drained iteratively so the sync driver
     * cannot nest one job inside another for every domain.
     *
     * @var list<array{0: self, 1: array{row_id: int, parent_id: int, target_id: int, group_id: int, token: string}}>
     */
    private static array $pendingDispatch = [];

    private static bool $dispatching = false;

    /**
     * @param  class-string<DistributeBatchToDomain|DistributeWpBatchToDomain|DistributeCampaignToSite>  $job
     * @param  class-string<Model>  $model
     * @param  class-string<RecordBatchDomainChunkResult|RecordWpBatchDomainChunkResult|RecordCampaignSiteChunkResult>  $recorder
     */
    private function __construct(
        private string $table,
        private string $parentTable,
        private string $parentColumn,
        private string $domainTable,
        private string $domainColumn,
        private string $groupColumn,
        private string $targetColumn,
        private string $config,
        private string $job,
        private string $model,
        private string $recorder,
    ) {}

    public static function forBatches(): self
    {
        return new self(
            'batch_domains', 'batches', 'batch_id', 'domains', 'domain_id', 'group_id', 'domain_id',
            'batch_distribution', DistributeBatchToDomain::class, BatchDomain::class, RecordBatchDomainChunkResult::class,
        );
    }

    public static function forWpBatches(): self
    {
        return new self(
            'wp_batch_domains', 'wp_batches', 'wp_batch_id', 'wp_domains', 'wp_domain_id', 'wp_group_id', 'wp_domain_id',
            'wp_distribution', DistributeWpBatchToDomain::class, WpBatchDomain::class, RecordWpBatchDomainChunkResult::class,
        );
    }

    public static function forCampaigns(): self
    {
        return new self(
            'campaign_sites', 'campaigns', 'campaign_id', 'campaign_domains', 'campaign_domain_id', 'campaign_group_id', 'id',
            'campaign_distribution', DistributeCampaignToSite::class, CampaignSite::class, RecordCampaignSiteChunkResult::class,
        );
    }

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        return [self::forBatches(), self::forWpBatches(), self::forCampaigns()];
    }

    /**
     * Fill free slots in every group that has unfinished rows in this batch.
     */
    public function fillForParent(int $parentId): int
    {
        if (DB::table($this->parentTable)->where('id', $parentId)->whereNull('started_at')->exists()) {
            DB::table($this->parentTable)->where('id', $parentId)->update(['started_at' => $this->stamp(now())]);
        }

        $groupIds = $this->openRows()
            ->where('r.'.$this->parentColumn, $parentId)
            ->distinct()
            ->pluck('d.'.$this->groupColumn);

        $claims = [];

        foreach ($groupIds->shuffle() as $groupId) {
            array_push($claims, ...$this->claimFreeSlots((int) $groupId));
        }

        return $this->dispatch($claims);
    }

    /**
     * Refill a group after one of its jobs ended, rotating to the next batch.
     */
    public function fillAfter(?int $groupId, int $parentId, ?int $excludeRowId = null): int
    {
        if ($groupId === null) {
            return 0;
        }

        return $this->dispatch($this->claimFreeSlots($groupId, $parentId, $excludeRowId));
    }

    /**
     * Wake a delayed row, preferring it when its group has a free slot.
     */
    public function wake(int $parentId, int $targetId): int
    {
        $row = $this->openRows()
            ->where('r.'.$this->parentColumn, $parentId)
            ->where('r.'.$this->targetColumn, $targetId)
            ->first(['r.id', 'd.'.$this->groupColumn.' as group_id']);

        if ($row === null) {
            return 0;
        }

        return $this->dispatch($this->claimFreeSlots((int) $row->group_id, preferredRowId: (int) $row->id));
    }

    /**
     * Mark a claimed row as running. False when the claim is no longer this job's.
     */
    public function start(int $rowId, string $token): bool
    {
        return $this->claimed($rowId, $token)->update([
            'distribution_claim_token' => self::RUNNING.$token,
            'distribution_claimed_at' => $this->stamp(now()),
        ]) === 1;
    }

    public function owns(int $rowId, string $token): bool
    {
        return $this->claimed($rowId, $token)->exists();
    }

    /**
     * Claim one specific row for a job that was queued without a claim.
     */
    public function claimRow(int $rowId, int $groupId): ?string
    {
        return DB::transaction(function () use ($rowId, $groupId): ?string {
            $this->lockGroup($groupId);

            if ($this->activeClaims($groupId) >= $this->limit()) {
                return null;
            }

            $token = (string) Str::uuid();

            $updated = DB::table($this->table)
                ->where('id', $rowId)
                ->whereNull('completed_at')
                ->whereNull('distribution_claim_token')
                ->update([
                    'distribution_claim_token' => self::RUNNING.$token,
                    'distribution_claimed_at' => $this->stamp(now()),
                ]);

            return $updated === 1 ? $token : null;
        });
    }

    public function release(int $rowId, string $token): void
    {
        $this->claimed($rowId, $token)->update([
            'distribution_claim_token' => null,
            'distribution_claimed_at' => null,
        ]);
    }

    /**
     * Unfinished rows of active batches, including those still waiting for a slot.
     */
    public function backlog(): int
    {
        return $this->activeRows()->count();
    }

    /**
     * Drop expired claims and refill every group with waiting rows.
     */
    public function recover(): int
    {
        $expired = DB::table($this->table)
            ->whereNotNull('distribution_claim_token')
            ->where('distribution_claimed_at', '<', $this->stamp(now()->subSeconds($this->leaseSeconds())))
            ->get(['id', 'distribution_claim_token', 'completed_at', 'attempts']);

        foreach ($expired as $row) {
            $this->expire($row);
        }

        $groupIds = $this->readyRows()
            ->distinct()
            ->pluck('d.'.$this->groupColumn);

        $claims = [];

        foreach ($groupIds as $groupId) {
            array_push($claims, ...$this->claimFreeSlots((int) $groupId));
        }

        return $this->dispatch($claims);
    }

    private function expire(object $row): void
    {
        $wasRunning = $row->completed_at === null
            && str_starts_with((string) $row->distribution_claim_token, self::RUNNING);

        $updates = [
            'distribution_claim_token' => null,
            'distribution_claimed_at' => null,
        ];

        if ($wasRunning) {
            $updates['attempts'] = DB::raw('attempts + 1');
        }

        $cleared = DB::table($this->table)
            ->where('id', $row->id)
            ->where('distribution_claim_token', $row->distribution_claim_token)
            ->where('distribution_claimed_at', '<', $this->stamp(now()->subSeconds($this->leaseSeconds())))
            ->update($updates);

        if ($cleared === 0 || ! $wasRunning) {
            return;
        }

        if ((int) $row->attempts + 1 < (int) config($this->config.'.max_send_attempts', 5)) {
            return;
        }

        $model = $this->model::query()->find($row->id);

        if ($model !== null) {
            app($this->recorder)->failRemainingChunks($model, 'Distribution stopped unexpectedly too many times.');
        }
    }

    /**
     * @return list<array{row_id: int, parent_id: int, target_id: int, group_id: int, token: string}>
     */
    private function claimFreeSlots(int $groupId, ?int $afterParentId = null, ?int $excludeRowId = null, ?int $preferredRowId = null): array
    {
        return DB::transaction(function () use ($groupId, $afterParentId, $excludeRowId, $preferredRowId): array {
            $this->lockGroup($groupId);

            $parent = 'r.'.$this->parentColumn;
            $columns = ['r.id', $parent.' as parent_id', 'r.'.$this->targetColumn.' as target_id'];

            /** @var array<int, int> $active */
            $active = $this->openRows()
                ->where('d.'.$this->groupColumn, $groupId)
                ->whereNotNull('r.distribution_claim_token')
                ->groupBy($parent)
                ->selectRaw($parent.' as parent_id, count(*) as total')
                ->pluck('total', 'parent_id')
                ->map(static fn (mixed $total): int => (int) $total)
                ->all();

            $free = $this->limit() - array_sum($active);

            if ($free <= 0) {
                return [];
            }

            $picked = [];

            if ($preferredRowId !== null) {
                $dueBy = $this->ignoresDelays() ? null : now()->addSeconds(self::WAKE_TOLERANCE_SECONDS);
                $preferred = $this->readyRows($dueBy)->where('r.id', $preferredRowId)->first($columns);

                if ($preferred !== null) {
                    $picked[] = $preferred;
                    $active[(int) $preferred->parent_id] = ($active[(int) $preferred->parent_id] ?? 0) + 1;
                    $excludeRowId = $preferredRowId;
                    $free--;
                }
            }

            if ($free > 0) {
                $ready = $this->readyRows()
                    ->where('d.'.$this->groupColumn, $groupId)
                    ->when($excludeRowId !== null, fn (Builder $query) => $query->where('r.id', '!=', $excludeRowId));

                $candidates = (clone $ready)
                    ->selectRaw($parent.' as parent_id, count(*) as total')
                    ->groupBy($parent)
                    ->orderBy($parent)
                    ->pluck('total', 'parent_id')
                    ->map(static fn (mixed $total): int => (int) $total)
                    ->all();

                foreach ($this->shareSlots($candidates, $active, $free, $afterParentId ?? 0) as $parentId => $slots) {
                    array_push($picked, ...(clone $ready)->where($parent, $parentId)->orderBy('r.id')->limit($slots)->get($columns)->all());
                }
            }

            $claims = [];
            $claimedAt = $this->stamp(now());

            foreach ($picked as $row) {
                $token = (string) Str::uuid();

                $updated = DB::table($this->table)
                    ->where('id', $row->id)
                    ->whereNull('completed_at')
                    ->whereNull('distribution_claim_token')
                    ->update([
                        'distribution_claim_token' => self::QUEUED.$token,
                        'distribution_claimed_at' => $claimedAt,
                    ]);

                if ($updated === 1) {
                    $claims[] = [
                        'row_id' => (int) $row->id,
                        'parent_id' => (int) $row->parent_id,
                        'target_id' => (int) $row->target_id,
                        'group_id' => $groupId,
                        'token' => $token,
                    ];
                }
            }

            return $claims;
        });
    }

    /**
     * Give each slot to the batch using the fewest, rotating on ties.
     *
     * @param  array<int, int>  $candidates
     * @param  array<int, int>  $active
     * @return array<int, int>
     */
    private function shareSlots(array $candidates, array $active, int $free, int $afterParentId): array
    {
        $order = array_keys($candidates);
        usort($order, static fn (int $a, int $b): int => [$a <= $afterParentId, $a] <=> [$b <= $afterParentId, $b]);

        $shares = [];

        for ($slot = 0; $slot < $free; $slot++) {
            $chosen = null;

            foreach ($order as $parentId) {
                if (($shares[$parentId] ?? 0) >= $candidates[$parentId]) {
                    continue;
                }

                if ($chosen === null || ($active[$parentId] ?? 0) < ($active[$chosen] ?? 0)) {
                    $chosen = $parentId;
                }
            }

            if ($chosen === null) {
                break;
            }

            $shares[$chosen] = ($shares[$chosen] ?? 0) + 1;
            $active[$chosen] = ($active[$chosen] ?? 0) + 1;
        }

        return $shares;
    }

    /**
     * @param  list<array{row_id: int, parent_id: int, target_id: int, group_id: int, token: string}>  $claims
     */
    private function dispatch(array $claims): int
    {
        if ($claims === []) {
            return 0;
        }

        DB::afterCommit(function () use ($claims): void {
            foreach ($claims as $claim) {
                self::$pendingDispatch[] = [$this, $claim];
            }

            self::drain();
        });

        return count($claims);
    }

    private static function drain(): void
    {
        if (self::$dispatching) {
            return;
        }

        self::$dispatching = true;

        try {
            while (($next = array_shift(self::$pendingDispatch)) !== null) {
                [$scheduler, $claim] = $next;

                $job = new $scheduler->job($claim['parent_id'], $claim['target_id']);
                $job->claimToken = $claim['token'];
                $job->claimGroupId = $claim['group_id'];

                try {
                    dispatch($job);
                } catch (Throwable $exception) {
                    $scheduler->release($claim['row_id'], $claim['token']);

                    throw $exception;
                }
            }
        } catch (Throwable $exception) {
            foreach (self::$pendingDispatch as [$scheduler, $claim]) {
                $scheduler->release($claim['row_id'], $claim['token']);
            }

            self::$pendingDispatch = [];

            throw $exception;
        } finally {
            self::$dispatching = false;
        }
    }

    private function openRows(): Builder
    {
        return DB::table($this->table.' as r')
            ->join($this->domainTable.' as d', 'd.id', '=', 'r.'.$this->domainColumn)
            ->whereNull('r.completed_at');
    }

    /**
     * Deletion status is ignored on purpose: removing one domain mid-run
     * completes only that row, and the rest of the batch keeps going.
     */
    private function activeRows(): Builder
    {
        return $this->openRows()
            ->join($this->parentTable.' as p', 'p.id', '=', 'r.'.$this->parentColumn)
            ->whereNotNull('p.started_at')
            ->whereNull('p.completed_at')
            ->whereNull('p.paused_at');
    }

    private function readyRows(CarbonInterface|false|null $dueBy = false): Builder
    {
        $query = $this->activeRows()->whereNull('r.distribution_claim_token');

        if ($dueBy === null) {
            return $query;
        }

        $due = $this->stamp($dueBy === false ? now() : $dueBy);

        return $query->where(function (Builder $inner) use ($due): void {
            $inner->whereNull('r.next_attempt_at')->orWhere('r.next_attempt_at', '<=', $due);
        });
    }

    private function activeClaims(int $groupId): int
    {
        return $this->openRows()
            ->where('d.'.$this->groupColumn, $groupId)
            ->whereNotNull('r.distribution_claim_token')
            ->count();
    }

    private function claimed(int $rowId, string $token): Builder
    {
        return DB::table($this->table)
            ->where('id', $rowId)
            ->whereIn('distribution_claim_token', [self::QUEUED.$token, self::RUNNING.$token]);
    }

    private function lockGroup(int $groupId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['distribution:'.$this->table.':'.$groupId]);
    }

    private function limit(): int
    {
        return max(1, (int) config($this->config.'.max_concurrent_per_group', 5));
    }

    /**
     * Outlasts the queue's own redelivery window so a crashed job is retried first.
     */
    private function leaseSeconds(): int
    {
        $connection = (string) config('queue.default');
        $retryAfter = (int) config('queue.connections.'.$connection.'.retry_after', 660);
        $timeout = (int) config($this->config.'.job_timeout_seconds', 120);

        return max(900, $retryAfter + 240, $timeout + 240);
    }

    private function ignoresDelays(): bool
    {
        $connection = (string) config('queue.default');

        return config('queue.connections.'.$connection.'.driver') === 'sync';
    }

    private function stamp(CarbonInterface $time): string
    {
        return $time->format('Y-m-d H:i:sP');
    }
}

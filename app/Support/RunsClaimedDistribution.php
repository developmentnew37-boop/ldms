<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Throwable;

/**
 * Claim lifecycle shared by the distribution jobs.
 *
 * Jobs queued without a claim token (queued before claims existed, or run
 * directly) claim their own row when the group has room. They leave refilling
 * to claimed jobs and the recovery check.
 */
trait RunsClaimedDistribution
{
    public ?string $claimToken = null;

    public ?int $claimGroupId = null;

    abstract protected function distributionScheduler(): DistributionScheduler;

    protected function claimedUniqueId(string $id): string
    {
        return $this->claimToken === null ? $id : $id.':'.$this->claimToken;
    }

    protected function refillMissingRow(int $parentId, ?int $rowId): void
    {
        if ($this->claimToken === null) {
            return;
        }

        $scheduler = $this->distributionScheduler();

        if ($rowId !== null) {
            $scheduler->release($rowId, $this->claimToken);
        }

        $scheduler->fillAfter($this->claimGroupId, $parentId);
    }

    /**
     * @param  Closure(): bool  $shouldRun  Runs the early checks; false ends the job.
     * @param  Closure(): ?Lock  $acquireSlot
     * @param  Closure(): void  $work
     */
    protected function runClaimed(
        int $parentId,
        int $rowId,
        int $groupId,
        GroupConcurrencyLimiter $limiter,
        Closure $shouldRun,
        Closure $acquireSlot,
        Closure $work,
    ): void {
        $scheduler = $this->distributionScheduler();
        $token = $this->claimToken;

        if ($token !== null && ! $scheduler->start($rowId, $token)) {
            return;
        }

        $refill = $token !== null;

        try {
            if (! $shouldRun()) {
                return;
            }

            $token ??= $scheduler->claimRow($rowId, $groupId);

            if ($token === null) {
                return;
            }

            $slot = $acquireSlot();

            if ($slot === null) {
                // The slot holder refills when it ends; recovery covers stale locks.
                $refill = false;

                return;
            }

            try {
                $work();
            } finally {
                $limiter->release($slot);
            }
        } catch (Throwable $exception) {
            if ($this->claimToken !== null) {
                // Keep the claim so the queue's retry of this job can resume it.
                $token = null;
            }

            throw $exception;
        } finally {
            if ($token !== null) {
                $scheduler->release($rowId, $token);

                if ($refill) {
                    $scheduler->fillAfter($groupId, $parentId, $rowId);

                    if ($this->claimGroupId !== null && $this->claimGroupId !== $groupId) {
                        $scheduler->fillAfter($this->claimGroupId, $parentId, $rowId);
                    }
                }
            }
        }
    }

    /**
     * @param  Closure(): void  $fail
     */
    protected function failClaimed(int $parentId, ?int $rowId, Closure $fail): void
    {
        if ($this->claimToken === null) {
            $fail();

            return;
        }

        $scheduler = $this->distributionScheduler();

        if ($rowId !== null) {
            if (! $scheduler->owns($rowId, $this->claimToken)) {
                return;
            }

            $fail();
            $scheduler->release($rowId, $this->claimToken);
        }

        $scheduler->fillAfter($this->claimGroupId, $parentId, $rowId);
    }
}

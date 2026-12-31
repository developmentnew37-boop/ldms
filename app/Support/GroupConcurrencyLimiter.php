<?php

namespace App\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * Caps how many domains from one Group (shared hosting) may run at once.
 *
 * Uses Laravel Cache locks so database cache works today and Redis can be
 * swapped in later via CACHE_STORE without changing callers.
 */
final class GroupConcurrencyLimiter
{
    /**
     * Try to reserve one of the group's concurrency slots.
     *
     * @return Lock|null Held lock the caller must release, or null if the group is full
     */
    public function acquire(int|string $groupKey, ?int $max = null, ?int $ttlSeconds = null): ?Lock
    {
        $max = $max ?? (int) config('batch_distribution.max_concurrent_per_group', 5);
        $ttlSeconds = $ttlSeconds ?? (int) config('batch_distribution.group_slot_ttl_seconds', 150);
        $max = max(1, $max);
        $ttlSeconds = max(30, $ttlSeconds);

        for ($slot = 0; $slot < $max; $slot++) {
            $lock = Cache::lock($this->slotKey($groupKey, $slot), $ttlSeconds);

            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    public function release(?Lock $lock): void
    {
        if ($lock === null) {
            return;
        }

        try {
            $lock->release();
        } catch (\Throwable) {
            // Lock may already have expired via TTL after a long run.
        }
    }

    private function slotKey(int|string $groupKey, int $slot): string
    {
        return "batch-distribution:group:{$groupKey}:slot:{$slot}";
    }
}

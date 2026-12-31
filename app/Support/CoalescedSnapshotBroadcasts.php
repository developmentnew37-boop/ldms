<?php

namespace App\Support;

use Closure;

abstract class CoalescedSnapshotBroadcasts extends CoalescedBroadcasts
{
    protected function flushDelayMs(): int
    {
        return 750;
    }

    /**
     * @param  Closure(bool): array<string, mixed>  $present
     */
    protected function pushSnapshot(int $ownerId, Closure $present): void
    {
        $this->guarded($ownerId, function () use ($ownerId, $present): void {
            foreach ([$ownerId, null] as $userId) {
                $snapshot = $present($userId === null);

                $this->guarded($userId, function () use ($userId, $snapshot): void {
                    $this->mutateBuffer($userId, function (array $entries) use ($snapshot): array {
                        $entries[(int) $snapshot['id']] = $snapshot;

                        return $entries;
                    });
                    $this->scheduleFlush($userId);
                });
            }
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pull(?int $userId): array
    {
        return array_values($this->pullEntries($userId));
    }
}

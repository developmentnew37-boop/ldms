<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared buffering, delivery, and recovery for coalesced realtime updates.
 *
 * Each channel keeps one map of pending entries keyed by record id. A flush moves
 * that map into an in-flight copy so a killed worker's updates can be requeued.
 */
abstract class CoalescedBroadcasts
{
    public const JOB_TIMEOUT_SECONDS = 30;

    private const SCHEDULE_TTL_SECONDS = 60;

    private const BUFFER_TTL_SECONDS = 300;

    private const IN_FLIGHT_TTL_SECONDS = 900;

    private const RUN_LOCK_SECONDS = 40;

    private const MAX_FAILURES = 5;

    private const SEND_BUDGET_SECONDS = 10;

    /**
     * @var list<int>
     */
    private const RETRY_DELAYS_SECONDS = [1, 2, 5, 10];

    private const REGISTRY_KEY = 'broadcast-recovery:channels';

    /**
     * @var list<class-string<self>>
     */
    public const COALESCERS = [
        CoalesceBatchProgressUpdates::class,
        CoalesceBatchRemoteDeleteUpdates::class,
        CoalesceDomainConnectionUpdates::class,
        CoalesceDomainImportUpdates::class,
        CoalesceCampaignProgressUpdates::class,
        CoalesceCampaignRemoteDeleteUpdates::class,
        CoalesceCampaignDomainConnectionUpdates::class,
        CoalesceCampaignDomainImportUpdates::class,
        CoalesceWpBatchProgressUpdates::class,
        CoalesceWpBatchRemoteDeleteUpdates::class,
        CoalesceWpDomainConnectionUpdates::class,
        CoalesceWpDomainImportUpdates::class,
    ];

    abstract protected function prefix(): string;

    /**
     * @return class-string
     */
    abstract protected function flushJob(): string;

    protected function flushDelayMs(): int
    {
        return 1000;
    }

    /**
     * Combine a recovered entry with one that arrived after it.
     */
    protected function mergeRecovered(mixed $older, mixed $newer): mixed
    {
        return $newer;
    }

    /**
     * What is left of an entry after one piece of its payload was sent.
     *
     * @param  array<string, mixed>  $piece
     */
    protected function remainingAfterSent(mixed $entry, array $piece): mixed
    {
        return $entry;
    }

    /**
     * @param  Closure(array<int, mixed>): list<array<string, mixed>>  $buildPayload
     * @param  Closure(list<array<string, mixed>>): object  $makeEvent
     */
    public function flush(?int $userId, ?Job $job, Closure $buildPayload, Closure $makeEvent): void
    {
        BroadcastWorkerGuard::arm($job);
        Cache::forget($this->scheduleKey($userId));

        $runLock = $this->runLock($userId);

        if (! $runLock->get()) {
            return;
        }

        $retryDelay = null;

        try {
            $this->recoverInFlight($userId);

            $entries = $this->claim($userId);

            if ($entries !== []) {
                $retryDelay = $this->deliver($userId, $entries, $buildPayload, $makeEvent);
            }
        } finally {
            $runLock->release();
        }

        if (Cache::has($this->bufferKey($userId))) {
            $this->scheduleFlush($userId, $retryDelay);
        }
    }

    /**
     * Requeue updates left behind by workers that died mid-flush.
     */
    public static function recoverAbandoned(): int
    {
        $recovered = 0;

        /** @var array<string, array{class: string, user_id: int|null}> $channels */
        $channels = Cache::get(self::REGISTRY_KEY, []);

        foreach ($channels as $channel) {
            if (! in_array($channel['class'], self::COALESCERS, true)) {
                continue;
            }

            $coalescer = app($channel['class']);
            $userId = $channel['user_id'];
            $runLock = $coalescer->runLock($userId);

            if (! $runLock->get()) {
                continue;
            }

            $retryDelay = null;

            try {
                $wasAbandoned = $coalescer->recoverInFlight($userId, $retryDelay);

                if (! $wasAbandoned) {
                    $coalescer->unregister($userId);
                }
            } finally {
                $runLock->release();
            }

            if ($wasAbandoned) {
                $recovered++;
            }

            if (Cache::has($coalescer->bufferKey($userId))) {
                $coalescer->scheduleFlush($userId, $retryDelay);
            }
        }

        return $recovered;
    }

    /**
     * @param  Closure(array<int, mixed>): array<int, mixed>  $mutate
     */
    protected function bufferFor(int $ownerId, Closure $mutate): void
    {
        foreach ([$ownerId, null] as $userId) {
            $this->guarded($userId, function () use ($userId, $mutate): void {
                $this->mutateBuffer($userId, $mutate);
                $this->scheduleFlush($userId);
            });
        }
    }

    protected function guarded(?int $userId, Closure $callback): void
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            try {
                $shouldLog = Cache::add($this->bufferKey($userId).':push-error', true, 60);
            } catch (Throwable) {
                $shouldLog = true;
            }

            if ($shouldLog) {
                Log::warning('Could not queue realtime update.', [
                    ...$this->logContext($userId),
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return array<int, mixed>
     */
    protected function pullEntries(?int $userId): array
    {
        Cache::forget($this->scheduleKey($userId));

        return $this->locked($userId, fn (): array => Cache::pull($this->bufferKey($userId), []));
    }

    /**
     * @param  array<int, mixed>  $entries
     */
    private function restoreEntries(?int $userId, array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $this->mutateBuffer($userId, fn (array $current): array => $this->mergeEntries($entries, $current));
    }

    /**
     * @param  array<int, mixed>  $entries
     * @param  Closure(array<int, mixed>): list<array<string, mixed>>  $buildPayload
     * @param  Closure(list<array<string, mixed>>): object  $makeEvent
     */
    private function deliver(?int $userId, array $entries, Closure $buildPayload, Closure $makeEvent): ?int
    {
        $startedAt = microtime(true);
        $remaining = $entries;

        try {
            $payload = $buildPayload($entries);
            $chunks = (new BroadcastPayloadSplitter($makeEvent))->split($payload);
            $lastChunkById = [];

            foreach ($chunks as $index => $chunk) {
                foreach ($chunk as $piece) {
                    $lastChunkById[(int) $piece['id']] = $index;
                }
            }

            $remaining = array_intersect_key($remaining, $lastChunkById);

            foreach ($chunks as $index => $chunk) {
                if ($index > 0 && microtime(true) - $startedAt >= self::SEND_BUDGET_SECONDS) {
                    $this->finish($userId, $remaining, failed: false);

                    return null;
                }

                broadcast($makeEvent($chunk));

                foreach ($chunk as $piece) {
                    $id = (int) $piece['id'];

                    if ($lastChunkById[$id] === $index) {
                        unset($remaining[$id]);
                    } else {
                        $remaining[$id] = $this->remainingAfterSent($remaining[$id], $piece);
                    }
                }

                if ($remaining !== []) {
                    Cache::put($this->inFlightKey($userId), $remaining, self::IN_FLIGHT_TTL_SECONDS);
                }
            }
        } catch (Throwable $exception) {
            Log::warning('Realtime update failed.', [
                ...$this->logContext($userId),
                'error' => $exception->getMessage(),
            ]);

            return $this->finish($userId, $remaining, failed: true);
        }

        return $this->finish($userId, [], failed: false);
    }

    /**
     * @return array<int, mixed>
     */
    private function claim(?int $userId): array
    {
        if (! Cache::has($this->bufferKey($userId))) {
            return [];
        }

        $this->mutateRegistry(function (array $channels) use ($userId): array {
            $channels[$this->bufferKey($userId)] = ['class' => static::class, 'user_id' => $userId];

            return $channels;
        });

        return $this->locked($userId, function () use ($userId): array {
            $entries = Cache::get($this->bufferKey($userId), []);
            Cache::put($this->inFlightKey($userId), $entries, self::IN_FLIGHT_TTL_SECONDS);
            Cache::forget($this->bufferKey($userId));

            return $entries;
        });
    }

    private function recoverInFlight(?int $userId, ?int &$retryDelay = null): bool
    {
        /** @var array<int, mixed>|null $entries */
        $entries = Cache::get($this->inFlightKey($userId));

        if ($entries === null || $entries === []) {
            return false;
        }

        Log::warning('Recovering realtime updates from a stopped broadcast worker.', [
            ...$this->logContext($userId),
            'updates' => count($entries),
        ]);

        $retryDelay = $this->finish($userId, $entries, failed: true);

        return true;
    }

    /**
     * @param  array<int, mixed>  $remaining
     */
    private function finish(?int $userId, array $remaining, bool $failed): ?int
    {
        $delay = null;
        $failuresKey = $this->bufferKey($userId).':failures';

        if (! $failed) {
            Cache::forget($failuresKey);
            $this->restoreEntries($userId, $remaining);
        } else {
            $failures = (int) Cache::get($failuresKey, 0) + 1;

            if ($failures >= self::MAX_FAILURES) {
                Log::error('Dropped realtime updates after repeated failures.', [
                    ...$this->logContext($userId),
                    'failures' => $failures,
                    'updates' => count($remaining),
                ]);
                Cache::forget($failuresKey);
            } else {
                Cache::put($failuresKey, $failures, self::BUFFER_TTL_SECONDS);
                $this->restoreEntries($userId, $remaining);
                $delay = self::RETRY_DELAYS_SECONDS[$failures - 1] * 1000;
            }
        }

        Cache::forget($this->inFlightKey($userId));
        $this->unregister($userId);

        return $delay;
    }

    /**
     * @param  array<int, mixed>  $older
     * @param  array<int, mixed>  $newer
     * @return array<int, mixed>
     */
    private function mergeEntries(array $older, array $newer): array
    {
        foreach ($newer as $id => $entry) {
            $older[$id] = array_key_exists($id, $older) ? $this->mergeRecovered($older[$id], $entry) : $entry;
        }

        return $older;
    }

    /**
     * @param  Closure(array<int, mixed>): array<int, mixed>  $mutate
     */
    protected function mutateBuffer(?int $userId, Closure $mutate): void
    {
        $this->locked($userId, function () use ($userId, $mutate): void {
            $key = $this->bufferKey($userId);
            Cache::put($key, $mutate(Cache::get($key, [])), self::BUFFER_TTL_SECONDS);
        });
    }

    protected function scheduleFlush(?int $userId, ?int $delayMs = null): void
    {
        $key = $this->scheduleKey($userId);

        if (! Cache::add($key, true, self::SCHEDULE_TTL_SECONDS)) {
            return;
        }

        try {
            $job = $this->flushJob();
            $job::dispatch($userId)->delay(now()->addMilliseconds($delayMs ?? $this->flushDelayMs()));
        } catch (Throwable $exception) {
            Cache::forget($key);

            throw $exception;
        }
    }

    private function unregister(?int $userId): void
    {
        $this->mutateRegistry(function (array $channels) use ($userId): array {
            unset($channels[$this->bufferKey($userId)]);

            return $channels;
        });
    }

    /**
     * @param  Closure(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function mutateRegistry(Closure $mutate): void
    {
        $this->withLock(self::REGISTRY_KEY, function () use ($mutate): void {
            Cache::put(self::REGISTRY_KEY, $mutate(Cache::get(self::REGISTRY_KEY, [])), self::IN_FLIGHT_TTL_SECONDS);
        });
    }

    private function locked(?int $userId, Closure $callback): mixed
    {
        return $this->withLock($this->bufferKey($userId), $callback);
    }

    private function withLock(string $key, Closure $callback): mixed
    {
        return Cache::lock($key.':lock', 5)->betweenBlockedAttemptsSleepFor(10)->block(3, $callback);
    }

    private function runLock(?int $userId): Lock
    {
        return Cache::lock($this->bufferKey($userId).':running', self::RUN_LOCK_SECONDS);
    }

    private function bufferKey(?int $userId): string
    {
        return $this->prefix().':'.($userId === null ? 'admin' : 'user:'.$userId).':pending';
    }

    private function inFlightKey(?int $userId): string
    {
        return $this->bufferKey($userId).':in-flight';
    }

    private function scheduleKey(?int $userId): string
    {
        return $this->bufferKey($userId).':scheduled';
    }

    /**
     * @return array{channel: string, job: string}
     */
    private function logContext(?int $userId): array
    {
        return [
            'channel' => $this->prefix().':'.($userId === null ? 'admin' : 'user:'.$userId),
            'job' => class_basename($this->flushJob()),
        ];
    }
}

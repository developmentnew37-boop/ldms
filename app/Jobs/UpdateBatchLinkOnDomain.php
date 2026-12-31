<?php

namespace App\Jobs;

use App\Models\Batch;
use App\Models\BatchLinkUpdate;
use App\Models\Domain;
use App\Services\FinalizeBatchLinkUpdate;
use App\Services\UpdateRemoteBatchLinkUrl;
use App\Support\CoalesceBatchRemoteDeleteUpdates;
use App\Support\DomainHost;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Selected-link URL update for one domain (remote update-url).
 *
 * Soft/host-pressure/budget continues → ContinueUpdateBatchLinkOnDomain.
 * Local Link URL is applied only after FinalizeBatchLinkUpdate succeeds for all sites.
 */
class UpdateBatchLinkOnDomain implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public int $uniqueFor = 3600;

    public function __construct(public int $batchId, public int $domainId)
    {
        $this->onQueue((string) config('batch_deletion.queue', 'batch-deletion'));
        $this->tries = (int) config('batch_deletion.queue_tries', 100);
        $this->timeout = (int) config('batch_deletion.job_timeout_seconds', 60);
    }

    public function uniqueId(): string
    {
        return 'update-link:'.$this->batchId.':'.$this->domainId;
    }

    public function handle(UpdateRemoteBatchLinkUrl $updater, FinalizeBatchLinkUpdate $finalize, RemoteBatchIdCollision $collision): void
    {
        $batch = Batch::query()->find($this->batchId);

        if ($batch === null || ! $this->updateIsActive($batch)) {
            return;
        }

        $domain = Domain::query()->find($this->domainId);

        if ($domain === null) {
            return;
        }

        $deadline = microtime(true) + max(5, $this->timeout - 5);
        $maxAttempts = (int) config('batch_deletion.link_operation_max_send_attempts', 3);

        BatchLinkUpdate::query()
            ->where('batch_id', $this->batchId)
            ->where('domain_id', $this->domainId)
            ->where('status', 'running')
            ->update(['status' => 'pending']);

        $updates = BatchLinkUpdate::query()
            ->where('batch_id', $this->batchId)
            ->where('domain_id', $this->domainId)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get();

        if ($updates->isEmpty()) {
            $finalize->syncWaveStatus($this->batchId);

            return;
        }

        foreach ($updates as $update) {
            $batch->refresh();

            if (! $this->updateIsActive($batch)) {
                return;
            }

            if (microtime(true) >= $deadline) {
                $this->scheduleContinue(2);

                return;
            }

            $update->forceFill([
                'status' => 'running',
                'last_error' => null,
                'next_attempt_at' => null,
            ])->save();

            $outcome = $this->collisionBlocked($domain, $batch, $collision)
                ? ['type' => 'permanent', 'message' => RemoteBatchIdCollision::MESSAGE, 'http_status' => null]
                : $updater->update(
                    $domain,
                    $this->batchId,
                    (string) $update->from_url,
                    (string) $update->to_url,
                );

            if ($outcome['type'] === 'success') {
                $update->forceFill([
                    'status' => 'succeeded',
                    'last_error' => null,
                    'next_attempt_at' => null,
                ])->save();

                $finalize->afterAllDomainsSucceeded($this->batchId, (int) $update->link_id);
                $this->notifyDeletionWork();

                continue;
            }

            $shouldStop = $this->failOrRetry($batch, $update, $maxAttempts, $outcome);
            $this->notifyDeletionWork();

            if ($shouldStop) {
                $finalize->syncWaveStatus($this->batchId);

                return;
            }
        }

        $finalize->syncWaveStatus($this->batchId);
    }

    private function updateIsActive(Batch $batch): bool
    {
        return in_array($batch->deletion_status, ['updating_links', 'updating_links_failed'], true);
    }

    private function collisionBlocked(Domain $domain, Batch $batch, RemoteBatchIdCollision $collision): bool
    {
        $host = DomainHost::normalize($domain->name);

        return $host !== null && $collision->linkBatchHostBlocked($host, (int) $batch->id);
    }

    /**
     * @param  array{type: string, message?: string, http_status?: int|null}  $outcome
     * @return bool True when the job should stop after scheduling continue
     */
    private function failOrRetry(Batch $batch, BatchLinkUpdate $update, int $maxAttempts, array $outcome): bool
    {
        $attempts = (int) $update->attempts + 1;
        $message = (string) ($outcome['message'] ?? 'Remote link URL update failed.');
        $httpStatus = $outcome['http_status'] ?? null;
        $error = is_int($httpStatus) ? $message.' (HTTP '.$httpStatus.')' : $message;

        if ($outcome['type'] === 'permanent' || $attempts >= $maxAttempts) {
            $update->forceFill([
                'status' => 'failed',
                'attempts' => $attempts,
                'last_error' => $error,
                'next_attempt_at' => null,
            ])->save();

            $batch->forceFill(['deletion_status' => 'updating_links_failed'])->save();

            return false;
        }

        $delay = $this->delaySeconds($outcome['type'], $attempts);
        $nextAttemptAt = now()->addSeconds($delay);

        $update->forceFill([
            'status' => 'pending',
            'attempts' => $attempts,
            'last_error' => $error,
            'next_attempt_at' => $nextAttemptAt,
        ])->save();

        if ($batch->deletion_status !== 'updating_links') {
            $batch->forceFill(['deletion_status' => 'updating_links'])->save();
        }

        $this->scheduleContinue($delay);

        return true;
    }

    private function delaySeconds(string $outcomeType, int $attempts): int
    {
        if ($outcomeType === 'host_pressure') {
            return max(1, (int) config('batch_deletion.link_operation_host_pressure_delay_seconds', 1800));
        }

        /** @var list<int> $backoff */
        $backoff = config('batch_deletion.link_operation_soft_transient_backoff', [60, 120]);

        return (int) ($backoff[$attempts - 1] ?? end($backoff) ?: 120);
    }

    private function scheduleContinue(int $delaySeconds): void
    {
        ContinueUpdateBatchLinkOnDomain::dispatch($this->batchId, $this->domainId)
            ->delay(now()->addSeconds(max(0, $delaySeconds)));
    }

    private function notifyDeletionWork(): void
    {
        app(CoalesceBatchRemoteDeleteUpdates::class)->push($this->batchId, $this->domainId);
    }
}

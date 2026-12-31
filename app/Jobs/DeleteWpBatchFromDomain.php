<?php

namespace App\Jobs;

use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpDomain;
use App\Services\DeleteRemoteWpBatchLinks;
use App\Services\SyncWpBatchDeletionWave;
use App\Support\CoalesceWpBatchRemoteDeleteUpdates;
use App\Support\DomainHost;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Full-batch remote wipe for one domain (DELETE by-batch-id).
 *
 * Soft/host-pressure retries use ContinueDeleteWpBatchFromDomain (not release()).
 * Unique per batchId:domainId. On success SyncWpBatchDeletionWave::syncRemoteWipe.
 */
class DeleteWpBatchFromDomain implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public int $uniqueFor = 3600;

    public function __construct(public int $batchId, public int $domainId)
    {
        $this->onQueue((string) config('wp_deletion.queue', 'wp-deletion'));

        $this->tries = (int) config('wp_deletion.queue_tries', 100);
        $this->timeout = (int) config('wp_deletion.job_timeout_seconds', 60);
    }

    public function uniqueId(): string
    {
        return 'wp:wipe:'.$this->batchId.':'.$this->domainId;
    }

    public function handle(DeleteRemoteWpBatchLinks $deleter, SyncWpBatchDeletionWave $sync, RemoteBatchIdCollision $collision): void
    {
        $batch = WpBatch::query()->find($this->batchId);

        if ($batch === null || ! $this->deletionIsActive($batch)) {
            return;
        }

        $domain = WpDomain::query()->find($this->domainId);
        $batchDomain = WpBatchDomain::query()
            ->where('wp_batch_id', $this->batchId)
            ->where('wp_domain_id', $this->domainId)
            ->first();

        if ($domain === null || $batchDomain === null) {
            $sync->syncRemoteWipe($this->batchId);

            return;
        }

        if ($batchDomain->remote_delete_status === 'succeeded') {
            $sync->syncRemoteWipe($this->batchId);

            return;
        }

        $expected = (int) $batchDomain->remote_delete_expected;

        if ($expected === 0) {
            $this->markSucceeded($batchDomain, 0);
            $sync->syncRemoteWipe($this->batchId);

            return;
        }

        $maxAttempts = (int) config('wp_deletion.max_send_attempts', 5);

        if ((int) $batchDomain->remote_delete_attempts >= $maxAttempts) {
            $this->markFailed($batch, $batchDomain, 'Remote delete attempts exhausted.');

            return;
        }

        $batchDomain->forceFill([
            'remote_delete_status' => 'running',
            'remote_delete_error' => null,
            'next_attempt_at' => null,
        ])->save();

        $this->notifyRemoteDelete();

        if ($this->collisionBlocked($domain, $batch, $collision)) {
            $this->markFailed($batch, $batchDomain, RemoteBatchIdCollision::MESSAGE);

            return;
        }

        $outcome = $deleter->delete($domain, (int) $batch->id);

        if ($outcome['type'] === 'success') {
            $this->markSucceeded($batchDomain, (int) ($outcome['deleted_count'] ?? 0));
            $sync->syncRemoteWipe($this->batchId);

            return;
        }

        $this->failOrRetry($batch, $batchDomain, $maxAttempts, $outcome);
    }

    private function deletionIsActive(WpBatch $batch): bool
    {
        return in_array($batch->deletion_status, ['deleting_remote', 'remote_failed'], true);
    }

    private function collisionBlocked(WpDomain $domain, WpBatch $batch, RemoteBatchIdCollision $collision): bool
    {
        $host = DomainHost::normalize($domain->name);

        return $host !== null && $collision->wpHostBlocked($host, (int) $batch->id);
    }

    /**
     * @param  array{type: string, message?: string, http_status?: int|null}  $outcome
     */
    private function failOrRetry(WpBatch $batch, WpBatchDomain $batchDomain, int $maxAttempts, array $outcome): void
    {
        $attempts = $this->bumpAttempts($batchDomain);

        if ($outcome['type'] === 'permanent' || $attempts >= $maxAttempts) {
            $this->markFailed(
                $batch,
                $batchDomain,
                (string) ($outcome['message'] ?? 'Remote delete failed.'),
                $outcome['http_status'] ?? null,
            );

            return;
        }

        $backoff = $outcome['type'] === 'host_pressure'
            ? config('wp_deletion.host_pressure_backoff', [300, 600, 1200, 1800])
            : config('wp_deletion.soft_transient_backoff', [60, 120, 300, 600]);

        /** @var list<int> $backoff */
        $delay = (int) ($backoff[$attempts - 1] ?? end($backoff) ?: 600);
        $message = (string) ($outcome['message'] ?? 'Temporary remote delete failure.');
        $httpStatus = $outcome['http_status'] ?? null;
        $error = is_int($httpStatus) ? $message.' (HTTP '.$httpStatus.')' : $message;

        $batchDomain->forceFill([
            'remote_delete_status' => 'pending',
            'remote_delete_error' => $error,
            'next_attempt_at' => now()->addSeconds($delay),
        ])->save();

        if ($batch->deletion_status !== 'deleting_remote') {
            $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();
        }

        $this->notifyRemoteDelete();

        ContinueDeleteWpBatchFromDomain::dispatch($this->batchId, $this->domainId)
            ->delay(now()->addSeconds(max(0, $delay)));
    }

    private function bumpAttempts(WpBatchDomain $batchDomain): int
    {
        $batchDomain->refresh();
        $attempts = (int) $batchDomain->remote_delete_attempts + 1;
        $batchDomain->forceFill(['remote_delete_attempts' => $attempts])->save();

        return $attempts;
    }

    private function markSucceeded(WpBatchDomain $batchDomain, int $deletedCount): void
    {
        $batchDomain->forceFill([
            'remote_delete_status' => 'succeeded',
            'remote_deleted_count' => $deletedCount,
            'remote_delete_error' => null,
            'remote_deleted_at' => now(),
            'next_attempt_at' => null,
        ])->save();
    }

    private function markFailed(WpBatch $batch, WpBatchDomain $batchDomain, string $message, ?int $httpStatus = null): void
    {
        $error = is_int($httpStatus) ? $message.' (HTTP '.$httpStatus.')' : $message;

        $batchDomain->forceFill([
            'remote_delete_status' => 'failed',
            'remote_delete_error' => $error,
            'next_attempt_at' => null,
        ])->save();

        $batch->forceFill(['deletion_status' => 'remote_failed'])->save();

        $this->notifyRemoteDelete();
    }

    private function notifyRemoteDelete(): void
    {
        app(CoalesceWpBatchRemoteDeleteUpdates::class)->push($this->batchId, $this->domainId);
    }
}

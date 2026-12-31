<?php

namespace App\Jobs;

use App\Models\WpBatch;
use App\Models\WpBatchLinkRemoval;
use App\Models\WpDomain;
use App\Models\WpLink;
use App\Services\DeleteRemoteWpBatchLinkByUrl;
use App\Services\FinalizeWpBatchLinkRemoval;
use App\Support\CoalesceWpBatchRemoteDeleteUpdates;
use App\Support\DomainHost;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Selected-link remote wipe for one domain (DELETE by-url, chunked).
 *
 * Soft/host-pressure/budget continues → ContinueRemoveWpBatchLinksFromDomain.
 * Max attempts per row from config link_operation_max_send_attempts.
 */
class RemoveWpBatchLinksFromDomain implements ShouldBeUnique, ShouldQueue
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
        return 'wp:remove-links:'.$this->batchId.':'.$this->domainId;
    }

    public function handle(DeleteRemoteWpBatchLinkByUrl $deleter, FinalizeWpBatchLinkRemoval $finalize, RemoteBatchIdCollision $collision): void
    {
        $batch = WpBatch::query()->find($this->batchId);

        if ($batch === null || ! $this->removalIsActive($batch)) {
            return;
        }

        $domain = WpDomain::query()->find($this->domainId);

        if ($domain === null) {
            return;
        }

        $deadline = microtime(true) + max(5, $this->timeout - 5);
        $maxAttempts = (int) config('wp_deletion.link_operation_max_send_attempts', 3);
        $chunkSize = max(1, (int) config('wp_deletion.link_url_chunk_size', 100));

        WpBatchLinkRemoval::query()
            ->where('wp_batch_id', $this->batchId)
            ->where('wp_domain_id', $this->domainId)
            ->where('status', 'running')
            ->update(['status' => 'pending']);

        $removals = WpBatchLinkRemoval::query()
            ->where('wp_batch_id', $this->batchId)
            ->where('wp_domain_id', $this->domainId)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get();

        /** @var list<array{removal: WpBatchLinkRemoval, url: string, link_id: int}> $prepared */
        $prepared = [];

        foreach ($removals as $removal) {
            $link = WpLink::query()->find($removal->wp_link_id);

            if ($link === null) {
                $removal->delete();

                continue;
            }

            $prepared[] = [
                'removal' => $removal,
                'url' => (string) $link->link,
                'wp_link_id' => (int) $link->id,
            ];
        }

        if ($prepared === []) {
            $finalize->syncWaveStatus($this->batchId);

            return;
        }

        foreach (array_chunk($prepared, $chunkSize) as $chunk) {
            $batch->refresh();

            if (! $this->removalIsActive($batch)) {
                return;
            }

            if (microtime(true) >= $deadline) {
                $this->scheduleContinue(2);

                return;
            }

            foreach ($chunk as $item) {
                $item['removal']->forceFill([
                    'status' => 'running',
                    'last_error' => null,
                    'next_attempt_at' => null,
                ])->save();
            }

            $urls = array_map(
                static fn (array $item): string => $item['url'],
                $chunk,
            );

            $outcome = $this->collisionBlocked($domain, $batch, $collision)
                ? ['type' => 'permanent', 'message' => RemoteBatchIdCollision::MESSAGE, 'http_status' => null]
                : $deleter->delete($domain, $urls);

            if ($outcome['type'] === 'success') {
                foreach ($chunk as $item) {
                    $item['removal']->forceFill([
                        'status' => 'succeeded',
                        'last_error' => null,
                        'next_attempt_at' => null,
                    ])->save();

                    $finalize->afterAllDomainsSucceeded($this->batchId, $item['wp_link_id']);
                }

                $this->notifyDeletionWork();

                continue;
            }

            $shouldStop = $this->failOrRetryChunk($batch, $chunk, $maxAttempts, $outcome);
            $this->notifyDeletionWork();

            if ($shouldStop) {
                $finalize->syncWaveStatus($this->batchId);

                return;
            }
        }

        $finalize->syncWaveStatus($this->batchId);
    }

    private function removalIsActive(WpBatch $batch): bool
    {
        return in_array($batch->deletion_status, ['removing_links', 'removing_links_failed'], true);
    }

    private function collisionBlocked(WpDomain $domain, WpBatch $batch, RemoteBatchIdCollision $collision): bool
    {
        $host = DomainHost::normalize($domain->name);

        return $host !== null && $collision->wpHostBlocked($host, (int) $batch->id);
    }

    /**
     * @param  list<array{removal: WpBatchLinkRemoval, url: string, link_id: int}>  $chunk
     * @param  array{type: string, message?: string, http_status?: int|null}  $outcome
     * @return bool True when the job should stop after scheduling continue
     */
    private function failOrRetryChunk(WpBatch $batch, array $chunk, int $maxAttempts, array $outcome): bool
    {
        $message = (string) ($outcome['message'] ?? 'Remote link delete failed.');
        $httpStatus = $outcome['http_status'] ?? null;
        $error = is_int($httpStatus) ? $message.' (HTTP '.$httpStatus.')' : $message;

        $attemptCounts = [];

        foreach ($chunk as $item) {
            $attemptCounts[] = (int) $item['removal']->attempts + 1;
        }

        $attempts = $attemptCounts === [] ? 1 : max($attemptCounts);

        if ($outcome['type'] === 'permanent' || $attempts >= $maxAttempts) {
            foreach ($chunk as $item) {
                $item['removal']->forceFill([
                    'status' => 'failed',
                    'attempts' => (int) $item['removal']->attempts + 1,
                    'last_error' => $error,
                    'next_attempt_at' => null,
                ])->save();
            }

            $batch->forceFill(['deletion_status' => 'removing_links_failed'])->save();

            return false;
        }

        $delay = $this->delaySeconds($outcome['type'], $attempts);
        $nextAttemptAt = now()->addSeconds($delay);

        foreach ($chunk as $item) {
            $item['removal']->forceFill([
                'status' => 'pending',
                'attempts' => (int) $item['removal']->attempts + 1,
                'last_error' => $error,
                'next_attempt_at' => $nextAttemptAt,
            ])->save();
        }

        if ($batch->deletion_status !== 'removing_links') {
            $batch->forceFill(['deletion_status' => 'removing_links'])->save();
        }

        $this->scheduleContinue($delay);

        return true;
    }

    private function delaySeconds(string $outcomeType, int $attempts): int
    {
        if ($outcomeType === 'host_pressure') {
            return max(1, (int) config('wp_deletion.link_operation_host_pressure_delay_seconds', 1800));
        }

        /** @var list<int> $backoff */
        $backoff = config('wp_deletion.link_operation_soft_transient_backoff', [60, 120]);

        return (int) ($backoff[$attempts - 1] ?? end($backoff) ?: 120);
    }

    private function scheduleContinue(int $delaySeconds): void
    {
        ContinueRemoveWpBatchLinksFromDomain::dispatch($this->batchId, $this->domainId)
            ->delay(now()->addSeconds(max(0, $delaySeconds)));
    }

    private function notifyDeletionWork(): void
    {
        app(CoalesceWpBatchRemoteDeleteUpdates::class)->push($this->batchId, $this->domainId);
    }
}

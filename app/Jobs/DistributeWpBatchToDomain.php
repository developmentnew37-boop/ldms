<?php

namespace App\Jobs;

use App\Domains\HostResolver;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpDomain;
use App\Models\WpLink;
use App\Services\RecordWpBatchDomainChunkResult;
use App\Support\DistributionScheduler;
use App\Support\DomainHost;
use App\Support\GroupConcurrencyLimiter;
use App\Support\RemoteBatchIdCollision;
use App\Support\RunsClaimedDistribution;
use App\Support\WpDomainHost;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Posts one WP batch's link chunks to a single WordPress domain.
 *
 * Hardening highlights:
 * - Group slot (max N concurrent domains per shared-hosting group)
 * - Soft time budget per run so long domains do not blow worker timeout
 * - Send attempts tracked on wp_batch_domains.attempts (queue $tries stays high)
 * - 508/503 use long backoff; slot is released before waiting
 * - Continue/soft-retry use ContinueDistributeWpBatchToDomain (not release())
 * - DistributionScheduler claims each row so a domain cannot run twice
 * - Chunk success accepts HTTP 200 or 201 with status true
 */
class DistributeWpBatchToDomain implements ShouldBeUnique, ShouldQueue
{
    use Queueable, RunsClaimedDistribution;

    public int $tries;

    public int $timeout;

    public int $uniqueFor = 3600;

    public function __construct(public int $batchId, public int $domainId)
    {
        $this->onQueue((string) config('wp_distribution.queue', 'wp-distribution'));
        $this->tries = (int) config('wp_distribution.queue_tries', 100);
        $this->timeout = (int) config('wp_distribution.job_timeout_seconds', 120);
    }

    public function uniqueId(): string
    {
        return $this->claimedUniqueId('wp:'.$this->batchId.':'.$this->domainId);
    }

    protected function distributionScheduler(): DistributionScheduler
    {
        return DistributionScheduler::forWpBatches();
    }

    public function handle(
        HostResolver $hosts,
        GroupConcurrencyLimiter $limiter,
        RecordWpBatchDomainChunkResult $recorder,
        RemoteBatchIdCollision $collision,
    ): void {
        $batch = WpBatch::query()->find($this->batchId);
        $domain = WpDomain::query()->find($this->domainId);
        $batchDomain = WpBatchDomain::query()
            ->where('wp_batch_id', $this->batchId)
            ->where('wp_domain_id', $this->domainId)
            ->first();

        // Batch deleted or row gone mid-flight — hand the slot to another domain.
        if ($batch === null || $domain === null || $batchDomain === null) {
            $this->refillMissingRow($this->batchId, $batchDomain?->id);

            return;
        }

        $maxSendAttempts = (int) config('wp_distribution.max_send_attempts', 5);

        $groupKey = $domain->wp_group_id !== null
            ? 'wp:'.$domain->wp_group_id
            : 'wp-domain:'.$domain->id;

        $this->runClaimed(
            $this->batchId,
            (int) $batchDomain->id,
            (int) $domain->wp_group_id,
            $limiter,
            function () use ($batch, $batchDomain, $recorder, $maxSendAttempts): bool {
                // Pause before acquiring a group slot so a wake does not consume concurrency.
                if ($batchDomain->completed_at !== null || $batch->isPaused()) {
                    return false;
                }

                if ((int) $batchDomain->attempts >= $maxSendAttempts) {
                    $recorder->failRemainingChunks($batchDomain, 'Send attempts exhausted.');

                    return false;
                }

                return true;
            },
            fn () => $limiter->acquire(
                $groupKey,
                (int) config('wp_distribution.max_concurrent_per_group', 5),
                (int) config('wp_distribution.group_slot_ttl_seconds', 150),
            ),
            fn () => $this->distribute($hosts, $recorder, $collision, $batch, $domain, $batchDomain, $maxSendAttempts),
        );
    }

    public function failed(?Throwable $exception): void
    {
        $rowId = $this->claimToken === null ? null : WpBatchDomain::query()
            ->where('wp_batch_id', $this->batchId)
            ->where('wp_domain_id', $this->domainId)
            ->value('id');

        $this->failClaimed($this->batchId, $rowId === null ? null : (int) $rowId, fn () => $this->failRemaining());
    }

    private function failRemaining(): void
    {
        $batch = WpBatch::query()->find($this->batchId);

        if ($batch === null || $batch->isPaused()) {
            return;
        }

        $batchDomain = WpBatchDomain::query()
            ->where('wp_batch_id', $this->batchId)
            ->where('wp_domain_id', $this->domainId)
            ->first();

        if ($batchDomain === null || $batchDomain->completed_at !== null) {
            return;
        }

        app(RecordWpBatchDomainChunkResult::class)->failRemainingChunks(
            $batchDomain,
            'Distribution job failed permanently.',
        );
    }

    private function distribute(
        HostResolver $hosts,
        RecordWpBatchDomainChunkResult $recorder,
        RemoteBatchIdCollision $collision,
        WpBatch $batch,
        WpDomain $domain,
        WpBatchDomain $batchDomain,
        int $maxSendAttempts,
    ): void {
        $host = DomainHost::normalize($domain->name);

        if ($host === null) {
            $this->bumpAttempts($batchDomain);
            $recorder->failRemainingChunks($batchDomain, 'The domain host is invalid.');

            return;
        }

        if ($collision->wpHostBlocked($host, (int) $batch->id)) {
            $recorder->failRemainingChunks($batchDomain, RemoteBatchIdCollision::MESSAGE);

            return;
        }

        try {
            $addresses = $hosts->addresses($host);
        } catch (Throwable) {
            $this->retryHostPressure($batchDomain, $recorder, $maxSendAttempts, 'The domain name could not be resolved.');

            return;
        }

        if ($addresses === []) {
            $this->retryHostPressure($batchDomain, $recorder, $maxSendAttempts, 'The domain name could not be resolved.');

            return;
        }

        foreach ($addresses as $address) {
            if (! DomainHost::isPublicAddress($address)) {
                $this->bumpAttempts($batchDomain);
                $recorder->failRemainingChunks($batchDomain, 'The domain could not be reached.');

                return;
            }
        }

        $pinned = $this->publicIpv4($addresses) ?? $addresses[0];
        $deadline = microtime(true) + (int) config('wp_distribution.run_budget_seconds', 90);
        $pending = $recorder->pendingChunkIds($batchDomain);

        foreach ($pending as $chunkId) {
            if (microtime(true) >= $deadline) {
                // More chunks remain — free the group slot (via finally) and continue soon.
                $this->scheduleContinue((int) config('wp_distribution.continue_release_seconds', 2));

                return;
            }

            $batch->refresh();

            if ($batch->isPaused()) {
                return;
            }

            if ($collision->wpHostBlocked($host, (int) $batch->id)) {
                $recorder->failRemainingChunks($batchDomain, RemoteBatchIdCollision::MESSAGE);

                return;
            }

            $outcome = $this->postChunk($domain, $host, $pinned, $batch, $chunkId, $collision);

            if ($outcome['type'] === 'success') {
                $recorder->recordSuccess(
                    $batchDomain,
                    $chunkId,
                    $outcome['success'],
                    $outcome['failed'],
                    $outcome['failure_detail'],
                );
                $batchDomain->refresh();

                continue;
            }

            if ($outcome['type'] === 'permanent') {
                $this->bumpAttempts($batchDomain);
                $recorder->failRemainingChunks(
                    $batchDomain,
                    $outcome['message'],
                    $outcome['http_status'],
                );

                return;
            }

            // Soft transient or host pressure — stop this run and retry later.
            $this->retryAfterOutcome($batchDomain, $recorder, $maxSendAttempts, $outcome);

            return;
        }

        $batchDomain->refresh();

        if ($recorder->pendingChunkIds($batchDomain) === [] && $batchDomain->completed_at === null) {
            $batchDomain->forceFill([
                'completed_at' => now(),
                'next_attempt_at' => null,
                'last_error' => null,
            ])->save();
            if (! WpBatchDomain::query()->where('wp_batch_id', $this->batchId)->whereNull('completed_at')->exists()) {
                WpBatch::query()->whereKey($this->batchId)->whereNull('completed_at')->update(['completed_at' => now()]);
            }
        }
    }

    /**
     * @return array{
     *     type: 'success'|'permanent'|'soft'|'host_pressure',
     *     success?: int,
     *     failed?: int,
     *     payload?: list<array{link_id?: mixed, status?: mixed}>,
     *     failure_detail?: array<string, mixed>|null,
     *     message?: string,
     *     http_status?: int|null
     * }
     */
    private function postChunk(WpDomain $domain, string $host, string $pinnedIp, WpBatch $batch, int $chunkId, RemoteBatchIdCollision $collision): array
    {
        $links = WpLink::query()
            ->where('wp_batch_id', $batch->id)
            ->where('chunk_id', $chunkId)
            ->orderBy('id')
            ->get(['link', 'keyword', 'nofollow']);

        if ($links->isEmpty()) {
            return [
                'type' => 'success',
                'success' => 0,
                'failed' => 0,
                'payload' => [],
                'failure_detail' => null,
            ];
        }

        $body = [
            'payload' => $links->map(static fn (WpLink $link): array => [
                'url' => $link->link,
                'keyword' => $link->keyword,
                'nofollow' => (bool) $link->nofollow,
            ])->values()->all(),
            'batch_id' => $batch->id,
            'domain_id' => $domain->id,
            'chunk_id' => $chunkId,
        ];

        try {
            $response = Http::withToken($domain->api_key)
                ->acceptJson()
                ->connectTimeout((int) config('wp_distribution.http_connect_timeout_seconds', 3))
                ->timeout((int) config('wp_distribution.http_timeout_seconds', 15))
                ->withOptions($this->httpOptions($host, $pinnedIp))
                ->post(WpDomainHost::hiddenLinksUrl($host), $body);
        } catch (ConnectionException) {
            return [
                'type' => 'soft',
                'message' => 'The connection timed out.',
                'http_status' => null,
            ];
        } catch (Throwable) {
            return [
                'type' => 'soft',
                'message' => 'The domain could not be reached.',
                'http_status' => null,
            ];
        }

        return $this->classifyResponse($response, $links->count(), $collision);
    }

    /**
     * @return array{
     *     type: 'success'|'permanent'|'soft'|'host_pressure',
     *     success?: int,
     *     failed?: int,
     *     payload?: list<array{link_id?: mixed, status?: mixed}>,
     *     failure_detail?: array<string, mixed>|null,
     *     message?: string,
     *     http_status?: int|null
     * }
     */
    private function classifyResponse(Response $response, int $requestedLinks, RemoteBatchIdCollision $collision): array
    {
        $status = $response->status();

        if ($collision->remoteReportsExistingId($response)) {
            return [
                'type' => 'permanent',
                'message' => RemoteBatchIdCollision::REMOTE_MESSAGE,
                'http_status' => $status,
            ];
        }

        if (in_array($status, [401, 403, 404], true)) {
            return [
                'type' => 'permanent',
                'message' => $status === 401 ? 'Invalid API key.' : 'The remote site rejected the request.',
                'http_status' => $status,
            ];
        }

        if (in_array($status, [429, 503, 508], true)) {
            return [
                'type' => 'host_pressure',
                'message' => 'The remote host is under resource pressure.',
                'http_status' => $status,
            ];
        }

        if ($status >= 500 || $status === 0) {
            return [
                'type' => 'soft',
                'message' => 'The remote site returned a server error.',
                'http_status' => $status > 0 ? $status : null,
            ];
        }

        if (! in_array($status, [200, 201], true) || $response->json('status') !== true) {
            return [
                'type' => 'soft',
                'message' => 'The remote site did not confirm the chunk.',
                'http_status' => $status,
            ];
        }

        /** @var list<array{link_id?: mixed, status?: mixed}> $payload */
        $payload = array_values(array_filter(
            $response->json('payload') ?? [],
            static fn (mixed $item): bool => is_array($item),
        ));

        $success = (int) ($response->json('success') ?? count($payload));
        $failed = (int) ($response->json('failed') ?? max(0, $requestedLinks - $success));

        return [
            'type' => 'success',
            'success' => max(0, $success),
            'failed' => max(0, $failed),
            'payload' => $payload,
            'failure_detail' => $failed > 0 ? [
                'reason' => 'Remote reported partial failures in chunk.',
                'http_status' => $status,
            ] : null,
        ];
    }

    /**
     * @param  array{type: string, message?: string, http_status?: int|null}  $outcome
     */
    private function retryAfterOutcome(
        WpBatchDomain $batchDomain,
        RecordWpBatchDomainChunkResult $recorder,
        int $maxSendAttempts,
        array $outcome,
    ): void {
        $attempts = $this->bumpAttempts($batchDomain);

        if ($attempts >= $maxSendAttempts) {
            $recorder->failRemainingChunks(
                $batchDomain,
                $outcome['message'] ?? 'Send attempts exhausted.',
                $outcome['http_status'] ?? null,
            );

            return;
        }

        $backoff = $outcome['type'] === 'host_pressure'
            ? config('wp_distribution.host_pressure_backoff', [300, 600, 1200, 1800])
            : config('wp_distribution.soft_transient_backoff', [60, 120, 300, 600]);

        /** @var list<int> $backoff */
        $delay = (int) ($backoff[$attempts - 1] ?? end($backoff) ?: 600);
        $message = (string) ($outcome['message'] ?? 'Temporary distribution failure.');
        $httpStatus = $outcome['http_status'] ?? null;
        $lastError = is_int($httpStatus)
            ? $message.' (HTTP '.$httpStatus.')'
            : $message;

        $batchDomain->forceFill([
            'last_error' => $lastError,
            'next_attempt_at' => now()->addSeconds($delay),
        ])->save();

        // Slot is released in handle()'s finally; continue job avoids burning queue tries.
        $this->scheduleContinue($delay);
    }

    private function scheduleContinue(int $delaySeconds): void
    {
        ContinueDistributeWpBatchToDomain::dispatch($this->batchId, $this->domainId)
            ->delay(now()->addSeconds(max(0, $delaySeconds)));
    }

    private function retryHostPressure(
        WpBatchDomain $batchDomain,
        RecordWpBatchDomainChunkResult $recorder,
        int $maxSendAttempts,
        string $message,
    ): void {
        $this->retryAfterOutcome($batchDomain, $recorder, $maxSendAttempts, [
            'type' => 'host_pressure',
            'message' => $message,
            'http_status' => null,
        ]);
    }

    private function bumpAttempts(WpBatchDomain $batchDomain): int
    {
        $batchDomain->refresh();
        $attempts = (int) $batchDomain->attempts + 1;
        $batchDomain->forceFill(['attempts' => $attempts])->save();

        return $attempts;
    }

    /**
     * @param  list<string>  $addresses
     */
    private function publicIpv4(array $addresses): ?string
    {
        foreach ($addresses as $address) {
            if (! str_contains($address, ':')) {
                return $address;
            }
        }

        return null;
    }

    /**
     * @return array{allow_redirects: bool, curl?: array<int, list<string>>}
     */
    private function httpOptions(string $host, string $ip): array
    {
        $options = [
            'allow_redirects' => false,
        ];

        if (defined('CURLOPT_RESOLVE')) {
            $target = str_contains($ip, ':') ? '['.$ip.']' : $ip;
            $options['curl'] = [
                CURLOPT_RESOLVE => [$host.':443:'.$target],
            ];
        }

        return $options;
    }
}

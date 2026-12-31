<?php

namespace App\Jobs;

use App\Domains\HostResolver;
use App\Models\Campaign;
use App\Models\CampaignDomain;
use App\Models\CampaignLink;
use App\Models\CampaignSite;
use App\Services\CampaignLinkAssignment;
use App\Services\RecordCampaignSiteChunkResult;
use App\Support\DistributionScheduler;
use App\Support\DomainHost;
use App\Support\GroupConcurrencyLimiter;
use App\Support\RemoteBatchIdCollision;
use App\Support\RunsClaimedDistribution;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class DistributeCampaignToSite implements ShouldBeUnique, ShouldQueue
{
    use Queueable, RunsClaimedDistribution;

    public int $tries;

    public int $timeout;

    public int $uniqueFor = 3600;

    public function __construct(public int $campaignId, public int $siteId)
    {
        $this->onQueue((string) config('campaign_distribution.queue', 'campaign-distribution'));
        $this->tries = (int) config('campaign_distribution.queue_tries', 100);
        $this->timeout = (int) config('campaign_distribution.job_timeout_seconds', 120);
    }

    public function uniqueId(): string
    {
        return $this->claimedUniqueId($this->campaignId.':'.$this->siteId);
    }

    protected function distributionScheduler(): DistributionScheduler
    {
        return DistributionScheduler::forCampaigns();
    }

    public function handle(
        HostResolver $hosts,
        GroupConcurrencyLimiter $limiter,
        RecordCampaignSiteChunkResult $recorder,
        RemoteBatchIdCollision $collision,
        CampaignLinkAssignment $assignment,
    ): void {
        $campaign = Campaign::query()->find($this->campaignId);
        $site = CampaignSite::query()->find($this->siteId);

        if ($campaign === null || $site === null || (int) $site->campaign_id !== $this->campaignId) {
            $this->refillMissingRow($this->campaignId, $site?->id);

            return;
        }

        $domain = CampaignDomain::query()->find($site->campaign_domain_id);

        if ($domain === null) {
            $this->refillMissingRow($this->campaignId, (int) $site->id);

            return;
        }

        $maxSendAttempts = (int) config('campaign_distribution.max_send_attempts', 5);

        $groupKey = $domain->campaign_group_id !== null
            ? 'campaign:'.$domain->campaign_group_id
            : 'campaign-domain:'.$domain->id;

        $this->runClaimed(
            $this->campaignId,
            (int) $site->id,
            (int) $domain->campaign_group_id,
            $limiter,
            function () use ($campaign, $site, $recorder, $maxSendAttempts): bool {
                if ($site->completed_at !== null || $campaign->isPaused()) {
                    return false;
                }

                if ((int) $site->attempts >= $maxSendAttempts) {
                    $recorder->failRemainingChunks($site, 'Send attempts exhausted.');

                    return false;
                }

                return true;
            },
            fn () => $limiter->acquire(
                $groupKey,
                (int) config('campaign_distribution.max_concurrent_per_group', 5),
                (int) config('campaign_distribution.group_slot_ttl_seconds', 150),
            ),
            fn () => $this->distribute($hosts, $recorder, $collision, $assignment, $campaign, $domain, $site, $maxSendAttempts),
        );
    }

    public function failed(?Throwable $exception): void
    {
        $rowId = $this->claimToken === null ? null : CampaignSite::query()->whereKey($this->siteId)->value('id');

        $this->failClaimed($this->campaignId, $rowId === null ? null : (int) $rowId, fn () => $this->failRemaining());
    }

    private function failRemaining(): void
    {
        $campaign = Campaign::query()->find($this->campaignId);

        if ($campaign === null || $campaign->isPaused()) {
            return;
        }

        $site = CampaignSite::query()->find($this->siteId);

        if ($site === null || $site->completed_at !== null) {
            return;
        }

        app(RecordCampaignSiteChunkResult::class)->failRemainingChunks(
            $site,
            'Distribution job failed permanently.',
        );
    }

    private function distribute(
        HostResolver $hosts,
        RecordCampaignSiteChunkResult $recorder,
        RemoteBatchIdCollision $collision,
        CampaignLinkAssignment $assignment,
        Campaign $campaign,
        CampaignDomain $domain,
        CampaignSite $site,
        int $maxSendAttempts,
    ): void {
        $host = DomainHost::normalize($domain->name);

        if ($host === null) {
            $this->bumpAttempts($site);
            $recorder->failRemainingChunks($site, 'The domain host is invalid.');

            return;
        }

        if ($collision->campaignHostBlocked($host, (int) $campaign->id)) {
            $recorder->failRemainingChunks($site, RemoteBatchIdCollision::MESSAGE);

            return;
        }

        try {
            $addresses = $hosts->addresses($host);
        } catch (Throwable) {
            $this->retryHostPressure($site, $recorder, $maxSendAttempts, 'The domain name could not be resolved.');

            return;
        }

        if ($addresses === []) {
            $this->retryHostPressure($site, $recorder, $maxSendAttempts, 'The domain name could not be resolved.');

            return;
        }

        foreach ($addresses as $address) {
            if (! DomainHost::isPublicAddress($address)) {
                $this->bumpAttempts($site);
                $recorder->failRemainingChunks($site, 'The domain could not be reached.');

                return;
            }
        }

        $pinned = $this->publicIpv4($addresses) ?? $addresses[0];
        $deadline = microtime(true) + (int) config('campaign_distribution.run_budget_seconds', 90);
        $pending = $recorder->pendingChunkIds($site);

        foreach ($pending as $chunkId) {
            if (microtime(true) >= $deadline) {
                $this->scheduleContinue((int) config('campaign_distribution.continue_release_seconds', 2));

                return;
            }

            $campaign->refresh();

            if ($campaign->isPaused()) {
                return;
            }

            if ($collision->campaignHostBlocked($host, (int) $campaign->id)) {
                $recorder->failRemainingChunks($site, RemoteBatchIdCollision::MESSAGE);

                return;
            }

            $outcome = $this->postChunk($domain, $host, $pinned, $campaign, $site, $chunkId, $collision, $assignment);

            if ($outcome['type'] === 'success') {
                $recorder->recordSuccess(
                    $site,
                    $chunkId,
                    $outcome['success'],
                    $outcome['failed'],
                    $outcome['failure_detail'],
                );
                $site->refresh();

                continue;
            }

            if ($outcome['type'] === 'permanent') {
                $this->bumpAttempts($site);
                $recorder->failRemainingChunks(
                    $site,
                    $outcome['message'],
                    $outcome['http_status'],
                );

                return;
            }

            $this->retryAfterOutcome($site, $recorder, $maxSendAttempts, $outcome);

            return;
        }

        $site->refresh();

        if ($recorder->pendingChunkIds($site) === [] && $site->completed_at === null) {
            $site->forceFill([
                'completed_at' => now(),
                'next_attempt_at' => null,
                'last_error' => null,
            ])->save();

            if (! CampaignSite::query()->where('campaign_id', $this->campaignId)->whereNull('completed_at')->exists()) {
                Campaign::query()->whereKey($this->campaignId)->whereNull('completed_at')->update(['completed_at' => now()]);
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
    private function postChunk(
        CampaignDomain $domain,
        string $host,
        string $pinnedIp,
        Campaign $campaign,
        CampaignSite $site,
        int $chunkId,
        RemoteBatchIdCollision $collision,
        CampaignLinkAssignment $assignment,
    ): array {
        $siteLinks = $assignment->linksForSiteChunk((int) $campaign->id, (int) $site->id, $chunkId);

        if ($siteLinks->isEmpty()) {
            return [
                'type' => 'success',
                'success' => 0,
                'failed' => 0,
                'payload' => [],
                'failure_detail' => null,
            ];
        }

        $body = [
            'payload' => $siteLinks->map(static fn (CampaignLink $link): array => [
                'url' => $link->link,
                'keyword' => $link->keyword,
                'nofollow' => (bool) $link->nofollow,
            ])->values()->all(),
            'batch_id' => $campaign->id,
            'domain_id' => $domain->id,
            'chunk_id' => $chunkId,
        ];

        try {
            $response = Http::withToken($domain->api_key)
                ->acceptJson()
                ->connectTimeout((int) config('campaign_distribution.http_connect_timeout_seconds', 3))
                ->timeout((int) config('campaign_distribution.http_timeout_seconds', 15))
                ->withOptions($this->httpOptions($host, $pinnedIp))
                ->post(DomainHost::hiddenLinksUrl($host), $body);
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

        return $this->classifyResponse($response, $siteLinks->count(), $collision);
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

        if ($status !== 201 || $response->json('status') !== true) {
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

        [$success, $failed] = $this->normalizedChunkCounts($payload, $response, $requestedLinks);

        return [
            'type' => 'success',
            'success' => $success,
            'failed' => $failed,
            'payload' => $payload,
            'failure_detail' => $failed > 0 ? [
                'reason' => 'Remote reported partial failures in chunk.',
                'http_status' => $status,
            ] : null,
        ];
    }

    /**
     * @param  list<array{link_id?: mixed, status?: mixed}>  $payload
     * @return array{0: int, 1: int}
     */
    private function normalizedChunkCounts(array $payload, Response $response, int $requestedLinks): array
    {
        $requestedLinks = max(0, $requestedLinks);

        if ($requestedLinks === 0) {
            return [0, 0];
        }

        if (count($payload) === $requestedLinks) {
            $success = 0;
            $failed = 0;

            foreach ($payload as $item) {
                if (($item['status'] ?? null) === 'success') {
                    $success++;
                } else {
                    $failed++;
                }
            }
        } elseif ($response->json('success') !== null || $response->json('failed') !== null) {
            $success = (int) ($response->json('success') ?? 0);
            $failed = (int) ($response->json('failed') ?? max(0, $requestedLinks - max(0, $success)));
        } else {
            $success = 0;
            $failed = $requestedLinks;
        }

        $success = max(0, min($requestedLinks, $success));
        $failed = max(0, min($requestedLinks, $failed));

        if ($success + $failed > $requestedLinks) {
            $failed = $requestedLinks - $success;
        }

        if ($success + $failed < $requestedLinks) {
            $failed += $requestedLinks - $success - $failed;
        }

        return [$success, $failed];
    }

    /**
     * @param  array{type: string, message?: string, http_status?: int|null}  $outcome
     */
    private function retryAfterOutcome(
        CampaignSite $site,
        RecordCampaignSiteChunkResult $recorder,
        int $maxSendAttempts,
        array $outcome,
    ): void {
        $attempts = $this->bumpAttempts($site);

        if ($attempts >= $maxSendAttempts) {
            $recorder->failRemainingChunks(
                $site,
                $outcome['message'] ?? 'Send attempts exhausted.',
                $outcome['http_status'] ?? null,
            );

            return;
        }

        $backoff = $outcome['type'] === 'host_pressure'
            ? config('campaign_distribution.host_pressure_backoff', [300, 600, 1200, 1800])
            : config('campaign_distribution.soft_transient_backoff', [60, 120, 300, 600]);

        /** @var list<int> $backoff */
        $delay = (int) ($backoff[$attempts - 1] ?? end($backoff) ?: 600);
        $message = (string) ($outcome['message'] ?? 'Temporary distribution failure.');
        $httpStatus = $outcome['http_status'] ?? null;
        $lastError = is_int($httpStatus)
            ? $message.' (HTTP '.$httpStatus.')'
            : $message;

        $site->forceFill([
            'last_error' => $lastError,
            'next_attempt_at' => now()->addSeconds($delay),
        ])->save();

        $this->scheduleContinue($delay);
    }

    private function scheduleContinue(int $delaySeconds): void
    {
        ContinueDistributeCampaignToSite::dispatch($this->campaignId, $this->siteId)
            ->delay(now()->addSeconds(max(0, $delaySeconds)));
    }

    private function retryHostPressure(
        CampaignSite $site,
        RecordCampaignSiteChunkResult $recorder,
        int $maxSendAttempts,
        string $message,
    ): void {
        $this->retryAfterOutcome($site, $recorder, $maxSendAttempts, [
            'type' => 'host_pressure',
            'message' => $message,
            'http_status' => null,
        ]);
    }

    private function bumpAttempts(CampaignSite $site): int
    {
        $site->refresh();
        $attempts = (int) $site->attempts + 1;
        $site->forceFill(['attempts' => $attempts])->save();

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

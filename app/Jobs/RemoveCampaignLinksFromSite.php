<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignDomain;
use App\Models\CampaignLink;
use App\Models\CampaignLinkRemoval;
use App\Services\DeleteRemoteCampaignLinkByUrl;
use App\Services\FinalizeCampaignLinkRemoval;
use App\Support\CoalesceCampaignRemoteDeleteUpdates;
use App\Support\DomainHost;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Selected-link remote wipe for one domain (DELETE by-url, chunked).
 *
 * Soft/host-pressure/budget continues → ContinueRemoveCampaignLinksFromSite.
 * Max attempts per row from config link_operation_max_send_attempts.
 */
class RemoveCampaignLinksFromSite implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public int $uniqueFor = 3600;

    public function __construct(public int $campaignId, public int $domainId)
    {
        $this->onQueue((string) config('campaign_deletion.queue', 'campaign-deletion'));
        $this->tries = (int) config('campaign_deletion.queue_tries', 100);
        $this->timeout = (int) config('campaign_deletion.job_timeout_seconds', 60);
    }

    public function uniqueId(): string
    {
        return 'campaign-remove-links:'.$this->campaignId.':'.$this->domainId;
    }

    public function handle(DeleteRemoteCampaignLinkByUrl $deleter, FinalizeCampaignLinkRemoval $finalize, RemoteBatchIdCollision $collision): void
    {
        $campaign = Campaign::query()->find($this->campaignId);

        if ($campaign === null || ! $this->removalIsActive($campaign)) {
            return;
        }

        $domain = CampaignDomain::query()->find($this->domainId);

        if ($domain === null) {
            return;
        }

        $deadline = microtime(true) + max(5, $this->timeout - 5);
        $maxAttempts = (int) config('campaign_deletion.link_operation_max_send_attempts', 3);
        $chunkSize = max(1, (int) config('campaign_deletion.link_url_chunk_size', 100));

        CampaignLinkRemoval::query()
            ->where('campaign_id', $this->campaignId)
            ->where('campaign_domain_id', $this->domainId)
            ->where('status', 'running')
            ->update(['status' => 'pending']);

        $removals = CampaignLinkRemoval::query()
            ->where('campaign_id', $this->campaignId)
            ->where('campaign_domain_id', $this->domainId)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get();

        /** @var list<array{removal: CampaignLinkRemoval, url: string, link_id: int}> $prepared */
        $prepared = [];

        foreach ($removals as $removal) {
            $link = CampaignLink::query()->find($removal->campaign_link_id);

            if ($link === null) {
                $removal->delete();

                continue;
            }

            $prepared[] = [
                'removal' => $removal,
                'url' => (string) $link->link,
                'campaign_link_id' => (int) $link->id,
            ];
        }

        if ($prepared === []) {
            $finalize->syncWaveStatus($this->campaignId);

            return;
        }

        foreach (array_chunk($prepared, $chunkSize) as $chunk) {
            $campaign->refresh();

            if (! $this->removalIsActive($campaign)) {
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

            $outcome = $this->collisionBlocked($domain, $campaign, $collision)
                ? ['type' => 'permanent', 'message' => RemoteBatchIdCollision::MESSAGE, 'http_status' => null]
                : $deleter->delete($domain, $urls);

            if ($outcome['type'] === 'success') {
                foreach ($chunk as $item) {
                    $item['removal']->forceFill([
                        'status' => 'succeeded',
                        'last_error' => null,
                        'next_attempt_at' => null,
                    ])->save();

                    $finalize->afterAllDomainsSucceeded($this->campaignId, $item['campaign_link_id']);
                }

                $this->notifyDeletionWork();

                continue;
            }

            $shouldStop = $this->failOrRetryChunk($campaign, $chunk, $maxAttempts, $outcome);
            $this->notifyDeletionWork();

            if ($shouldStop) {
                $finalize->syncWaveStatus($this->campaignId);

                return;
            }
        }

        $finalize->syncWaveStatus($this->campaignId);
    }

    private function removalIsActive(Campaign $campaign): bool
    {
        return in_array($campaign->deletion_status, ['removing_links', 'removing_links_failed'], true);
    }

    private function collisionBlocked(CampaignDomain $domain, Campaign $campaign, RemoteBatchIdCollision $collision): bool
    {
        $host = DomainHost::normalize($domain->name);

        return $host !== null && $collision->campaignHostBlocked($host, (int) $campaign->id);
    }

    /**
     * @param  list<array{removal: CampaignLinkRemoval, url: string, link_id: int}>  $chunk
     * @param  array{type: string, message?: string, http_status?: int|null}  $outcome
     * @return bool True when the job should stop after scheduling continue
     */
    private function failOrRetryChunk(Campaign $campaign, array $chunk, int $maxAttempts, array $outcome): bool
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

            $campaign->forceFill(['deletion_status' => 'removing_links_failed'])->save();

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

        if ($campaign->deletion_status !== 'removing_links') {
            $campaign->forceFill(['deletion_status' => 'removing_links'])->save();
        }

        $this->scheduleContinue($delay);

        return true;
    }

    private function delaySeconds(string $outcomeType, int $attempts): int
    {
        if ($outcomeType === 'host_pressure') {
            return max(1, (int) config('campaign_deletion.link_operation_host_pressure_delay_seconds', 1800));
        }

        /** @var list<int> $backoff */
        $backoff = config('campaign_deletion.link_operation_soft_transient_backoff', [60, 120]);

        return (int) ($backoff[$attempts - 1] ?? end($backoff) ?: 120);
    }

    private function scheduleContinue(int $delaySeconds): void
    {
        ContinueRemoveCampaignLinksFromSite::dispatch($this->campaignId, $this->domainId)
            ->delay(now()->addSeconds(max(0, $delaySeconds)));
    }

    private function notifyDeletionWork(): void
    {
        app(CoalesceCampaignRemoteDeleteUpdates::class)->push($this->campaignId, $this->domainId);
    }
}

<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignDomain;
use App\Models\CampaignLinkUpdate;
use App\Services\FinalizeCampaignLinkUpdate;
use App\Services\UpdateRemoteCampaignLinkUrl;
use App\Support\CoalesceCampaignRemoteDeleteUpdates;
use App\Support\DomainHost;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Selected-link URL update for one domain (remote update-url).
 *
 * Soft/host-pressure/budget continues → ContinueUpdateCampaignLinkOnSite.
 * Local Link URL is applied only after FinalizeCampaignLinkUpdate succeeds for all sites.
 */
class UpdateCampaignLinkOnSite implements ShouldBeUnique, ShouldQueue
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
        return 'campaign-update-link:'.$this->campaignId.':'.$this->domainId;
    }

    public function handle(UpdateRemoteCampaignLinkUrl $updater, FinalizeCampaignLinkUpdate $finalize, RemoteBatchIdCollision $collision): void
    {
        $campaign = Campaign::query()->find($this->campaignId);

        if ($campaign === null || ! $this->updateIsActive($campaign)) {
            return;
        }

        $domain = CampaignDomain::query()->find($this->domainId);

        if ($domain === null) {
            return;
        }

        $deadline = microtime(true) + max(5, $this->timeout - 5);
        $maxAttempts = (int) config('campaign_deletion.link_operation_max_send_attempts', 3);

        CampaignLinkUpdate::query()
            ->where('campaign_id', $this->campaignId)
            ->where('campaign_domain_id', $this->domainId)
            ->where('status', 'running')
            ->update(['status' => 'pending']);

        $updates = CampaignLinkUpdate::query()
            ->where('campaign_id', $this->campaignId)
            ->where('campaign_domain_id', $this->domainId)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get();

        if ($updates->isEmpty()) {
            $finalize->syncWaveStatus($this->campaignId);

            return;
        }

        foreach ($updates as $update) {
            $campaign->refresh();

            if (! $this->updateIsActive($campaign)) {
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

            $outcome = $this->collisionBlocked($domain, $campaign, $collision)
                ? ['type' => 'permanent', 'message' => RemoteBatchIdCollision::MESSAGE, 'http_status' => null]
                : $updater->update(
                    $domain,
                    $this->campaignId,
                    (string) $update->from_url,
                    (string) $update->to_url,
                );

            if ($outcome['type'] === 'success') {
                $update->forceFill([
                    'status' => 'succeeded',
                    'last_error' => null,
                    'next_attempt_at' => null,
                ])->save();

                $finalize->afterAllDomainsSucceeded($this->campaignId, (int) $update->campaign_link_id);
                $this->notifyDeletionWork();

                continue;
            }

            $shouldStop = $this->failOrRetry($campaign, $update, $maxAttempts, $outcome);
            $this->notifyDeletionWork();

            if ($shouldStop) {
                $finalize->syncWaveStatus($this->campaignId);

                return;
            }
        }

        $finalize->syncWaveStatus($this->campaignId);
    }

    private function updateIsActive(Campaign $campaign): bool
    {
        return in_array($campaign->deletion_status, ['updating_links', 'updating_links_failed'], true);
    }

    private function collisionBlocked(CampaignDomain $domain, Campaign $campaign, RemoteBatchIdCollision $collision): bool
    {
        $host = DomainHost::normalize($domain->name);

        return $host !== null && $collision->campaignHostBlocked($host, (int) $campaign->id);
    }

    /**
     * @param  array{type: string, message?: string, http_status?: int|null}  $outcome
     * @return bool True when the job should stop after scheduling continue
     */
    private function failOrRetry(Campaign $campaign, CampaignLinkUpdate $update, int $maxAttempts, array $outcome): bool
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

            $campaign->forceFill(['deletion_status' => 'updating_links_failed'])->save();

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

        if ($campaign->deletion_status !== 'updating_links') {
            $campaign->forceFill(['deletion_status' => 'updating_links'])->save();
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
        ContinueUpdateCampaignLinkOnSite::dispatch($this->campaignId, $this->domainId)
            ->delay(now()->addSeconds(max(0, $delaySeconds)));
    }

    private function notifyDeletionWork(): void
    {
        app(CoalesceCampaignRemoteDeleteUpdates::class)->push($this->campaignId, $this->domainId);
    }
}

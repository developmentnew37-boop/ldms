<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignDomain;
use App\Models\CampaignSite;
use App\Services\DeleteRemoteCampaignLinks;
use App\Services\SyncCampaignDeletionWave;
use App\Support\CoalesceCampaignRemoteDeleteUpdates;
use App\Support\DomainHost;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Full-campaign remote wipe for one domain (DELETE by-batch-id).
 *
 * Soft/host-pressure retries use ContinueDeleteCampaignFromSite (not release()).
 * Unique per campaignId:domainId. On success SyncCampaignDeletionWave::syncRemoteWipe.
 */
class DeleteCampaignFromSite implements ShouldBeUnique, ShouldQueue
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
        return 'campaign-wipe:'.$this->campaignId.':'.$this->domainId;
    }

    public function handle(DeleteRemoteCampaignLinks $deleter, SyncCampaignDeletionWave $sync, RemoteBatchIdCollision $collision): void
    {
        $campaign = Campaign::query()->find($this->campaignId);

        if ($campaign === null || ! $this->deletionIsActive($campaign)) {
            return;
        }

        $domain = CampaignDomain::query()->find($this->domainId);
        $site = CampaignSite::query()
            ->where('campaign_id', $this->campaignId)
            ->where('campaign_domain_id', $this->domainId)
            ->first();

        if ($domain === null || $site === null) {
            $sync->syncRemoteWipe($this->campaignId);

            return;
        }

        if ($site->remote_delete_status === 'succeeded') {
            $sync->syncRemoteWipe($this->campaignId);

            return;
        }

        $expected = (int) $site->remote_delete_expected;

        if ($expected === 0) {
            $this->markSucceeded($site, 0);
            $sync->syncRemoteWipe($this->campaignId);

            return;
        }

        $maxAttempts = (int) config('campaign_deletion.max_send_attempts', 5);

        if ((int) $site->remote_delete_attempts >= $maxAttempts) {
            $this->markFailed($campaign, $site, 'Remote delete attempts exhausted.');

            return;
        }

        $site->forceFill([
            'remote_delete_status' => 'running',
            'remote_delete_error' => null,
            'next_attempt_at' => null,
        ])->save();

        $this->notifyRemoteDelete();

        if ($this->collisionBlocked($domain, $campaign, $collision)) {
            $this->markFailed($campaign, $site, RemoteBatchIdCollision::MESSAGE);

            return;
        }

        $outcome = $deleter->delete($domain, (int) $campaign->id);

        if ($outcome['type'] === 'success') {
            $this->markSucceeded($site, (int) ($outcome['deleted_count'] ?? 0));
            $sync->syncRemoteWipe($this->campaignId);

            return;
        }

        $this->failOrRetry($campaign, $site, $maxAttempts, $outcome);
    }

    private function deletionIsActive(Campaign $campaign): bool
    {
        return in_array($campaign->deletion_status, ['deleting_remote', 'remote_failed'], true);
    }

    private function collisionBlocked(CampaignDomain $domain, Campaign $campaign, RemoteBatchIdCollision $collision): bool
    {
        $host = DomainHost::normalize($domain->name);

        return $host !== null && $collision->campaignHostBlocked($host, (int) $campaign->id);
    }

    /**
     * @param  array{type: string, message?: string, http_status?: int|null}  $outcome
     */
    private function failOrRetry(Campaign $campaign, CampaignSite $site, int $maxAttempts, array $outcome): void
    {
        $attempts = $this->bumpAttempts($site);

        if ($outcome['type'] === 'permanent' || $attempts >= $maxAttempts) {
            $this->markFailed(
                $campaign,
                $site,
                (string) ($outcome['message'] ?? 'Remote delete failed.'),
                $outcome['http_status'] ?? null,
            );

            return;
        }

        $backoff = $outcome['type'] === 'host_pressure'
            ? config('campaign_deletion.host_pressure_backoff', [300, 600, 1200, 1800])
            : config('campaign_deletion.soft_transient_backoff', [60, 120, 300, 600]);

        /** @var list<int> $backoff */
        $delay = (int) ($backoff[$attempts - 1] ?? end($backoff) ?: 600);
        $message = (string) ($outcome['message'] ?? 'Temporary remote delete failure.');
        $httpStatus = $outcome['http_status'] ?? null;
        $error = is_int($httpStatus) ? $message.' (HTTP '.$httpStatus.')' : $message;

        $site->forceFill([
            'remote_delete_status' => 'pending',
            'remote_delete_error' => $error,
            'next_attempt_at' => now()->addSeconds($delay),
        ])->save();

        if ($campaign->deletion_status !== 'deleting_remote') {
            $campaign->forceFill(['deletion_status' => 'deleting_remote'])->save();
        }

        $this->notifyRemoteDelete();

        ContinueDeleteCampaignFromSite::dispatch($this->campaignId, $this->domainId)
            ->delay(now()->addSeconds(max(0, $delay)));
    }

    private function bumpAttempts(CampaignSite $site): int
    {
        $site->refresh();
        $attempts = (int) $site->remote_delete_attempts + 1;
        $site->forceFill(['remote_delete_attempts' => $attempts])->save();

        return $attempts;
    }

    private function markSucceeded(CampaignSite $site, int $deletedCount): void
    {
        $site->forceFill([
            'remote_delete_status' => 'succeeded',
            'remote_deleted_count' => $deletedCount,
            'remote_delete_error' => null,
            'remote_deleted_at' => now(),
            'next_attempt_at' => null,
        ])->save();
    }

    private function markFailed(Campaign $campaign, CampaignSite $site, string $message, ?int $httpStatus = null): void
    {
        $error = is_int($httpStatus) ? $message.' (HTTP '.$httpStatus.')' : $message;

        $site->forceFill([
            'remote_delete_status' => 'failed',
            'remote_delete_error' => $error,
            'next_attempt_at' => null,
        ])->save();

        $campaign->forceFill(['deletion_status' => 'remote_failed'])->save();

        $this->notifyRemoteDelete();
    }

    private function notifyRemoteDelete(): void
    {
        app(CoalesceCampaignRemoteDeleteUpdates::class)->push($this->campaignId, $this->domainId);
    }
}

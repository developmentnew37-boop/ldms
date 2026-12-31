<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignDomain;
use App\Models\CampaignSite;
use App\Services\CampaignLinkAssignment;
use App\Services\DeleteRemoteCampaignLinks;
use App\Services\SyncCampaignDeletionWave;
use App\Support\CoalesceCampaignRemoteDeleteUpdates;
use App\Support\DomainHost;
use App\Support\RemoteBatchIdCollision;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Wipe one domain’s remote links for this campaign, then detach the campaign_sites row.
 *
 * Soft retries → ContinueRemoveCampaignSite. Unique per campaignId:domainId.
 */
class RemoveCampaignSite implements ShouldBeUnique, ShouldQueue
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
        return 'campaign-remove-domain:'.$this->campaignId.':'.$this->domainId;
    }

    public function handle(
        DeleteRemoteCampaignLinks $deleter,
        SyncCampaignDeletionWave $sync,
        RemoteBatchIdCollision $collision,
        CampaignLinkAssignment $assignment,
    ): void {
        $campaign = Campaign::query()->find($this->campaignId);

        if ($campaign === null || ! $this->removalIsActive($campaign)) {
            return;
        }

        $domain = CampaignDomain::query()->find($this->domainId);
        $site = CampaignSite::query()
            ->where('campaign_id', $this->campaignId)
            ->where('campaign_domain_id', $this->domainId)
            ->first();

        if ($domain === null || $site === null) {
            $sync->syncDomainRemoval($this->campaignId);

            return;
        }

        if (! in_array($site->remote_delete_status, ['pending', 'running', 'failed'], true)) {
            return;
        }

        $expected = (int) $site->remote_delete_expected;
        $maxAttempts = (int) config('campaign_deletion.max_send_attempts', 5);

        if ($expected === 0) {
            $this->detachDomain($site, $sync, $assignment);

            return;
        }

        if ((int) $site->remote_delete_attempts >= $maxAttempts) {
            $this->markFailed($campaign, $site, 'Remote delete attempts exhausted.');

            return;
        }

        $site->forceFill([
            'remote_delete_status' => 'running',
            'remote_delete_error' => null,
            'next_attempt_at' => null,
        ])->save();

        $this->notifyDeletionWork();

        if ($this->collisionBlocked($domain, $campaign, $collision)) {
            $this->markFailed($campaign, $site, RemoteBatchIdCollision::MESSAGE);

            return;
        }

        $outcome = $deleter->delete($domain, (int) $campaign->id);

        if ($outcome['type'] === 'success') {
            $this->detachDomain($site, $sync, $assignment);

            return;
        }

        $this->failOrRetry($campaign, $site, $maxAttempts, $outcome);
    }

    private function removalIsActive(Campaign $campaign): bool
    {
        return in_array($campaign->deletion_status, ['removing_domains', 'removing_domains_failed'], true);
    }

    private function collisionBlocked(CampaignDomain $domain, Campaign $campaign, RemoteBatchIdCollision $collision): bool
    {
        $host = DomainHost::normalize($domain->name);

        return $host !== null && $collision->campaignHostBlocked($host, (int) $campaign->id);
    }

    private function detachDomain(
        CampaignSite $site,
        SyncCampaignDeletionWave $sync,
        CampaignLinkAssignment $assignment,
    ): void {
        DB::transaction(function () use ($site, $sync, $assignment): void {
            $assignment->stripSiteIds((int) $site->campaign_id, [(int) $site->id]);
            CampaignSite::query()->whereKey($site->id)->delete();
            $sync->syncDomainRemoval((int) $site->campaign_id);
        });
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

        if ($campaign->deletion_status !== 'removing_domains') {
            $campaign->forceFill(['deletion_status' => 'removing_domains'])->save();
        }

        $this->notifyDeletionWork();

        ContinueRemoveCampaignSite::dispatch($this->campaignId, $this->domainId)
            ->delay(now()->addSeconds(max(0, $delay)));
    }

    private function bumpAttempts(CampaignSite $site): int
    {
        $site->refresh();
        $attempts = (int) $site->remote_delete_attempts + 1;
        $site->forceFill(['remote_delete_attempts' => $attempts])->save();

        return $attempts;
    }

    private function markFailed(Campaign $campaign, CampaignSite $site, string $message, ?int $httpStatus = null): void
    {
        $error = is_int($httpStatus) ? $message.' (HTTP '.$httpStatus.')' : $message;

        $site->forceFill([
            'remote_delete_status' => 'failed',
            'remote_delete_error' => $error,
            'next_attempt_at' => null,
        ])->save();

        $campaign->forceFill(['deletion_status' => 'removing_domains_failed'])->save();

        $this->notifyDeletionWork();
    }

    private function notifyDeletionWork(): void
    {
        app(CoalesceCampaignRemoteDeleteUpdates::class)->push($this->campaignId, $this->domainId);
    }
}

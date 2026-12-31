<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignDomain;
use App\Models\CampaignSite;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Locally abandons a failed/exhausted remote wipe or domain-removal row so a
 * suspended site cannot block the campaign forever. Does not call the remote API.
 */
class ForceAbandonCampaignSiteRemoteDelete
{
    public function __construct(
        private SyncCampaignDeletionWave $sync,
        private CampaignLinkAssignment $assignment,
    ) {}

    /**
     * @return array{batch_deleted: bool, domain_name: string, mode: 'domain_removal'|'remote_wipe'}
     */
    public function handle(Campaign $campaign, CampaignDomain $domain): array
    {
        $removing = $campaign->hasActiveDomainRemoval();
        $wiping = $campaign->hasActiveRemoteDelete();

        if (! $removing && ! $wiping) {
            throw new RuntimeException('Deletion work is not active for this campaign.');
        }

        $site = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->where('campaign_domain_id', $domain->id)
            ->first();

        if ($site === null) {
            throw new RuntimeException('This domain is not part of the campaign.');
        }

        if (! $this->isEligible($site)) {
            throw new RuntimeException('This site is not eligible to abandon remote delete.');
        }

        $domainName = $domain->name ?: 'domain-'.$domain->id;

        if ($removing) {
            $campaignDeleted = false;

            DB::transaction(function () use ($site, &$campaignDeleted): void {
                $this->assignment->stripSiteIds((int) $site->campaign_id, [(int) $site->id]);
                CampaignSite::query()->whereKey($site->id)->delete();
                $campaignDeleted = $this->sync->syncDomainRemoval((int) $site->campaign_id);
            });

            return [
                'batch_deleted' => $campaignDeleted,
                'domain_name' => $domainName,
                'mode' => 'domain_removal',
            ];
        }

        DB::transaction(function () use ($site): void {
            $locked = CampaignSite::query()->whereKey($site->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $locked->forceFill([
                'remote_delete_status' => 'succeeded',
                'remote_delete_error' => null,
                'next_attempt_at' => null,
                'remote_deleted_at' => $locked->remote_deleted_at ?? now(),
            ])->save();
        });

        $campaignDeleted = $this->sync->syncRemoteWipe((int) $campaign->id);

        return [
            'batch_deleted' => $campaignDeleted,
            'domain_name' => $domainName,
            'mode' => 'remote_wipe',
        ];
    }

    public function isEligible(CampaignSite $site): bool
    {
        $status = $site->remote_delete_status;
        $maxAttempts = (int) config('campaign_deletion.max_send_attempts', 5);
        $attempts = (int) $site->remote_delete_attempts;

        if ($status === 'failed') {
            return true;
        }

        return in_array($status, ['pending', 'running'], true) && $attempts >= $maxAttempts;
    }
}

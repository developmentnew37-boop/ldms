<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignLink;
use App\Models\CampaignLinkUpdate;
use App\Support\CoalesceCampaignRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;

/**
 * Applies the local URL change after every remote site for a link has succeeded,
 * and keeps batch deletion_status in sync for the update wave.
 */
class FinalizeCampaignLinkUpdate
{
    /**
     * After every CampaignLinkUpdate row for the link has succeeded, set links.link = to_url
     * and clear those rows. No-ops if the wave is inactive or the link is already gone.
     */
    public function afterAllDomainsSucceeded(int $campaignId, int $linkId): void
    {
        $incomplete = CampaignLinkUpdate::query()
            ->where('campaign_link_id', $linkId)
            ->where('status', '!=', 'succeeded')
            ->exists();

        if ($incomplete) {
            return;
        }

        $toUrl = null;

        DB::transaction(function () use ($campaignId, $linkId, &$toUrl): void {
            /** @var Campaign|null $campaign */
            $campaign = Campaign::query()->whereKey($campaignId)->lockForUpdate()->first();

            if ($campaign === null || ! $this->updateIsActive($campaign)) {
                return;
            }

            $link = CampaignLink::query()
                ->whereKey($linkId)
                ->where('campaign_id', $campaignId)
                ->lockForUpdate()
                ->first();

            if ($link === null) {
                CampaignLinkUpdate::query()->where('campaign_link_id', $linkId)->delete();

                return;
            }

            $sample = CampaignLinkUpdate::query()
                ->where('campaign_link_id', $linkId)
                ->where('status', 'succeeded')
                ->orderBy('id')
                ->first();

            if ($sample === null) {
                return;
            }

            $toUrl = (string) $sample->to_url;
            $link->forceFill(['link' => $toUrl])->save();

            CampaignLinkUpdate::query()->where('campaign_link_id', $linkId)->delete();
        });

        $this->syncWaveStatus($campaignId);
    }

    public function syncWaveStatus(int $campaignId): void
    {
        $touched = false;

        DB::transaction(function () use ($campaignId, &$touched): void {
            /** @var Campaign|null $campaign */
            $campaign = Campaign::query()->whereKey($campaignId)->lockForUpdate()->first();

            if ($campaign === null || ! $this->updateIsActive($campaign)) {
                return;
            }

            $touched = true;

            $hasFailed = CampaignLinkUpdate::query()
                ->where('campaign_id', $campaign->id)
                ->where('status', 'failed')
                ->exists();

            if ($hasFailed) {
                $campaign->forceFill(['deletion_status' => 'updating_links_failed'])->save();

                return;
            }

            $hasInFlight = CampaignLinkUpdate::query()
                ->where('campaign_id', $campaign->id)
                ->whereIn('status', ['pending', 'running'])
                ->exists();

            if ($hasInFlight) {
                $campaign->forceFill(['deletion_status' => 'updating_links'])->save();

                return;
            }

            $campaign->forceFill($campaign->clearedDeletionWave())->save();
        });

        if ($touched) {
            app(CoalesceCampaignRemoteDeleteUpdates::class)->push($campaignId);
        }
    }

    private function updateIsActive(Campaign $campaign): bool
    {
        return in_array($campaign->deletion_status, ['updating_links', 'updating_links_failed'], true);
    }
}

<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignDomain;
use App\Models\CampaignLinkRemoval;
use App\Models\CampaignLinkUpdate;
use App\Support\CoalesceCampaignRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Locally abandons unfinished link-remove or link-update rows for one site so a
 * stuck remote cannot block the wave. Does not call the remote API.
 */
class ForceAbandonCampaignLinkOperation
{
    public function __construct(
        private FinalizeCampaignLinkRemoval $finalizeRemoval,
        private FinalizeCampaignLinkUpdate $finalizeUpdate,
    ) {}

    /**
     * @return array{mode: 'removal'|'update', domain_name: string, abandoned: int}
     */
    public function handle(Campaign $campaign, CampaignDomain $domain): array
    {
        if ($campaign->hasActiveLinkRemoval()) {
            return $this->abandonRemovals($campaign, $domain);
        }

        if ($campaign->hasActiveLinkUpdate()) {
            return $this->abandonUpdates($campaign, $domain);
        }

        throw new RuntimeException('Link remove/update work is not active for this campaign.');
    }

    /**
     * @return array{mode: 'removal', domain_name: string, abandoned: int}
     */
    private function abandonRemovals(Campaign $campaign, CampaignDomain $domain): array
    {
        $rows = CampaignLinkRemoval::query()
            ->where('campaign_id', $campaign->id)
            ->where('campaign_domain_id', $domain->id)
            ->whereIn('status', ['pending', 'running'])
            ->get();

        if ($rows->isEmpty()) {
            throw new RuntimeException('This site has no pending or running link removals to abandon.');
        }

        $abandoned = 0;

        DB::transaction(function () use ($rows, &$abandoned): void {
            foreach ($rows as $row) {
                $row->forceFill([
                    'status' => 'failed',
                    'last_error' => 'Abandoned by operator.',
                    'next_attempt_at' => null,
                ])->save();
                $abandoned++;
            }
        });

        $this->finalizeRemoval->syncWaveStatus((int) $campaign->id);
        app(CoalesceCampaignRemoteDeleteUpdates::class)->push((int) $campaign->id, (int) $domain->id);

        return [
            'mode' => 'removal',
            'domain_name' => $domain->name ?: 'domain-'.$domain->id,
            'abandoned' => $abandoned,
        ];
    }

    /**
     * @return array{mode: 'update', domain_name: string, abandoned: int}
     */
    private function abandonUpdates(Campaign $campaign, CampaignDomain $domain): array
    {
        $rows = CampaignLinkUpdate::query()
            ->where('campaign_id', $campaign->id)
            ->where('campaign_domain_id', $domain->id)
            ->whereIn('status', ['pending', 'running'])
            ->get();

        if ($rows->isEmpty()) {
            throw new RuntimeException('This site has no pending or running link URL updates to abandon.');
        }

        $abandoned = 0;

        DB::transaction(function () use ($rows, &$abandoned): void {
            foreach ($rows as $row) {
                $row->forceFill([
                    'status' => 'failed',
                    'last_error' => 'Abandoned by operator.',
                    'next_attempt_at' => null,
                ])->save();
                $abandoned++;
            }
        });

        $this->finalizeUpdate->syncWaveStatus((int) $campaign->id);
        app(CoalesceCampaignRemoteDeleteUpdates::class)->push((int) $campaign->id, (int) $domain->id);

        return [
            'mode' => 'update',
            'domain_name' => $domain->name ?: 'domain-'.$domain->id,
            'abandoned' => $abandoned,
        ];
    }
}

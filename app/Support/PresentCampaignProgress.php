<?php

namespace App\Support;

use App\Models\Campaign;
use App\Models\CampaignSite;
use App\Services\RetryFailedCampaignSites;

class PresentCampaignProgress
{
    /**
     * Compact campaign progress payload for WebSocket clients.
     *
     * @return array<string, mixed>
     */
    public static function from(Campaign $campaign, bool $includeOwner = false): array
    {
        $totalLinks = (int) $campaign->total_links;
        $totalDomains = (int) $campaign->total_domains;
        $deliveryTotal = self::assignedDeliveryTotal($campaign);
        $processed = (int) $campaign->processed_count;
        $success = (int) $campaign->success_count;
        $failed = (int) $campaign->failed_count;
        $remaining = max(0, $deliveryTotal - $processed);
        $retryableFailedDomains = app(RetryFailedCampaignSites::class)->retryableSiteCount($campaign);

        $item = [
            'id' => (int) $campaign->id,
            'total_links' => $totalLinks,
            'total_domains' => $totalDomains,
            'delivery_total' => $deliveryTotal,
            'processed_count' => $processed,
            'success_count' => $success,
            'failed_count' => $failed,
            'remaining_count' => $remaining,
            'status' => self::statusLabel($campaign, $deliveryTotal, $processed, $failed),
            'paused_at' => $campaign->paused_at?->clone()->utc()->toIso8601String(),
            'is_paused' => $campaign->isPaused(),
            'can_pause' => $campaign->canPause(),
            'can_resume' => $campaign->canResume(),
            'can_retry_failed' => $failed > 0
                && $retryableFailedDomains > 0
                && ! $campaign->isPaused()
                && ! $campaign->hasActiveDeletionWork(),
            'retryable_failed_domains' => $retryableFailedDomains,
            'completed_at' => $campaign->completed_at?->clone()->utc()->toIso8601String(),
            'updated_at' => $campaign->updated_at?->clone()->utc()->toIso8601String(),
        ];

        if ($includeOwner) {
            $item['owner'] = $campaign->user?->name ?? '';
        }

        return $item;
    }

    private static function assignedDeliveryTotal(Campaign $campaign): int
    {
        if ($campaign->relationLoaded('sites')) {
            return (int) $campaign->sites->sum('total_links');
        }

        return (int) CampaignSite::query()->where('campaign_id', $campaign->id)->sum('total_links');
    }

    private static function statusLabel(Campaign $campaign, int $deliveryTotal, int $processed, int $failed): string
    {
        if ($campaign->isPaused()) {
            return 'Paused';
        }

        if ($processed === 0) {
            return $campaign->started_at !== null ? 'Processing' : 'Queued';
        }

        if ($processed < $deliveryTotal) {
            return 'Processing';
        }

        if ($failed === 0) {
            return 'Completed';
        }

        if ($failed === $deliveryTotal) {
            return 'Failed';
        }

        return 'Completed with failures';
    }
}

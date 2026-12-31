<?php

namespace App\Support;

use App\Models\WpBatch;
use App\Services\RetryFailedWpBatchDomains;

class PresentWpBatchProgress
{
    /**
     * Compact WP batch progress payload for WebSocket clients.
     *
     * @return array<string, mixed>
     */
    public static function from(WpBatch $batch, bool $includeOwner = false): array
    {
        $totalLinks = (int) $batch->total_links;
        $totalDomains = (int) $batch->total_domains;
        $deliveryTotal = $totalLinks * max(1, $totalDomains);
        $processed = (int) $batch->processed_count;
        $success = (int) $batch->success_count;
        $failed = (int) $batch->failed_count;
        $remaining = max(0, $deliveryTotal - $processed);
        $retryableFailedDomains = $failed > 0 ? app(RetryFailedWpBatchDomains::class)->retryableDomainCount($batch) : 0;

        $item = [
            'id' => (int) $batch->id,
            'total_links' => $totalLinks,
            'total_domains' => $totalDomains,
            'delivery_total' => $deliveryTotal,
            'processed_count' => $processed,
            'success_count' => $success,
            'failed_count' => $failed,
            'remaining_count' => $remaining,
            'status' => self::statusLabel($batch, $deliveryTotal, $processed, $failed),
            'paused_at' => $batch->paused_at?->clone()->utc()->toIso8601String(),
            'is_paused' => $batch->isPaused(),
            'can_pause' => $batch->canPause(),
            'can_resume' => $batch->canResume(),
            'retryable_failed_domains' => $retryableFailedDomains,
            'can_retry_failed' => $retryableFailedDomains > 0
                && ! $batch->isPaused()
                && ! $batch->hasActiveDeletionWork(),
            'completed_at' => $batch->completed_at?->clone()->utc()->toIso8601String(),
            'updated_at' => $batch->updated_at?->clone()->utc()->toIso8601String(),
        ];

        if ($includeOwner) {
            $item['owner'] = $batch->user?->name ?? '';
        }

        return $item;
    }

    private static function statusLabel(WpBatch $batch, int $deliveryTotal, int $processed, int $failed): string
    {
        if ($batch->isPaused()) {
            return 'Paused';
        }

        if ($processed === 0) {
            return $batch->started_at !== null ? 'Processing' : 'Queued';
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

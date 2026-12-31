<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Maps a Batch into the Alpine dashboard overview DTO.
 */
class PresentDashboardBatch
{
    /**
     * @return array{
     *     id: string,
     *     name: string,
     *     subtitle: string,
     *     date: string,
     *     updatedAt: string,
     *     domains: int,
     *     links: int,
     *     total: int,
     *     successful: int,
     *     failed: int,
     *     pending: int,
     *     status: string
     * }
     */
    public function present(Batch $batch, User $viewer): array
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $totalLinks = (int) $batch->total_links;
        $totalDomains = (int) $batch->total_domains;
        $total = $totalLinks * max(1, $totalDomains);
        $successful = (int) $batch->success_count;
        $failed = (int) $batch->failed_count;

        $createdAt = $this->inAppTimezone($batch->created_at, $timezone);
        $updatedAt = $this->inAppTimezone($batch->updated_at ?? $batch->created_at, $timezone);

        return [
            'id' => (string) $batch->id,
            'name' => (string) $batch->name,
            'subtitle' => $this->subtitle($batch, $viewer),
            'date' => $createdAt->toDateString(),
            'updatedAt' => $updatedAt->toIso8601String(),
            'domains' => $totalDomains,
            'links' => $totalLinks,
            'total' => $total,
            'successful' => $successful,
            'failed' => $failed,
            'pending' => max(0, $total - $successful - $failed),
            'status' => $this->displayStatus($batch, $total),
        ];
    }

    private function subtitle(Batch $batch, User $viewer): string
    {
        if (! $this->managesEveryDomain($viewer)) {
            return '';
        }

        $ownerName = trim((string) ($batch->user?->name ?? ''));

        if ($ownerName === '' || (int) $batch->user_id === (int) $viewer->id) {
            return '';
        }

        return $ownerName;
    }

    private function displayStatus(Batch $batch, int $deliveryTotal): string
    {
        return match ($batch->deletion_status) {
            'removing_domains' => 'Removing domains',
            'removing_domains_failed' => 'Domain removal failed',
            'deleting_remote' => 'Remote wipe',
            'remote_failed' => 'Remote wipe failed',
            'removing_links' => 'Removing links',
            'removing_links_failed' => 'Link removal failed',
            'updating_links' => 'Updating links',
            'updating_links_failed' => 'Link update failed',
            default => $this->distributionStatus($batch, $deliveryTotal),
        };
    }

    private function distributionStatus(Batch $batch, int $deliveryTotal): string
    {
        if ($batch->isPaused()) {
            return 'Paused';
        }

        $processed = (int) $batch->processed_count;
        $failed = (int) $batch->failed_count;
        $started = $batch->started_at !== null;

        if ($processed === 0) {
            return $started ? 'Processing' : 'Queued';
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

    private function inAppTimezone(?CarbonInterface $value, string $timezone): Carbon
    {
        $moment = $value === null ? now($timezone) : Carbon::parse($value)->timezone($timezone);

        return $moment;
    }

    private function managesEveryDomain(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'admin'], true);
    }
}

<?php

namespace App\Models;

use Database\Factories\BatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Link batch aggregate: counters, pause, and deletion_status wave flags.
 * hasActive* helpers gate wipe / link-op / domain-removal UI and jobs.
 */
#[Fillable([
    'name',
    'slug',
    'description',
    'chunksize',
    'total_links',
    'total_domains',
    'processed_count',
    'success_count',
    'failed_count',
    'started_at',
    'completed_at',
    'user_id',
])]
class Batch extends Model
{
    /** @use HasFactory<BatchFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'chunksize' => 'integer',
            'total_links' => 'integer',
            'total_domains' => 'integer',
            'processed_count' => 'integer',
            'success_count' => 'integer',
            'failed_count' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'paused_at' => 'datetime',
            'last_auto_retried_at' => 'datetime',
            'deletion_started_at' => 'datetime',
            'deletion_sites_total' => 'integer',
        ];
    }

    /**
     * Record the first clock and site snapshot for a deletion wave.
     * Retries keep both values; only a new wave after a clear sets them again.
     */
    public function beginDeletionWave(string $status, int $sitesTotal): void
    {
        $attributes = [
            'deletion_status' => $status,
        ];

        if ($this->deletion_started_at === null) {
            $attributes['deletion_started_at'] = now();
        }

        if ($this->deletion_sites_total === null) {
            $attributes['deletion_sites_total'] = max(0, $sitesTotal);
        }

        $this->forceFill($attributes)->save();
    }

    /**
     * @return array{deletion_status: null, deletion_started_at: null, deletion_sites_total: null}
     */
    public function clearedDeletionWave(): array
    {
        return [
            'deletion_status' => null,
            'deletion_started_at' => null,
            'deletion_sites_total' => null,
        ];
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null && $this->completed_at === null;
    }

    public function canPause(): bool
    {
        return $this->completed_at === null
            && ! $this->isPaused()
            && ! $this->hasActiveDeletionWork();
    }

    public function canResume(): bool
    {
        return $this->isPaused() && ! $this->hasActiveDeletionWork();
    }

    public function isRemoteDeleting(): bool
    {
        return $this->deletion_status === 'deleting_remote';
    }

    public function isRemoteDeleteFailed(): bool
    {
        return $this->deletion_status === 'remote_failed';
    }

    public function hasActiveRemoteDelete(): bool
    {
        return $this->isRemoteDeleting() || $this->isRemoteDeleteFailed();
    }

    public function isRemovingDomains(): bool
    {
        return $this->deletion_status === 'removing_domains';
    }

    public function isRemovingDomainsFailed(): bool
    {
        return $this->deletion_status === 'removing_domains_failed';
    }

    public function hasActiveDomainRemoval(): bool
    {
        return $this->isRemovingDomains() || $this->isRemovingDomainsFailed();
    }

    public function isRemovingLinks(): bool
    {
        return $this->deletion_status === 'removing_links';
    }

    public function isRemovingLinksFailed(): bool
    {
        return $this->deletion_status === 'removing_links_failed';
    }

    public function hasActiveLinkRemoval(): bool
    {
        return $this->isRemovingLinks() || $this->isRemovingLinksFailed();
    }

    public function isUpdatingLinks(): bool
    {
        return $this->deletion_status === 'updating_links';
    }

    public function isUpdatingLinksFailed(): bool
    {
        return $this->deletion_status === 'updating_links_failed';
    }

    public function hasActiveLinkUpdate(): bool
    {
        return $this->isUpdatingLinks() || $this->isUpdatingLinksFailed();
    }

    public function hasActiveDeletionWork(): bool
    {
        return $this->hasActiveRemoteDelete()
            || $this->hasActiveDomainRemoval()
            || $this->hasActiveLinkRemoval()
            || $this->hasActiveLinkUpdate();
    }

    public function linkRemovals(): HasMany
    {
        return $this->hasMany(BatchLinkRemoval::class);
    }

    public function linkUpdates(): HasMany
    {
        return $this->hasMany(BatchLinkUpdate::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function links(): HasMany
    {
        return $this->hasMany(Link::class);
    }

    public function batchDomains(): HasMany
    {
        return $this->hasMany(BatchDomain::class);
    }
}

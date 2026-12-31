<?php

namespace App\Models;

use Database\Factories\CampaignSiteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'campaign_id',
    'campaign_domain_id',
    'user_id',
    'total_chunks',
    'completed_chunks',
    'failed_chunks',
    'total_links',
    'completed_links',
    'failed_links',
    'failed_links_chunks_data',
    'chunk_results',
    'attempts',
    'last_error',
    'next_attempt_at',
    'completed_at',
    'remote_delete_status',
    'remote_delete_expected',
    'remote_deleted_count',
    'remote_delete_attempts',
    'remote_delete_error',
    'remote_deleted_at',
])]
class CampaignSite extends Model
{
    /** @use HasFactory<CampaignSiteFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_chunks' => 'integer',
            'completed_chunks' => 'integer',
            'failed_chunks' => 'integer',
            'total_links' => 'integer',
            'completed_links' => 'integer',
            'failed_links' => 'integer',
            'failed_links_chunks_data' => 'array',
            'chunk_results' => 'array',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'completed_at' => 'datetime',
            'remote_delete_expected' => 'integer',
            'remote_deleted_count' => 'integer',
            'remote_delete_attempts' => 'integer',
            'remote_deleted_at' => 'datetime',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(CampaignDomain::class, 'campaign_domain_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

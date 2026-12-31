<?php

namespace App\Models;

use Database\Factories\WpBatchDomainFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'wp_batch_id',
    'wp_domain_id',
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
class WpBatchDomain extends Model
{
    /** @use HasFactory<WpBatchDomainFactory> */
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

    public function wpBatch(): BelongsTo
    {
        return $this->belongsTo(WpBatch::class);
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(WpDomain::class, 'wp_domain_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

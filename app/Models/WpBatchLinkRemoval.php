<?php

namespace App\Models;

use Database\Factories\WpBatchLinkRemovalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'wp_batch_id',
    'wp_link_id',
    'wp_domain_id',
    'status',
    'attempts',
    'last_error',
    'next_attempt_at',
])]
class WpBatchLinkRemoval extends Model
{
    /** @use HasFactory<WpBatchLinkRemovalFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
        ];
    }

    public function wpBatch(): BelongsTo
    {
        return $this->belongsTo(WpBatch::class);
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(WpLink::class, 'wp_link_id');
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(WpDomain::class, 'wp_domain_id');
    }
}

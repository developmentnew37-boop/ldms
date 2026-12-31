<?php

namespace App\Models;

use Database\Factories\WpLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'keyword',
    'link',
    'nofollow',
    'wp_batch_id',
    'user_id',
    'chunk_id',
    'extra_data',
])]
class WpLink extends Model
{
    /** @use HasFactory<WpLinkFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'nofollow' => 'boolean',
            'chunk_id' => 'integer',
            'extra_data' => 'array',
        ];
    }

    public function wpBatch(): BelongsTo
    {
        return $this->belongsTo(WpBatch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

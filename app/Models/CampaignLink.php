<?php

namespace App\Models;

use Database\Factories\CampaignLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'keyword',
    'link',
    'nofollow',
    'campaign_id',
    'user_id',
    'extra_data',
    'assigned_sites',
])]
class CampaignLink extends Model
{
    /** @use HasFactory<CampaignLinkFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'nofollow' => 'boolean',
            'extra_data' => 'array',
            'assigned_sites' => 'array',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

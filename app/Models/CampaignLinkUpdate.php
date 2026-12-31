<?php

namespace App\Models;

use Database\Factories\CampaignLinkUpdateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'campaign_id',
    'campaign_link_id',
    'campaign_domain_id',
    'from_url',
    'to_url',
    'status',
    'attempts',
    'last_error',
    'next_attempt_at',
])]
class CampaignLinkUpdate extends Model
{
    /** @use HasFactory<CampaignLinkUpdateFactory> */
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

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(CampaignLink::class, 'campaign_link_id');
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(CampaignDomain::class, 'campaign_domain_id');
    }
}

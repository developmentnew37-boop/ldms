<?php

namespace App\Models;

use Database\Factories\UserWebhookFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'secret',
    'secret_hash',
    'previous_secret',
    'previous_secret_hash',
    'rotated_at',
    'previous_valid_until',
])]
#[Hidden(['secret', 'secret_hash', 'previous_secret', 'previous_secret_hash'])]
class UserWebhook extends Model
{
    /** @use HasFactory<UserWebhookFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'previous_secret' => 'encrypted',
            'rotated_at' => 'datetime',
            'previous_valid_until' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

<?php

namespace App\Models;

use Database\Factories\WebhookEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'action', 'hostname', 'domain_type', 'http_status', 'message'])]
class WebhookEvent extends Model
{
    /** @use HasFactory<WebhookEventFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'http_status' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function record(
        ?int $userId,
        string $action,
        int $httpStatus,
        string $message,
        ?string $hostname = null,
        ?string $domainType = null,
    ): void {
        self::query()->create([
            'user_id' => $userId,
            'action' => $action,
            'hostname' => $hostname,
            'domain_type' => $domainType,
            'http_status' => $httpStatus,
            'message' => $message,
        ]);
    }
}

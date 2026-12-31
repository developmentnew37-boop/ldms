<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\WpDomainFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['name', 'api_url', 'api_key', 'wp_category_id', 'wp_group_id', 'notes', 'connection_status'])]
#[Hidden(['api_key'])]
class WpDomain extends Model
{
    /** @use HasFactory<WpDomainFactory> */
    use HasFactory;

    public const CONNECTION_CHECKING = 'checking';

    public const CONNECTION_CONNECTED = 'connected';

    public const CONNECTION_INVALID = 'invalid';

    public const CONNECTION_UNCONFIRMED = 'unconfirmed';

    public const CONNECTION_UNREACHABLE = 'unreachable';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'last_error' => 'integer',
            'consecutive_failures' => 'integer',
            'check_attempts' => 'integer',
            'check_generation' => 'integer',
            'last_checked_at' => 'datetime',
            'cooldown_until' => 'datetime',
            'next_attempt_at' => 'datetime',
            'check_started_at' => 'datetime',
            'show_hidden_links' => 'boolean',
            'visibility_checked_at' => 'datetime',
            'block_inspect' => 'boolean',
            'inspect_checked_at' => 'datetime',
            'bots_only' => 'boolean',
            'bots_only_checked_at' => 'datetime',
        ];
    }

    /**
     * Indexed connection bucket derived from health columns.
     */
    public function connectionStatusFromHealth(): string
    {
        if ($this->last_checked_at === null) {
            return self::CONNECTION_CHECKING;
        }

        if ($this->last_error === null && $this->last_health_error === null) {
            return self::CONNECTION_CONNECTED;
        }

        if ($this->last_error === 401) {
            return self::CONNECTION_INVALID;
        }

        if ($this->last_error === 200) {
            return self::CONNECTION_UNCONFIRMED;
        }

        return self::CONNECTION_UNREACHABLE;
    }

    public function refreshConnectionStatus(): static
    {
        $this->connection_status = $this->connectionStatusFromHealth();

        return $this;
    }

    /**
     * @return array{connection: string, connection_label: string}
     */
    public function connectionState(): array
    {
        return $this->connectionStateFor($this->connectionStatusFromHealth());
    }

    /**
     * List filters/summary use connection_status; expose that same bucket on list rows.
     *
     * @return array{connection: string, connection_label: string}
     */
    public function listedConnectionState(): array
    {
        $connection = filled($this->connection_status)
            ? (string) $this->connection_status
            : $this->connectionStatusFromHealth();

        return $this->connectionStateFor($connection);
    }

    /**
     * @return array{connection: string, connection_label: string}
     */
    private function connectionStateFor(string $connection): array
    {
        return [
            'connection' => $connection,
            'connection_label' => match ($connection) {
                self::CONNECTION_CHECKING => 'Checking',
                self::CONNECTION_CONNECTED => 'Connected',
                self::CONNECTION_INVALID => 'Invalid API key.',
                self::CONNECTION_UNCONFIRMED => 'The domain did not confirm the connection.',
                default => 'The domain could not be reached.',
            },
        ];
    }

    public function attemptTotal(): int
    {
        if ($this->last_checked_at === null) {
            return 5;
        }

        return max(1, (int) $this->check_attempts);
    }

    public function lastErrorLabel(): ?string
    {
        if ($this->last_error !== null && $this->last_error > 0) {
            return (string) $this->last_error;
        }

        return match ($this->last_health_error) {
            'The connection timed out.' => 'Timeout',
            'The domain name could not be resolved.' => 'DNS',
            'The domain could not be reached.' => 'Unreachable',
            default => null,
        };
    }

    public function canRetry(?CarbonInterface $now = null): bool
    {
        $now ??= now();

        if ($this->connectionState()['connection'] === 'connected') {
            return false;
        }

        if ($this->next_attempt_at !== null && $this->next_attempt_at->greaterThan($now->copy()->subSeconds(30))) {
            return false;
        }

        if ($this->last_checked_at === null && $this->check_started_at !== null && $this->check_started_at->greaterThan($now->copy()->subSeconds(25))) {
            return false;
        }

        if ($this->last_checked_at === null && $this->next_attempt_at === null && $this->check_started_at === null && $this->updated_at !== null && $this->updated_at->greaterThan($now->copy()->subSeconds(25))) {
            return false;
        }

        return true;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WpCategory::class, 'wp_category_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(WpGroup::class, 'wp_group_id');
    }
}

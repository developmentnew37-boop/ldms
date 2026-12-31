<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\SettingChange;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

class AppSettings
{
    public const CACHE_KEY = 'app_settings.bag';

    /**
     * @return array<string, array{type: string, config: string}>
     */
    public static function definitions(): array
    {
        return [
            'default_chunksize' => ['type' => 'int', 'config' => 'ldms.default_chunksize'],
            'max_concurrent_per_group' => ['type' => 'int', 'config' => 'batch_distribution.max_concurrent_per_group'],
            'run_budget_seconds' => ['type' => 'int', 'config' => 'batch_distribution.run_budget_seconds'],
            'job_timeout_seconds' => ['type' => 'int', 'config' => 'batch_distribution.job_timeout_seconds'],
            'http_connect_timeout_seconds' => ['type' => 'int', 'config' => 'batch_distribution.http_connect_timeout_seconds'],
            'http_timeout_seconds' => ['type' => 'int', 'config' => 'batch_distribution.http_timeout_seconds'],
            'max_send_attempts' => ['type' => 'int', 'config' => 'batch_distribution.max_send_attempts'],
            'queue_tries' => ['type' => 'int', 'config' => 'batch_distribution.queue_tries'],
            'continue_release_seconds' => ['type' => 'int', 'config' => 'batch_distribution.continue_release_seconds'],
            'group_slot_ttl_seconds' => ['type' => 'int', 'config' => 'batch_distribution.group_slot_ttl_seconds'],
            'soft_transient_backoff' => ['type' => 'int_list', 'config' => 'batch_distribution.soft_transient_backoff'],
            'host_pressure_backoff' => ['type' => 'int_list', 'config' => 'batch_distribution.host_pressure_backoff'],
            'auto_retry_enabled' => ['type' => 'bool', 'config' => 'ldms.auto_retry_enabled'],
            'auto_retry_at' => ['type' => 'time', 'config' => 'ldms.auto_retry_at'],
            'auto_retry_batch_limit' => ['type' => 'int', 'config' => 'ldms.auto_retry_batch_limit'],
            'auto_retry_max_pending_jobs' => ['type' => 'int', 'config' => 'ldms.auto_retry_max_pending_jobs'],
            'auto_retry_max_pending_deletion_jobs' => ['type' => 'int', 'config' => 'ldms.auto_retry_max_pending_deletion_jobs'],
            'webhook_rotate_hours' => ['type' => 'int', 'config' => 'ldms.webhook_rotate_hours'],
        ];
    }

    /**
     * Effective values for the settings form (DB override or config default).
     *
     * @return array<string, int|string>
     */
    public static function formValues(): array
    {
        $bag = self::bag();
        $values = [];

        foreach (self::definitions() as $key => $definition) {
            $raw = $bag[$key] ?? config($definition['config']);
            $values[$key] = self::formValue($definition['type'], $raw);
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    public static function persist(array $input, ?User $actor = null): array
    {
        $bag = self::bag();
        $written = [];

        foreach (self::definitions() as $key => $definition) {
            if (! array_key_exists($key, $input)) {
                continue;
            }

            $newValue = self::storedValue($definition['type'], $input[$key]);
            $oldValue = array_key_exists($key, $bag) ? (string) $bag[$key] : self::defaultStoredValue($key);

            if ($oldValue === $newValue) {
                continue;
            }

            Setting::query()->updateOrCreate(
                ['key' => $key],
                ['value' => $newValue],
            );

            SettingChange::query()->create([
                'user_id' => $actor?->id,
                'key' => $key,
                'old_value' => array_key_exists($key, $bag) ? $oldValue : null,
                'new_value' => $newValue,
                'created_at' => now(),
            ]);

            $written[$key] = $newValue;
        }

        Cache::forget(self::CACHE_KEY);
        self::applyOverrides();

        return $written;
    }

    public static function applyOverrides(): void
    {
        try {
            if (! self::settingsTableReady()) {
                self::clampQueueSafeTimeouts();

                return;
            }

            foreach (self::bag() as $key => $stored) {
                $definition = self::definitions()[$key] ?? null;

                if ($definition === null) {
                    continue;
                }

                config([$definition['config'] => self::configValue($definition['type'], $stored)]);
            }

            self::clampQueueSafeTimeouts();
        } catch (Throwable) {
            // Migrations, package discover, or DB outages must not break boot.
        }
    }

    /**
     * @return array<string, string>
     */
    public static function bag(): array
    {
        try {
            if (! self::settingsTableReady()) {
                return [];
            }

            /** @var array<string, string> $bag */
            $bag = Cache::rememberForever(self::CACHE_KEY, function (): array {
                return Setting::query()
                    ->whereIn('key', array_keys(self::definitions()))
                    ->pluck('value', 'key')
                    ->all();
            });

            return $bag;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<int>
     */
    public static function parseIntList(string $value): array
    {
        $parts = preg_split('/\s*,\s*/', trim($value)) ?: [];
        $ints = [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if (! preg_match('/^[1-9]\d*$/', $part)) {
                continue;
            }

            $ints[] = (int) $part;
        }

        return $ints;
    }

    /**
     * @param  list<int>  $values
     */
    public static function formatIntList(array $values): string
    {
        return implode(', ', array_map(static fn (int $value): string => (string) $value, $values));
    }

    /**
     * @return list<string>
     */
    public static function autoRetryKeys(): array
    {
        return [
            'auto_retry_enabled',
            'auto_retry_at',
            'auto_retry_batch_limit',
            'auto_retry_max_pending_jobs',
            'auto_retry_max_pending_deletion_jobs',
        ];
    }

    /**
     * @return list<string>
     */
    public static function webhookKeys(): array
    {
        return [
            'webhook_rotate_hours',
        ];
    }

    public static function autoRetryEnabled(): bool
    {
        return (bool) config('ldms.auto_retry_enabled', true);
    }

    public static function autoRetryAt(): string
    {
        $value = (string) config('ldms.auto_retry_at', '00:00');

        return preg_match('/^\d{2}:\d{2}$/', $value) === 1 ? $value : '00:00';
    }

    public static function autoRetryBatchLimit(): int
    {
        return max(1, min(50, (int) config('ldms.auto_retry_batch_limit', 10)));
    }

    public static function autoRetryMaxPendingJobs(): int
    {
        return max(0, (int) config('ldms.auto_retry_max_pending_jobs', 25));
    }

    public static function autoRetryMaxPendingDeletionJobs(): int
    {
        return max(0, (int) config('ldms.auto_retry_max_pending_deletion_jobs', 25));
    }

    private static function defaultStoredValue(string $key): string
    {
        $definition = self::definitions()[$key];

        return self::storedValue($definition['type'], config($definition['config']));
    }

    private static function formValue(string $type, mixed $raw): int|string
    {
        return match ($type) {
            'int_list' => self::formatIntList(is_array($raw) ? $raw : self::parseIntList((string) $raw)),
            'bool' => self::boolToInt($raw),
            'time' => self::normalizeTime((string) $raw),
            default => (int) $raw,
        };
    }

    private static function storedValue(string $type, mixed $raw): string
    {
        return match ($type) {
            'int_list' => self::formatIntList(is_array($raw) ? array_map('intval', $raw) : self::parseIntList((string) $raw)),
            'bool' => (string) self::boolToInt($raw),
            'time' => self::normalizeTime((string) $raw),
            default => (string) (int) $raw,
        };
    }

    private static function configValue(string $type, mixed $stored): mixed
    {
        return match ($type) {
            'int_list' => self::parseIntList((string) $stored),
            'bool' => self::boolToInt($stored) === 1,
            'time' => self::normalizeTime((string) $stored),
            default => (int) $stored,
        };
    }

    private static function boolToInt(mixed $raw): int
    {
        if (is_bool($raw)) {
            return $raw ? 1 : 0;
        }

        return in_array((string) $raw, ['1', 'true', 'on', 'yes'], true) ? 1 : 0;
    }

    private static function normalizeTime(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value) === 1) {
            return $value;
        }

        return '00:00';
    }

    /**
     * Keep saved distribution timeouts under the queue retry_after window.
     */
    private static function clampQueueSafeTimeouts(): void
    {
        $jobTimeout = min(600, max(1, (int) config('batch_distribution.job_timeout_seconds', 120)));
        $runBudget = min($jobTimeout, max(1, (int) config('batch_distribution.run_budget_seconds', 90)));

        config([
            'batch_distribution.job_timeout_seconds' => $jobTimeout,
            'batch_distribution.run_budget_seconds' => $runBudget,
        ]);
    }

    private static function settingsTableReady(): bool
    {
        return Schema::hasTable('settings');
    }
}

<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

class CampaignAutoRetryLastRun
{
    public const CACHE_KEY = 'campaign_auto_retry.last_run';

    public const WINDOW_PREFIX = 'campaign_auto_retry.day_finished.';

    /**
     * @param  array<string, mixed>  $summary
     */
    public static function put(array $summary): void
    {
        Cache::forever(self::CACHE_KEY, $summary);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function get(): ?array
    {
        $summary = Cache::get(self::CACHE_KEY);

        return is_array($summary) ? $summary : null;
    }

    public static function markDayFinished(?string $date = null): void
    {
        Cache::put(self::windowKey($date), true, now()->endOfDay());
    }

    public static function dayFinished(?string $date = null): bool
    {
        return Cache::get(self::windowKey($date)) === true;
    }

    public static function clearDayFinished(?string $date = null): void
    {
        Cache::forget(self::windowKey($date));
    }

    private static function windowKey(?string $date = null): string
    {
        return self::WINDOW_PREFIX.($date ?? now()->toDateString());
    }
}

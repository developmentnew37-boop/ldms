<?php

namespace App\Support;

final class WebhookDomainType
{
    public const LINK = 1;

    public const CAMPAIGN = 2;

    public const WP = 3;

    public static function resolve(mixed $value): ?int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $type = (int) $value;

            return in_array($type, [self::LINK, self::CAMPAIGN, self::WP], true) ? $type : null;
        }

        if (! is_string($value)) {
            return null;
        }

        return match (strtolower(trim($value))) {
            'batch', 'batches', 'link', 'links' => self::LINK,
            'campaign', 'campaigns' => self::CAMPAIGN,
            'wp', 'wp_site', 'wp_sites' => self::WP,
            default => null,
        };
    }

    public static function label(int $type): string
    {
        return match ($type) {
            self::LINK => 'link',
            self::CAMPAIGN => 'campaign',
            self::WP => 'wp',
            default => 'unknown',
        };
    }
}

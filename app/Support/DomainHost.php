<?php

namespace App\Support;

final class DomainHost
{
    /**
     * @var list<string>
     */
    private const BLOCKED_SUFFIXES = [
        '.local',
        '.localhost',
        '.internal',
        '.localdomain',
        '.intranet',
        '.lan',
        '.home',
        '.corp',
    ];

    public static function normalize(string $value): ?string
    {
        $host = strtolower(trim($value));
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host) ?? $host;
        $host = preg_split('/[\/?#]/', $host, 2)[0] ?? '';
        $host = rtrim($host, '.');

        if ($host === '' || str_contains($host, '@') || str_contains($host, ':')) {
            return null;
        }

        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

            if ($ascii === false) {
                return null;
            }

            $host = strtolower($ascii);
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        if (preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) !== 1) {
            return null;
        }

        if (self::isBlocked($host)) {
            return null;
        }

        return $host;
    }

    public static function statusUrl(string $host): string
    {
        return 'https://'.$host.'/api/status';
    }

    public static function hiddenLinksUrl(string $host): string
    {
        return 'https://'.$host.'/api/hidden-links';
    }

    public static function hiddenLinksByBatchIdUrl(string $host): string
    {
        return 'https://'.$host.'/api/hidden-links/by-batch-id';
    }

    public static function hiddenLinksByUrlUrl(string $host): string
    {
        return 'https://'.$host.'/api/hidden-links/by-url';
    }

    public static function hiddenLinksUpdateUrl(string $host): string
    {
        return 'https://'.$host.'/api/hidden-links/update-url';
    }

    public static function hiddenLinksToggleVisibilityUrl(string $host): string
    {
        return 'https://'.$host.'/api/hidden-links/toggle-visibility';
    }

    public static function isPublicAddress(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }

    private static function isBlocked(string $host): bool
    {
        if ($host === 'localhost') {
            return true;
        }

        foreach (self::BLOCKED_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }
}

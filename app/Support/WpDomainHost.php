<?php

namespace App\Support;

final class WpDomainHost
{
    private const PREFIX = '/wp-json/pbn-hidden-link-manager/v1';

    public static function statusUrl(string $host): string
    {
        return 'https://'.$host.self::PREFIX.'/status';
    }

    public static function hiddenLinksUrl(string $host): string
    {
        return 'https://'.$host.self::PREFIX.'/hidden-links';
    }

    public static function hiddenLinksByBatchIdUrl(string $host): string
    {
        return 'https://'.$host.self::PREFIX.'/hidden-links/by-batch-id';
    }

    public static function hiddenLinksByUrlUrl(string $host): string
    {
        return 'https://'.$host.self::PREFIX.'/hidden-links/by-url';
    }

    public static function hiddenLinksToggleInspectUrl(string $host): string
    {
        return 'https://'.$host.self::PREFIX.'/hidden-links/toggle-inspect';
    }

    public static function botsOnlyUrl(string $host): string
    {
        return 'https://'.$host.self::PREFIX.'/settings/bots-only';
    }
}

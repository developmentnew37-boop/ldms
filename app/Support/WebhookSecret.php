<?php

namespace App\Support;

use Illuminate\Support\Str;

final class WebhookSecret
{
    public static function generate(): string
    {
        return Str::random(64);
    }

    public static function hash(string $secret): string
    {
        return hash_hmac('sha256', $secret, self::key());
    }

    private static function key(): string
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            if (is_string($decoded) && $decoded !== '') {
                return $decoded;
            }
        }

        return $key;
    }
}

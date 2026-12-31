<?php

namespace App\Support;

class AutoRetryPermanentDeleteError
{
    /**
     * @var list<string>
     */
    private const MESSAGES = [
        'Invalid API key.',
        'The remote site rejected the request.',
        'The remote site rejected the request (outdated endpoint or invalid payload).',
    ];

    public static function matches(?string $error): bool
    {
        if ($error === null || $error === '') {
            return false;
        }

        foreach (self::MESSAGES as $message) {
            if ($error === $message || str_starts_with($error, $message)) {
                return true;
            }
        }

        return str_contains($error, '(HTTP 401)')
            || str_contains($error, '(HTTP 403)')
            || str_contains($error, '(HTTP 404)')
            || str_contains($error, '(HTTP 422)');
    }
}

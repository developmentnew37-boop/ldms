<?php

namespace App\Support;

use Illuminate\Http\Client\Response;

/**
 * Shared HTTP outcome rules for by-url delete, update-url, and by-batch-id wipe remotes.
 */
class ClassifyRemoteBatchLinkOutcome
{
    /**
     * @return array{type: 'success'|'permanent'|'soft'|'host_pressure', deleted_count?: int, message?: string, http_status?: int|null}
     */
    public static function fromResponse(Response $response, string $softUnconfirmedMessage): array
    {
        $status = $response->status();

        if (in_array($status, [401, 403, 404, 422], true)) {
            $message = match ($status) {
                401 => 'Invalid API key.',
                422 => 'The remote site rejected the request (outdated endpoint or invalid payload).',
                default => 'The remote site rejected the request.',
            };

            return [
                'type' => 'permanent',
                'message' => $message,
                'http_status' => $status,
            ];
        }

        if (in_array($status, [429, 503], true)) {
            return [
                'type' => 'host_pressure',
                'message' => 'The remote host is under resource pressure.',
                'http_status' => $status,
            ];
        }

        if (in_array($status, [508, 522], true) || $status >= 500 || $status === 0) {
            return [
                'type' => 'soft',
                'message' => 'The remote site returned a server error.',
                'http_status' => $status > 0 ? $status : null,
            ];
        }

        if ($status === 200 && $response->json('status') === true) {
            $payload = [
                'type' => 'success',
            ];

            if ($response->json('deleted_count') !== null) {
                $payload['deleted_count'] = (int) $response->json('deleted_count', 0);
            }

            return $payload;
        }

        return [
            'type' => 'soft',
            'message' => $softUnconfirmedMessage,
            'http_status' => $status,
        ];
    }
}

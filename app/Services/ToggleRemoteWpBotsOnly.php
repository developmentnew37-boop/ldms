<?php

namespace App\Services;

use App\Domains\HostResolver;
use App\Models\WpDomain;
use App\Support\ClassifyRemoteBatchLinkOutcome;
use App\Support\DomainHost;
use App\Support\WpDomainHost;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * POST /settings/bots-only against one WP domain.
 * Always sends an explicit bots_only boolean. GET is not a route.
 */
class ToggleRemoteWpBotsOnly
{
    public function __construct(private HostResolver $hosts) {}

    /**
     * @return array{type: 'success'|'permanent'|'soft'|'host_pressure', message?: string, http_status?: int|null, bots_only?: bool}
     */
    public function toggle(WpDomain $domain, bool $botsOnly): array
    {
        $host = DomainHost::normalize($domain->name);

        if ($host === null) {
            return [
                'type' => 'permanent',
                'message' => 'The domain host is invalid.',
                'http_status' => null,
            ];
        }

        try {
            $addresses = $this->hosts->addresses($host);
        } catch (Throwable) {
            return [
                'type' => 'soft',
                'message' => 'The domain name could not be resolved.',
                'http_status' => null,
            ];
        }

        if ($addresses === []) {
            return [
                'type' => 'soft',
                'message' => 'The domain name could not be resolved.',
                'http_status' => null,
            ];
        }

        foreach ($addresses as $address) {
            if (! DomainHost::isPublicAddress($address)) {
                return [
                    'type' => 'permanent',
                    'message' => 'The domain could not be reached.',
                    'http_status' => null,
                ];
            }
        }

        $pinnedIp = $this->publicIpv4($addresses) ?? $addresses[0];

        try {
            $response = Http::withToken($domain->api_key)
                ->acceptJson()
                ->asJson()
                ->connectTimeout((int) config('campaign_deletion.http_connect_timeout_seconds', 3))
                ->timeout((int) config('campaign_deletion.http_timeout_seconds', 15))
                ->withOptions($this->httpOptions($host, $pinnedIp))
                ->post(WpDomainHost::botsOnlyUrl($host), [
                    'bots_only' => $botsOnly,
                ]);
        } catch (ConnectionException) {
            return [
                'type' => 'soft',
                'message' => 'The connection timed out.',
                'http_status' => null,
            ];
        } catch (Throwable) {
            return [
                'type' => 'soft',
                'message' => 'The domain could not be reached.',
                'http_status' => null,
            ];
        }

        $outcome = ClassifyRemoteBatchLinkOutcome::fromResponse(
            $response,
            'The remote site did not confirm the bots-only change.',
        );

        if ($outcome['type'] === 'success' && is_bool($response->json('bots_only'))) {
            $outcome['bots_only'] = $response->json('bots_only');
        }

        return $outcome;
    }

    /**
     * @param  list<string>  $addresses
     */
    private function publicIpv4(array $addresses): ?string
    {
        foreach ($addresses as $address) {
            if (! str_contains($address, ':')) {
                return $address;
            }
        }

        return null;
    }

    /**
     * @return array{allow_redirects: bool, curl?: array<int, list<string>>}
     */
    private function httpOptions(string $host, string $ip): array
    {
        $options = [
            'allow_redirects' => false,
        ];

        if (defined('CURLOPT_RESOLVE')) {
            $target = str_contains($ip, ':') ? '['.$ip.']' : $ip;
            $options['curl'] = [
                CURLOPT_RESOLVE => [$host.':443:'.$target],
            ];
        }

        return $options;
    }
}

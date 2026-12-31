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
 * DELETE /wp-json/pbn-hidden-link-manager/v1/hidden-links/by-batch-id against a single remote site.
 * Used by DeleteWpBatchFromDomain and RemoveWpBatchDomain; outcomes via ClassifyRemoteBatchLinkOutcome.
 */
class DeleteRemoteWpBatchLinks
{
    public function __construct(private HostResolver $hosts) {}

    /**
     * @return array{type: 'success'|'permanent'|'soft'|'host_pressure', deleted_count?: int, message?: string, http_status?: int|null}
     */
    public function delete(WpDomain $domain, int $batchId): array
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
                ->connectTimeout((int) config('wp_deletion.http_connect_timeout_seconds', 3))
                ->timeout((int) config('wp_deletion.http_timeout_seconds', 15))
                ->withOptions($this->httpOptions($host, $pinnedIp))
                ->delete(WpDomainHost::hiddenLinksByBatchIdUrl($host), [
                    'batch_id' => $batchId,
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

        return ClassifyRemoteBatchLinkOutcome::fromResponse(
            $response,
            'The remote site did not confirm deletion.',
        );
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

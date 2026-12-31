<?php

namespace App\Services;

use App\Domains\HostResolver;
use App\Models\CampaignDomain;
use App\Support\ClassifyRemoteBatchLinkOutcome;
use App\Support\DomainHost;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * POST /api/hidden-links/update-url against a single remote site.
 * Used by UpdateCampaignLinkOnSite; outcomes via ClassifyRemoteBatchLinkOutcome.
 */
class UpdateRemoteCampaignLinkUrl
{
    public function __construct(private HostResolver $hosts) {}

    /**
     * @return array{type: 'success'|'permanent'|'soft'|'host_pressure', message?: string, http_status?: int|null}
     */
    public function update(CampaignDomain $domain, int $campaignId, string $fromUrl, string $toUrl): array
    {
        $fromUrl = trim($fromUrl);
        $toUrl = trim($toUrl);

        if ($fromUrl === '' || $toUrl === '') {
            return [
                'type' => 'permanent',
                'message' => 'Both the current and updated URLs are required.',
                'http_status' => null,
            ];
        }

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
                ->post(DomainHost::hiddenLinksUpdateUrl($host), [
                    'url' => $fromUrl,
                    'batch_id' => $campaignId,
                    'updated_url' => $toUrl,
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
            'The remote site did not confirm the URL update.',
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

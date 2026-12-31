<?php

namespace App\Services;

use App\Domains\HostResolver;
use App\Models\CampaignDomain;
use App\Support\CoalesceCampaignDomainConnectionUpdates;
use App\Support\DomainHost;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Synchronous status probe used by auto-retry. Skips domains already checking.
 */
class ProbeCampaignDomainStatus
{
    public const STATE_CONNECTED = 'connected';

    public const STATE_DOWN = 'down';

    public const STATE_CHECKING = 'checking';

    /**
     * @param  list<int>  $domainIds
     * @return array<int, string>
     */
    public function probe(array $domainIds): array
    {
        $domainIds = array_values(array_unique(array_filter(
            array_map('intval', $domainIds),
            static fn (int $id): bool => $id > 0,
        )));

        $results = [];
        $pending = [];

        foreach (CampaignDomain::query()->whereIn('id', $domainIds)->get() as $domain) {
            $id = (int) $domain->id;

            if ($domain->connection_status === CampaignDomain::CONNECTION_CHECKING) {
                $results[$id] = self::STATE_CHECKING;

                continue;
            }

            $pending[$id] = $domain;
        }

        $attempt = 1;
        $delays = [1, 2];

        while ($pending !== [] && $attempt <= 3) {
            $retry = [];

            foreach (array_chunk($pending, 10, true) as $chunk) {
                $round = $this->probeChunk($chunk);

                foreach ($round as $id => $outcome) {
                    if ($outcome['retry'] && $attempt < 3) {
                        $retry[$id] = $pending[$id];

                        continue;
                    }

                    $results[$id] = $outcome['connected'] ? self::STATE_CONNECTED : self::STATE_DOWN;
                    $this->persist($pending[$id], $outcome);
                }
            }

            $pending = $retry;
            $attempt++;

            if ($pending !== []) {
                Sleep::sleep($delays[$attempt - 2] ?? 2);

                foreach ($pending as $id => $domain) {
                    $pending[$id] = $domain->fresh() ?? $domain;
                }
            }
        }

        foreach ($domainIds as $id) {
            $results[$id] ??= self::STATE_DOWN;
        }

        return $results;
    }

    /**
     * @param  array<int, Domain>  $chunk
     * @return array<int, array{connected: bool, retry: bool, error: int|null, message: string|null}>
     */
    private function probeChunk(array $chunk): array
    {
        $hosts = app(HostResolver::class);
        $ready = [];
        $outcomes = [];

        foreach ($chunk as $id => $domain) {
            $prepared = $this->prepare($domain, $hosts);

            if ($prepared === null) {
                $outcomes[$id] = [
                    'connected' => false,
                    'retry' => false,
                    'error' => null,
                    'message' => 'The domain could not be reached.',
                ];

                continue;
            }

            $ready[$id] = $prepared;
        }

        if ($ready === []) {
            return $outcomes;
        }

        $responses = Http::pool(function (Pool $pool) use ($ready): void {
            foreach ($ready as $id => $meta) {
                $pool->as((string) $id)
                    ->withToken($meta['token'])
                    ->acceptJson()
                    ->timeout(10)
                    ->withOptions($meta['options'])
                    ->get($meta['url']);
            }
        });

        foreach ($ready as $id => $meta) {
            $outcomes[$id] = $this->interpret($responses[(string) $id] ?? null);
        }

        return $outcomes;
    }

    /**
     * @return array{token: string, url: string, options: array<string, mixed>}|null
     */
    private function prepare(CampaignDomain $domain, HostResolver $hosts): ?array
    {
        $host = DomainHost::normalize($domain->name);

        if ($host === null) {
            return null;
        }

        try {
            $addresses = $hosts->addresses($host);
        } catch (Throwable) {
            return null;
        }

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (! DomainHost::isPublicAddress($address)) {
                return null;
            }
        }

        $pinned = $this->publicIpv4($addresses) ?? $addresses[0];

        return [
            'token' => (string) $domain->api_key,
            'url' => DomainHost::statusUrl($host),
            'options' => $this->httpOptions($host, $pinned),
        ];
    }

    /**
     * @return array{connected: bool, retry: bool, error: int|null, message: string|null}
     */
    private function interpret(mixed $response): array
    {
        if ($response instanceof Throwable || ! $response instanceof Response) {
            return [
                'connected' => false,
                'retry' => true,
                'error' => null,
                'message' => 'The domain could not be reached.',
            ];
        }

        $status = $response->status();

        if ($status === 200 && $response->json('status') === true) {
            return [
                'connected' => true,
                'retry' => false,
                'error' => null,
                'message' => null,
            ];
        }

        if ($status === 401) {
            return [
                'connected' => false,
                'retry' => false,
                'error' => 401,
                'message' => 'Invalid API key.',
            ];
        }

        if ($status >= 500) {
            return [
                'connected' => false,
                'retry' => true,
                'error' => $status,
                'message' => 'The domain could not be reached.',
            ];
        }

        if ($status === 200) {
            return [
                'connected' => false,
                'retry' => false,
                'error' => 200,
                'message' => 'The domain did not confirm the connection.',
            ];
        }

        return [
            'connected' => false,
            'retry' => false,
            'error' => $status > 0 ? $status : null,
            'message' => 'The domain could not be reached.',
        ];
    }

    /**
     * @param  array{connected: bool, retry: bool, error: int|null, message: string|null}  $outcome
     */
    private function persist(CampaignDomain $domain, array $outcome): void
    {
        $domain->refresh();

        if ($domain->connection_status === CampaignDomain::CONNECTION_CHECKING) {
            return;
        }

        $fingerprint = hash('sha256', $domain->name.'|'.$domain->api_key);
        $current = CampaignDomain::query()->find($domain->id);

        if ($current === null) {
            return;
        }

        if ((int) $current->check_generation !== (int) $domain->check_generation) {
            return;
        }

        if (hash('sha256', $current->name.'|'.$current->api_key) !== $fingerprint) {
            return;
        }

        $current->forceFill([
            'last_error' => $outcome['error'],
            'last_health_error' => $outcome['message'],
            'last_checked_at' => now(),
            'check_attempts' => max(1, (int) $current->check_attempts),
            'next_attempt_at' => null,
            'check_started_at' => null,
            'consecutive_failures' => $outcome['connected'] ? 0 : $current->consecutive_failures + 1,
            'cooldown_until' => null,
        ])->refreshConnectionStatus()->save();

        app(CoalesceCampaignDomainConnectionUpdates::class)->push($current);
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

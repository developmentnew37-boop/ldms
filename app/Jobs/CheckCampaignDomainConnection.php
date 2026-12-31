<?php

namespace App\Jobs;

use App\Domains\HostResolver;
use App\Models\CampaignDomain;
use App\Support\CoalesceCampaignDomainConnectionUpdates;
use App\Support\DomainHost;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class CheckCampaignDomainConnection implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 20;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 600, 900];

    public function __construct(public int $domainId, public int $checkGeneration)
    {
        $this->onQueue('campaign-connections');
    }

    public function handle(HostResolver $hosts, CoalesceCampaignDomainConnectionUpdates $coalesce): void
    {
        $domain = CampaignDomain::query()->find($this->domainId);

        if ($domain === null || ! $this->matchesGeneration($domain)) {
            return;
        }

        $host = DomainHost::normalize($domain->name);
        $fingerprint = $this->fingerprint($domain);

        if (! $this->markStarted($domain, $fingerprint, $coalesce)) {
            return;
        }

        if ($host === null) {
            $this->finish($domain, $fingerprint, null, 'The domain could not be reached.', $coalesce);

            return;
        }

        try {
            $addresses = $hosts->addresses($host);
        } catch (Throwable) {
            $this->retryOrFinish($domain, $fingerprint, null, 'The domain name could not be resolved.', $coalesce);

            return;
        }

        if ($addresses === []) {
            $this->retryOrFinish($domain, $fingerprint, null, 'The domain name could not be resolved.', $coalesce);

            return;
        }

        foreach ($addresses as $address) {
            if (! DomainHost::isPublicAddress($address)) {
                $this->finish($domain, $fingerprint, null, 'The domain could not be reached.', $coalesce);

                return;
            }
        }

        $pinned = $this->publicIpv4($addresses) ?? $addresses[0];

        try {
            $response = Http::withToken($domain->api_key)
                ->acceptJson()
                ->timeout(10)
                ->withOptions($this->httpOptions($host, $pinned))
                ->get(DomainHost::statusUrl($host));
        } catch (ConnectionException) {
            $this->retryOrFinish($domain, $fingerprint, null, 'The connection timed out.', $coalesce);

            return;
        } catch (Throwable) {
            $this->retryOrFinish($domain, $fingerprint, null, 'The domain could not be reached.', $coalesce);

            return;
        }

        $status = $response->status();

        if ($status === 200 && $response->json('status') === true) {
            $this->finish($domain, $fingerprint, null, null, $coalesce);

            return;
        }

        if ($status === 401) {
            $this->finish($domain, $fingerprint, 401, 'Invalid API key.', $coalesce);

            return;
        }

        if ($status >= 500) {
            $this->retryOrFinish($domain, $fingerprint, $status, 'The domain could not be reached.', $coalesce);

            return;
        }

        if ($status === 200) {
            $this->finish($domain, $fingerprint, 200, 'The domain did not confirm the connection.', $coalesce);

            return;
        }

        $this->finish($domain, $fingerprint, $status > 0 ? $status : null, 'The domain could not be reached.', $coalesce);
    }

    public function failed(?Throwable $exception): void
    {
        $domain = CampaignDomain::query()->find($this->domainId);

        if ($domain === null || ! $this->matchesGeneration($domain) || $domain->last_checked_at !== null) {
            return;
        }

        $error = $domain->last_error !== null && $domain->last_error > 0 ? $domain->last_error : null;

        $domain->forceFill([
            'last_error' => $error,
            'last_health_error' => $domain->last_health_error ?: 'The domain could not be reached.',
            'last_checked_at' => now(),
            'check_attempts' => max((int) $domain->check_attempts, $this->tries),
            'next_attempt_at' => null,
            'check_started_at' => null,
            'consecutive_failures' => $domain->consecutive_failures + 1,
            'cooldown_until' => null,
        ])->refreshConnectionStatus()->save();

        app(CoalesceCampaignDomainConnectionUpdates::class)->push($domain);
    }

    private function matchesGeneration(CampaignDomain $domain): bool
    {
        return (int) $domain->check_generation === $this->checkGeneration;
    }

    private function markStarted(CampaignDomain $domain, string $fingerprint, CoalesceCampaignDomainConnectionUpdates $coalesce): bool
    {
        $domain->refresh();

        if (! $this->matchesGeneration($domain) || $this->fingerprint($domain) !== $fingerprint) {
            return false;
        }

        $domain->forceFill([
            'check_attempts' => $this->attempts(),
            'check_started_at' => now(),
            'next_attempt_at' => null,
            'connection_status' => CampaignDomain::CONNECTION_CHECKING,
        ])->save();

        $coalesce->push($domain);

        return true;
    }

    private function retryOrFinish(
        CampaignDomain $domain,
        string $fingerprint,
        ?int $error,
        string $message,
        CoalesceCampaignDomainConnectionUpdates $coalesce,
    ): void {
        if ($this->attempts() >= $this->tries) {
            $this->finish($domain, $fingerprint, $error, $message, $coalesce);

            return;
        }

        $domain->refresh();

        if (! $this->matchesGeneration($domain) || $this->fingerprint($domain) !== $fingerprint) {
            return;
        }

        $index = $this->attempts() - 1;

        $domain->forceFill([
            'last_error' => $error,
            'last_health_error' => $message,
            'last_checked_at' => null,
            'check_attempts' => $this->attempts(),
            'check_started_at' => null,
            'next_attempt_at' => now()->addSeconds($this->backoff[$index] ?? 900),
        ])->refreshConnectionStatus()->save();

        $coalesce->push($domain);

        throw new RuntimeException($message);
    }

    private function fingerprint(CampaignDomain $domain): string
    {
        return hash('sha256', $domain->name.'|'.$domain->api_key);
    }

    private function finish(
        CampaignDomain $domain,
        string $fingerprint,
        ?int $error,
        ?string $message,
        CoalesceCampaignDomainConnectionUpdates $coalesce,
    ): void {
        $domain->refresh();

        if (! $this->matchesGeneration($domain) || $this->fingerprint($domain) !== $fingerprint) {
            return;
        }

        $domain->forceFill([
            'last_error' => $error,
            'last_health_error' => $message,
            'last_checked_at' => now(),
            'check_attempts' => $this->attempts(),
            'next_attempt_at' => null,
            'check_started_at' => null,
            'consecutive_failures' => $error === null && $message === null ? 0 : $domain->consecutive_failures + 1,
            'cooldown_until' => null,
        ])->refreshConnectionStatus()->save();

        $coalesce->push($domain);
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

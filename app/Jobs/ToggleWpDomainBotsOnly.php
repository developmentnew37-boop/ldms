<?php

namespace App\Jobs;

use App\Models\WpDomain;
use App\Services\ToggleRemoteWpBotsOnly;
use App\Support\CoalesceWpDomainConnectionUpdates;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

class ToggleWpDomainBotsOnly implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 20;

    public int $uniqueFor = 120;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 120, 300, 600];

    public function __construct(public int $domainId, public bool $botsOnly)
    {
        $this->onQueue('wp-connections');
    }

    public function uniqueId(): string
    {
        return 'wp-bots-only:'.$this->domainId.':'.($this->botsOnly ? '1' : '0');
    }

    public function handle(
        ToggleRemoteWpBotsOnly $toggle,
        CoalesceWpDomainConnectionUpdates $coalesce,
    ): void {
        $domain = WpDomain::query()->find($this->domainId);

        if ($domain === null) {
            return;
        }

        $outcome = $toggle->toggle($domain, $this->botsOnly);
        $type = $outcome['type'];

        if ($type === 'success') {
            $saved = array_key_exists('bots_only', $outcome) && is_bool($outcome['bots_only'])
                ? $outcome['bots_only']
                : $this->botsOnly;

            $domain->forceFill([
                'bots_only' => $saved,
                'bots_only_error' => null,
                'bots_only_checked_at' => now(),
            ])->save();
            $coalesce->push($domain);

            return;
        }

        $message = (string) ($outcome['message'] ?? 'The remote site did not confirm the bots-only change.');

        if (in_array($type, ['soft', 'host_pressure'], true) && $this->attempts() < $this->tries) {
            $domain->forceFill([
                'bots_only_error' => $message,
                'bots_only_checked_at' => now(),
            ])->save();
            $coalesce->push($domain);

            throw new RuntimeException($message);
        }

        $domain->forceFill([
            'bots_only_error' => $message,
            'bots_only_checked_at' => now(),
        ])->save();
        $coalesce->push($domain);
    }

    public function failed(?Throwable $exception): void
    {
        $domain = WpDomain::query()->find($this->domainId);

        if ($domain === null) {
            return;
        }

        $domain->forceFill([
            'bots_only_error' => $domain->bots_only_error ?: 'The domain could not be reached.',
            'bots_only_checked_at' => now(),
        ])->save();

        app(CoalesceWpDomainConnectionUpdates::class)->push($domain);
    }
}

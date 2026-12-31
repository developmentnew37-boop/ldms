<?php

namespace App\Jobs;

use App\Models\WpDomain;
use App\Services\ToggleRemoteWpInspect;
use App\Support\CoalesceWpDomainConnectionUpdates;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

class ToggleWpDomainInspect implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 20;

    public int $uniqueFor = 120;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 120, 300, 600];

    public function __construct(public int $domainId, public bool $blockInspect)
    {
        $this->onQueue('wp-connections');
    }

    public function uniqueId(): string
    {
        return 'wp-inspect:'.$this->domainId.':'.($this->blockInspect ? '1' : '0');
    }

    public function handle(
        ToggleRemoteWpInspect $toggle,
        CoalesceWpDomainConnectionUpdates $coalesce,
    ): void {
        $domain = WpDomain::query()->find($this->domainId);

        if ($domain === null) {
            return;
        }

        $outcome = $toggle->toggle($domain, $this->blockInspect);
        $type = $outcome['type'];

        if ($type === 'success') {
            $domain->forceFill([
                'block_inspect' => $this->blockInspect,
                'inspect_error' => null,
                'inspect_checked_at' => now(),
            ])->save();
            $coalesce->push($domain);

            return;
        }

        $message = (string) ($outcome['message'] ?? 'The remote site did not confirm the inspect change.');

        if (in_array($type, ['soft', 'host_pressure'], true) && $this->attempts() < $this->tries) {
            $domain->forceFill([
                'inspect_error' => $message,
                'inspect_checked_at' => now(),
            ])->save();
            $coalesce->push($domain);

            throw new RuntimeException($message);
        }

        $domain->forceFill([
            'inspect_error' => $message,
            'inspect_checked_at' => now(),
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
            'inspect_error' => $domain->inspect_error ?: 'The domain could not be reached.',
            'inspect_checked_at' => now(),
        ])->save();

        app(CoalesceWpDomainConnectionUpdates::class)->push($domain);
    }
}

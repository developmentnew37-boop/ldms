<?php

namespace App\Jobs;

use App\Models\CampaignDomain;
use App\Services\ToggleRemoteCampaignHiddenLinks;
use App\Support\CoalesceCampaignDomainConnectionUpdates;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

class ToggleCampaignDomainVisibility implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 20;

    public int $uniqueFor = 120;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 120, 300, 600];

    public function __construct(public int $domainId, public bool $showHiddenLinks)
    {
        $this->onQueue('campaign-connections');
    }

    public function uniqueId(): string
    {
        return 'campaign-visibility:'.$this->domainId.':'.($this->showHiddenLinks ? '1' : '0');
    }

    public function handle(
        ToggleRemoteCampaignHiddenLinks $toggle,
        CoalesceCampaignDomainConnectionUpdates $coalesce,
    ): void {
        $domain = CampaignDomain::query()->find($this->domainId);

        if ($domain === null) {
            return;
        }

        $outcome = $toggle->toggle($domain, $this->showHiddenLinks);
        $type = $outcome['type'];

        if ($type === 'success') {
            $domain->forceFill([
                'show_hidden_links' => $this->showHiddenLinks,
                'visibility_error' => null,
                'visibility_checked_at' => now(),
            ])->save();
            $coalesce->push($domain);

            return;
        }

        $message = (string) ($outcome['message'] ?? 'The remote site did not confirm the visibility change.');

        if (in_array($type, ['soft', 'host_pressure'], true) && $this->attempts() < $this->tries) {
            $domain->forceFill([
                'visibility_error' => $message,
                'visibility_checked_at' => now(),
            ])->save();
            $coalesce->push($domain);

            throw new RuntimeException($message);
        }

        $domain->forceFill([
            'visibility_error' => $message,
            'visibility_checked_at' => now(),
        ])->save();
        $coalesce->push($domain);
    }

    public function failed(?Throwable $exception): void
    {
        $domain = CampaignDomain::query()->find($this->domainId);

        if ($domain === null) {
            return;
        }

        $domain->forceFill([
            'visibility_error' => $domain->visibility_error ?: 'The domain could not be reached.',
            'visibility_checked_at' => now(),
        ])->save();

        app(CoalesceCampaignDomainConnectionUpdates::class)->push($domain);
    }
}

<?php

namespace App\Jobs;

use App\Services\RetryPartialCampaignWork;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class AutoRetryPartialCampaigns implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 180;

    public function __construct(public bool $manual = false)
    {
        $this->onQueue('campaign-default');
    }

    public function uniqueId(): string
    {
        return 'campaign-auto-retry-partial';
    }

    public function handle(RetryPartialCampaignWork $retryPartialBatchWork): void
    {
        Cache::put('campaign_auto_retry.running', true, 180);

        try {
            $retryPartialBatchWork->handle($this->manual);
        } finally {
            Cache::forget('campaign_auto_retry.running');
        }
    }
}

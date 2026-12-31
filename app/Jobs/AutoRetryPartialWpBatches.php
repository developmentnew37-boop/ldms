<?php

namespace App\Jobs;

use App\Services\RetryPartialWpBatchWork;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class AutoRetryPartialWpBatches implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 180;

    public function __construct(public bool $manual = false)
    {
        $this->onQueue('wp-default');
    }

    public function uniqueId(): string
    {
        return 'wp-auto-retry-partial';
    }

    public function handle(RetryPartialWpBatchWork $retryPartialBatchWork): void
    {
        Cache::put('wp_auto_retry.running', true, 180);

        try {
            $retryPartialBatchWork->handle($this->manual);
        } finally {
            Cache::forget('wp_auto_retry.running');
        }
    }
}

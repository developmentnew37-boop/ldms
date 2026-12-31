<?php

namespace App\Jobs;

use App\Services\RetryPartialBatchWork;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class AutoRetryPartialBatches implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 180;

    public function __construct(public bool $manual = false)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return 'auto-retry-partial';
    }

    public function handle(RetryPartialBatchWork $retryPartialBatchWork): void
    {
        Cache::put('auto_retry.running', true, 180);

        try {
            $retryPartialBatchWork->handle($this->manual);
        } finally {
            Cache::forget('auto_retry.running');
        }
    }
}

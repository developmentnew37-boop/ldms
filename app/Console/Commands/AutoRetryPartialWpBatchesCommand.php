<?php

namespace App\Console\Commands;

use App\Jobs\AutoRetryPartialWpBatches;
use App\Services\RetryPartialWpBatchWork;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('wp-batches:auto-retry-partial')]
#[Description('Dispatch scheduled auto-retry for settled failed distribution and delete waves')]
class AutoRetryPartialWpBatchesCommand extends Command
{
    public function handle(RetryPartialWpBatchWork $retryPartialBatchWork): int
    {
        if (! $retryPartialBatchWork->scheduledDue()) {
            $this->info('Auto-retry is not due.');

            return self::SUCCESS;
        }

        AutoRetryPartialWpBatches::dispatch(false);
        $this->info('Auto-retry dispatched.');

        return self::SUCCESS;
    }
}

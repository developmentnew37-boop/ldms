<?php

namespace App\Console\Commands;

use App\Jobs\AutoRetryPartialBatches;
use App\Services\RetryPartialBatchWork;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('batches:auto-retry-partial')]
#[Description('Dispatch scheduled auto-retry for settled failed distribution and delete waves')]
class AutoRetryPartialBatchesCommand extends Command
{
    public function handle(RetryPartialBatchWork $retryPartialBatchWork): int
    {
        if (! $retryPartialBatchWork->scheduledDue()) {
            $this->info('Auto-retry is not due.');

            return self::SUCCESS;
        }

        AutoRetryPartialBatches::dispatch(false);
        $this->info('Auto-retry dispatched.');

        return self::SUCCESS;
    }
}

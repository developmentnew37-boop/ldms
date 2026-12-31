<?php

namespace App\Console\Commands;

use App\Jobs\AutoRetryPartialCampaigns;
use App\Services\RetryPartialCampaignWork;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('campaigns:auto-retry-partial')]
#[Description('Dispatch scheduled auto-retry for settled failed distribution and delete waves')]
class AutoRetryPartialCampaignsCommand extends Command
{
    public function handle(RetryPartialCampaignWork $retryPartialBatchWork): int
    {
        if (! $retryPartialBatchWork->scheduledDue()) {
            $this->info('Auto-retry is not due.');

            return self::SUCCESS;
        }

        AutoRetryPartialCampaigns::dispatch(false);
        $this->info('Auto-retry dispatched.');

        return self::SUCCESS;
    }
}

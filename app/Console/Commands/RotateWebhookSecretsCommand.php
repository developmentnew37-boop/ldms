<?php

namespace App\Console\Commands;

use App\Services\UserWebhookService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('webhooks:rotate-secrets')]
#[Description('Rotate webhook secrets that are older than the configured interval')]
class RotateWebhookSecretsCommand extends Command
{
    public function handle(UserWebhookService $webhooks): int
    {
        $rotated = $webhooks->rotateDue();
        $this->info('Rotated '.$rotated.' webhook secret'.($rotated === 1 ? '' : 's').'.');

        return self::SUCCESS;
    }
}

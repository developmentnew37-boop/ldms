<?php

namespace App\Observers;

use App\Models\User;
use App\Services\UserWebhookService;

class UserObserver
{
    public function created(User $user): void
    {
        app(UserWebhookService::class)->ensureFor($user);
    }
}

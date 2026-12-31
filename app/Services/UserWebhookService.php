<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserWebhook;
use App\Support\WebhookSecret;
use Illuminate\Support\Facades\DB;

class UserWebhookService
{
    public function ensureFor(User $user): UserWebhook
    {
        $existing = UserWebhook::query()->where('user_id', $user->id)->first();

        if ($existing instanceof UserWebhook) {
            return $existing;
        }

        $secret = WebhookSecret::generate();

        return UserWebhook::query()->create([
            'user_id' => $user->id,
            'secret' => $secret,
            'secret_hash' => WebhookSecret::hash($secret),
            'rotated_at' => now(),
        ]);
    }

    public function rotate(UserWebhook $webhook): UserWebhook
    {
        return DB::transaction(function () use ($webhook): UserWebhook {
            $locked = UserWebhook::query()->whereKey($webhook->id)->lockForUpdate()->firstOrFail();
            $secret = WebhookSecret::generate();

            $locked->forceFill([
                'previous_secret' => $locked->secret,
                'previous_secret_hash' => $locked->secret_hash,
                'previous_valid_until' => now()->addHour(),
                'secret' => $secret,
                'secret_hash' => WebhookSecret::hash($secret),
                'rotated_at' => now(),
            ])->save();

            return $locked->refresh();
        });
    }

    public function findByPresentedSecret(string $secret): ?UserWebhook
    {
        if ($secret === '') {
            return null;
        }

        $hash = WebhookSecret::hash($secret);
        $current = UserWebhook::query()->where('secret_hash', $hash)->first();

        if ($current instanceof UserWebhook && hash_equals($current->secret_hash, $hash)) {
            return $current;
        }

        $previous = UserWebhook::query()
            ->where('previous_secret_hash', $hash)
            ->where('previous_valid_until', '>', now())
            ->first();

        if (
            $previous instanceof UserWebhook
            && is_string($previous->previous_secret_hash)
            && hash_equals($previous->previous_secret_hash, $hash)
        ) {
            return $previous;
        }

        return null;
    }

    public function rotateDue(): int
    {
        $hours = max(1, (int) config('ldms.webhook_rotate_hours', 24));
        $cutoff = now()->subHours($hours);
        $rotated = 0;

        UserWebhook::query()
            ->where('rotated_at', '<=', $cutoff)
            ->orderBy('id')
            ->each(function (UserWebhook $webhook) use (&$rotated): void {
                $this->rotate($webhook);
                $rotated++;
            });

        return $rotated;
    }
}

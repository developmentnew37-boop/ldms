<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserWebhook;
use App\Support\WebhookSecret;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserWebhook>
 */
class UserWebhookFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $secret = WebhookSecret::generate();

        return [
            'user_id' => User::withoutEvents(fn (): User => User::factory()->create()),
            'secret' => $secret,
            'secret_hash' => WebhookSecret::hash($secret),
            'previous_secret' => null,
            'previous_secret_hash' => null,
            'rotated_at' => now(),
            'previous_valid_until' => null,
        ];
    }
}

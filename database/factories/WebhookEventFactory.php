<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WebhookEvent>
 */
class WebhookEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'action' => 'created',
            'hostname' => 'example.test',
            'domain_type' => 'wp',
            'http_status' => 201,
            'message' => 'Domain created.',
        ];
    }
}

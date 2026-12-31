<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WpBatch;
use App\Models\WpLink;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WpLink>
 */
class WpLinkFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'keyword' => fake()->words(2, true),
            'link' => 'https://example.test/'.fake()->unique()->slug(),
            'nofollow' => false,
            'wp_batch_id' => WpBatch::factory(),
            'user_id' => User::factory(),
            'chunk_id' => 1,
            'extra_data' => null,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\Batch;
use App\Models\Link;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Link>
 */
class LinkFactory extends Factory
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
            'batch_id' => Batch::factory(),
            'user_id' => User::factory(),
            'chunk_id' => 1,
            'extra_data' => null,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WpBatch;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WpBatch>
 */
class WpBatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->words(3, true);

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => fake()->optional()->sentence(),
            'chunksize' => 100,
            'total_links' => 1,
            'total_domains' => 1,
            'processed_count' => 0,
            'success_count' => 0,
            'failed_count' => 0,
            'started_at' => null,
            'completed_at' => null,
            'paused_at' => null,
            'user_id' => User::factory(),
        ];
    }
}

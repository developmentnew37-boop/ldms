<?php

namespace Database\Factories;

use App\Models\Campaign;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Campaign>
 */
class CampaignFactory extends Factory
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
            'links_per_site' => 1,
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

<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WpDomain>
 */
class WpDomainFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = 'wp-'.fake()->unique()->numerify('####').'.test';

        return [
            'name' => $name,
            'api_url' => 'https://'.$name.'/wp-json/pbn-hidden-link-manager/v1/status',
            'api_key' => 'test-key-'.fake()->unique()->numerify('####'),
            'wp_category_id' => WpCategory::factory(),
            'wp_group_id' => WpGroup::factory(),
            'notes' => fake()->optional()->sentence(),
            'connection_status' => WpDomain::CONNECTION_CHECKING,
            'user_id' => User::factory(),
        ];
    }
}

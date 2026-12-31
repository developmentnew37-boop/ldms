<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Support\DomainHost;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Domain>
 */
class DomainFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = 'example-'.fake()->unique()->numerify('####').'.test';

        return [
            'name' => $name,
            'api_url' => DomainHost::statusUrl($name),
            'api_key' => 'test-key-'.fake()->unique()->numerify('####'),
            'category_id' => Category::factory(),
            'group_id' => Group::factory(),
            'notes' => fake()->optional()->sentence(),
            'connection_status' => Domain::CONNECTION_CHECKING,
            'user_id' => User::factory(),
        ];
    }
}

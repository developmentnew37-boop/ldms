<?php

namespace Database\Factories;

use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\User;
use App\Support\DomainHost;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CampaignDomain>
 */
class CampaignDomainFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = 'campaign-'.fake()->unique()->numerify('####').'.test';

        return [
            'name' => $name,
            'api_url' => DomainHost::statusUrl($name),
            'api_key' => 'test-key-'.fake()->unique()->numerify('####'),
            'campaign_category_id' => CampaignCategory::factory(),
            'campaign_group_id' => CampaignGroup::factory(),
            'notes' => fake()->optional()->sentence(),
            'connection_status' => CampaignDomain::CONNECTION_CHECKING,
            'user_id' => User::factory(),
        ];
    }
}

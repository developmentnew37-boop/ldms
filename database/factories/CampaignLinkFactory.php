<?php

namespace Database\Factories;

use App\Models\Campaign;
use App\Models\CampaignLink;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CampaignLink>
 */
class CampaignLinkFactory extends Factory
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
            'campaign_id' => Campaign::factory(),
            'user_id' => User::factory(),
            'extra_data' => null,
            'assigned_sites' => [],
        ];
    }
}

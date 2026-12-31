<?php

namespace Database\Factories;

use App\Models\Campaign;
use App\Models\CampaignDomain;
use App\Models\CampaignSite;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CampaignSite>
 */
class CampaignSiteFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'campaign_id' => Campaign::factory(),
            'campaign_domain_id' => CampaignDomain::factory(),
            'user_id' => User::factory(),
            'total_chunks' => 1,
            'completed_chunks' => 0,
            'failed_chunks' => 0,
            'total_links' => 1,
            'completed_links' => 0,
            'failed_links' => 0,
            'failed_links_chunks_data' => null,
            'chunk_results' => null,
            'attempts' => 0,
            'last_error' => null,
            'next_attempt_at' => null,
            'completed_at' => null,
        ];
    }
}

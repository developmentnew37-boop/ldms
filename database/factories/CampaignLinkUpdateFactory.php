<?php

namespace Database\Factories;

use App\Models\Campaign;
use App\Models\CampaignDomain;
use App\Models\CampaignLink;
use App\Models\CampaignLinkUpdate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CampaignLinkUpdate>
 */
class CampaignLinkUpdateFactory extends Factory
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
            'campaign_link_id' => CampaignLink::factory(),
            'campaign_domain_id' => CampaignDomain::factory(),
            'from_url' => 'https://example.test/from',
            'to_url' => 'https://example.test/to',
            'status' => 'pending',
            'attempts' => 0,
            'last_error' => null,
            'next_attempt_at' => null,
        ];
    }
}

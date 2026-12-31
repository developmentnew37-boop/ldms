<?php

namespace Database\Factories;

use App\Models\WpBatch;
use App\Models\WpBatchLinkRemoval;
use App\Models\WpDomain;
use App\Models\WpLink;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WpBatchLinkRemoval>
 */
class WpBatchLinkRemovalFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'wp_batch_id' => WpBatch::factory(),
            'wp_link_id' => WpLink::factory(),
            'wp_domain_id' => WpDomain::factory(),
            'status' => 'pending',
            'attempts' => 0,
            'last_error' => null,
            'next_attempt_at' => null,
        ];
    }
}

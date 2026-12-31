<?php

namespace Database\Factories;

use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BatchDomain>
 */
class BatchDomainFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'batch_id' => Batch::factory(),
            'domain_id' => Domain::factory(),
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

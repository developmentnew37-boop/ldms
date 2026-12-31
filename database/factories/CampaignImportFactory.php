<?php

namespace Database\Factories;

use App\Models\CampaignImport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CampaignImport>
 */
class CampaignImportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'filename' => 'campaign-domains-'.fake()->unique()->numerify('####').'.xlsx',
            'stored_path' => null,
            'total_rows' => 0,
            'rows_imported' => 0,
            'rows_skipped' => 0,
            'status' => CampaignImport::STATUS_IMPORTING,
            'user_id' => User::factory(),
        ];
    }
}

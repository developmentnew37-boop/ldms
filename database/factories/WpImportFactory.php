<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WpImport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WpImport>
 */
class WpImportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'filename' => 'wp-domains-'.fake()->unique()->numerify('####').'.xlsx',
            'stored_path' => null,
            'total_rows' => 0,
            'rows_imported' => 0,
            'rows_skipped' => 0,
            'status' => WpImport::STATUS_IMPORTING,
            'user_id' => User::factory(),
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\Import;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Import>
 */
class ImportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'filename' => 'domains-'.fake()->unique()->numerify('####').'.xlsx',
            'stored_path' => null,
            'total_rows' => 0,
            'rows_imported' => 0,
            'rows_skipped' => 0,
            'status' => Import::STATUS_IMPORTING,
            'user_id' => User::factory(),
        ];
    }
}

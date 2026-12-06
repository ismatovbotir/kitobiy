<?php

namespace Database\Factories;

use App\Models\BookIntake;
use App\Models\BookIntakeReading;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BookIntakeReading>
 */
class BookIntakeReadingFactory extends Factory
{
    /**
     * Define the model's default state: one successful read of three photos.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'book_intake_id' => BookIntake::factory(),
            'model' => 'claude-haiku-5-5',
            'input_tokens' => fake()->numberBetween(4_000, 9_000),
            'output_tokens' => fake()->numberBetween(500, 2_000),
            'cache_read_tokens' => 0,
            'cost_micros' => fake()->numberBetween(1_000, 5_000),
            'duration_ms' => fake()->numberBetween(5_000, 40_000),
            'stop_reason' => 'end_turn',
            'error' => null,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\Edition;
use App\Models\EditionContent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EditionContent>
 */
class EditionContentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'edition_id' => Edition::factory(),
            'position' => 0,
            'section' => null,
            'title' => rtrim(fake()->sentence(fake()->numberBetween(1, 4)), '.'),
            'page' => (string) fake()->numberBetween(3, 600),
        ];
    }
}

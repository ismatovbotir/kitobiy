<?php

namespace Database\Factories;

use App\Enums\IsbnType;
use App\Models\Edition;
use App\Models\EditionIsbn;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EditionIsbn>
 */
class EditionIsbnFactory extends Factory
{
    /**
     * Define the model's default state: an extra ISBN of a set the book belongs to.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'edition_id' => Edition::factory()->withoutIsbn(),
            'isbn' => fake()->unique()->isbn13(),
            'type' => IsbnType::Set,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Enums\CorrectionStatus;
use App\Models\Edition;
use App\Models\EditionCorrection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EditionCorrection>
 */
class EditionCorrectionFactory extends Factory
{
    /**
     * Define the model's default state: a different year read from someone's photos.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'edition_id' => Edition::factory(),
            'book_intake_id' => null,
            'user_id' => User::factory(),
            'field' => 'published_year',
            'current_value' => '2018',
            'suggested_value' => '2019',
            'status' => CorrectionStatus::Pending,
        ];
    }
}

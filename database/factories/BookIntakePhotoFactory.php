<?php

namespace Database\Factories;

use App\Enums\BookPhotoKind;
use App\Models\BookIntake;
use App\Models\BookIntakePhoto;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BookIntakePhoto>
 */
class BookIntakePhotoFactory extends Factory
{
    /**
     * Define the model's default state: a front cover photo kept in Telegram.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'book_intake_id' => BookIntake::factory(),
            'kind' => BookPhotoKind::Cover,
            'position' => 0,
            'file_id' => 'AgAC'.fake()->unique()->regexify('[A-Za-z0-9_-]{60}'),
            'file_unique_id' => 'AQAD'.fake()->unique()->regexify('[A-Za-z0-9_-]{12}'),
            'processed_file_id' => null,
            'width' => 960,
            'height' => 1280,
        ];
    }

    public function ofKind(BookPhotoKind $kind): static
    {
        return $this->state(fn (array $attributes): array => [
            'kind' => $kind,
        ]);
    }
}

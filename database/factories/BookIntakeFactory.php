<?php

namespace Database\Factories;

use App\Enums\BookIntakeChannel;
use App\Enums\BookIntakeStatus;
use App\Models\BookIntake;
use App\Models\Library;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BookIntake>
 */
class BookIntakeFactory extends Factory
{
    /**
     * Define the model's default state: photos being sent on the website.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'library_id' => Library::factory(),
            'channel' => BookIntakeChannel::Web,
            'status' => BookIntakeStatus::Collecting,
        ];
    }

    public function fromTelegram(): static
    {
        return $this->state(fn (array $attributes): array => [
            'channel' => BookIntakeChannel::Telegram,
        ]);
    }

    /**
     * All photos are in; waiting for the background reader.
     */
    public function queued(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => BookIntakeStatus::Queued,
            'queued_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => BookIntakeStatus::Failed,
            'error' => 'The photos could not be read.',
            'finished_at' => now(),
        ]);
    }
}

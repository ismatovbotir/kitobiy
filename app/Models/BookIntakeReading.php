<?php

namespace App\Models;

use Database\Factories\BookIntakeReadingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One request to the AI model while reading a book's photos, kept for cost and
 * quality monitoring.
 */
#[Fillable([
    'model', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cost_micros',
    'duration_ms', 'stop_reason', 'error',
])]
class BookIntakeReading extends Model
{
    /** @use HasFactory<BookIntakeReadingFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cost_micros' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    /**
     * The cost in US dollars.
     */
    public function costInDollars(): float
    {
        return $this->cost_micros / 1_000_000;
    }

    /**
     * @return BelongsTo<BookIntake, $this>
     */
    public function intake(): BelongsTo
    {
        return $this->belongsTo(BookIntake::class, 'book_intake_id');
    }
}

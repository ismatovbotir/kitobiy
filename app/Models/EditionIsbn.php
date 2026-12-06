<?php

namespace App\Models;

use App\Enums\IsbnType;
use App\Support\Isbn;
use Database\Factories\EditionIsbnFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An ISBN printed in a book. Not unique on purpose: one book may carry several
 * (own, set, volume, co-publisher) and some publishers print one ISBN in several
 * books, so a match by ISBN is a strong clue, not proof.
 */
#[Fillable(['isbn', 'type'])]
class EditionIsbn extends Model
{
    /** @use HasFactory<EditionIsbnFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => IsbnType::class,
        ];
    }

    /**
     * The form an ISBN is stored and looked up in: ISBN-13 for a valid ISBN-10 or
     * ISBN-13, else the normalized text when it is short enough to be a misprinted
     * ISBN. Null for empty input or text that cannot be an ISBN.
     */
    public static function keyFor(?string $input): ?string
    {
        $parsed = Isbn::parse($input);

        if ($parsed !== null) {
            return $parsed['isbn13'];
        }

        $normalized = Edition::normalizeIsbn($input);

        return $normalized !== null && preg_match('/^[0-9X]{10,13}$/', $normalized) === 1 ? $normalized : null;
    }

    /**
     * @return BelongsTo<Edition, $this>
     */
    public function edition(): BelongsTo
    {
        return $this->belongsTo(Edition::class);
    }
}

<?php

namespace App\Models;

use App\Enums\ContributorRole;
use App\Support\SearchKey;
use Database\Factories\EditionContentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One work inside a book, from its table of contents: a novel, story or poem of
 * a collection. Its people link to the shared authors, so a story shows up
 * under its author even when the book is credited to someone else.
 */
#[Fillable(['position', 'section', 'title', 'page'])]
class EditionContent extends Model
{
    /** @use HasFactory<EditionContentFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }

    /**
     * Setting the title also refreshes `search_text`, its folded SearchKey.
     *
     * @return Attribute<string, string>
     */
    protected function title(): Attribute
    {
        return Attribute::make(set: fn (string $value): array => [
            'title' => $value,
            'search_text' => mb_substr(SearchKey::from($value), 0, 255),
        ]);
    }

    /**
     * @return BelongsTo<Edition, $this>
     */
    public function edition(): BelongsTo
    {
        return $this->belongsTo(Edition::class);
    }

    /**
     * Everyone credited for this work, in any role.
     *
     * @return BelongsToMany<Author, $this>
     */
    public function contributors(): BelongsToMany
    {
        return $this->belongsToMany(Author::class)
            ->withPivot('role', 'position')
            ->orderByPivot('position');
    }

    /**
     * @return BelongsToMany<Author, $this>
     */
    public function authors(): BelongsToMany
    {
        return $this->belongsToMany(Author::class)
            ->withPivotValue('role', ContributorRole::Author->value)
            ->withPivot('position')
            ->orderByPivot('position');
    }
}

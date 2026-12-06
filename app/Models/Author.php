<?php

namespace App\Models;

use App\Models\Concerns\AppearsInCatalog;
use App\Models\Concerns\HasNameAliases;
use App\Models\Concerns\HasSearchName;
use Database\Factories\AuthorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A person who contributed to editions: author, translator, compiler, editor or illustrator.
 * Imported from Wikidata (verified) or created unverified when a user types a new name.
 */
#[Fillable(['name', 'birth_year', 'death_year', 'country', 'wikidata_id', 'is_verified'])]
class Author extends Model
{
    /** @use HasFactory<AuthorFactory> */
    use AppearsInCatalog, HasFactory, HasNameAliases, HasSearchName;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birth_year' => 'integer',
            'death_year' => 'integer',
            'is_verified' => 'boolean',
            'hidden_from_catalog' => 'boolean',
        ];
    }

    /**
     * The person with this name or alias, created unverified when there is none.
     */
    public static function findOrCreateByName(string $name): self
    {
        return static::findByNameOrAlias($name) ?? static::create(['name' => trim($name), 'is_verified' => false]);
    }

    /**
     * The people of a comma-separated list of names, in order, each found by
     * exact name or alias or else created unverified.
     *
     * @return list<int>
     */
    public static function idsForNames(string $names): array
    {
        return collect(explode(',', $names))
            ->map(fn (string $name): string => mb_substr(trim($name), 0, 255))
            ->filter()
            ->unique()
            ->map(fn (string $name): int => static::findOrCreateByName($name)->id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Delete the given people if they were typed in by users and no book or
     * work inside a book names them any more (e.g. a corrected misspelling),
     * so they stop showing up in name suggestions. Imported or verified people
     * are reference data and stay.
     *
     * @param  iterable<int>  $ids
     */
    public static function deleteUnusedTypedIn(iterable $ids): void
    {
        $ids = collect($ids)->all();

        if ($ids === []) {
            return;
        }

        static::query()
            ->whereKey($ids)
            ->where('is_verified', false)
            ->whereNull('wikidata_id')
            ->whereDoesntHave('editions')
            ->whereDoesntHave('contents')
            ->delete();
    }

    protected function catalogRoute(): string
    {
        return 'catalog.people.show';
    }

    /**
     * @return HasMany<AuthorAlias, $this>
     */
    public function aliases(): HasMany
    {
        return $this->hasMany(AuthorAlias::class);
    }

    /**
     * Editions this person contributed to, in any role.
     *
     * @return BelongsToMany<Edition, $this>
     */
    public function editions(): BelongsToMany
    {
        return $this->belongsToMany(Edition::class)->withPivot('role', 'position');
    }

    /**
     * Works inside books (table-of-contents items) this person is credited for, in any role.
     *
     * @return BelongsToMany<EditionContent, $this>
     */
    public function contents(): BelongsToMany
    {
        return $this->belongsToMany(EditionContent::class)->withPivot('role', 'position');
    }

    /**
     * Whether any edition, or any work inside a book, names this person (in any role).
     */
    public function isUsed(): bool
    {
        return $this->editions()->exists() || $this->contents()->exists();
    }

    /**
     * Public while not hidden and named on a public book, or on a work inside one.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function publiclyListed(Builder $query): void
    {
        $query->where($this->qualifyColumn('hidden_from_catalog'), false)
            ->where(fn (Builder $named) => $named
                ->whereHas('editions', fn (Builder $editions) => $editions->publiclyListed())
                ->orWhereHas('contents.edition', fn (Builder $editions) => $editions->publiclyListed()));
    }

    public function isPubliclyListed(): bool
    {
        return ! $this->hidden_from_catalog && static::query()->whereKey($this->getKey())->publiclyListed()->exists();
    }

    /**
     * Merge this person into another one (the same person entered twice):
     * their editions, works inside books, names and missing details move to the target,
     * then this record is deleted.
     */
    public function mergeInto(self $target): void
    {
        if ($target->is($this)) {
            throw new InvalidArgumentException('A person cannot be merged into themselves.');
        }

        DB::transaction(function () use ($target): void {
            $rows = DB::table('author_edition')->where('author_id', $this->id)->get();

            foreach ($rows as $row) {
                $targetHasRole = DB::table('author_edition')
                    ->where(['edition_id' => $row->edition_id, 'author_id' => $target->id, 'role' => $row->role])
                    ->exists();

                if (! $targetHasRole) {
                    DB::table('author_edition')
                        ->where(['edition_id' => $row->edition_id, 'author_id' => $this->id, 'role' => $row->role])
                        ->update(['author_id' => $target->id]);
                }
            }

            $contentRows = DB::table('author_edition_content')->where('author_id', $this->id)->get();

            foreach ($contentRows as $row) {
                $targetHasRole = DB::table('author_edition_content')
                    ->where(['edition_content_id' => $row->edition_content_id, 'author_id' => $target->id, 'role' => $row->role])
                    ->exists();

                if (! $targetHasRole) {
                    DB::table('author_edition_content')
                        ->where(['edition_content_id' => $row->edition_content_id, 'author_id' => $this->id, 'role' => $row->role])
                        ->update(['author_id' => $target->id]);
                }
            }

            $target->absorbNamesOf($this);
            $target->fillMissingFrom($this, ['birth_year', 'death_year', 'country', 'wikidata_id']);
            $this->delete();
        });
    }
}

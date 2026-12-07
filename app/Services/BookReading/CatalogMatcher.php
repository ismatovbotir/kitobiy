<?php

namespace App\Services\BookReading;

use App\Models\Edition;
use App\Support\SearchKey;
use Illuminate\Support\Collection;

/**
 * Finds the catalog edition a photographed book belongs to. An ISBN alone is not
 * enough (publishers reuse them): the title read from the photos must agree.
 * Without an agreeing ISBN, editions with a similar title and a shared author
 * are offered for the user to pick.
 */
class CatalogMatcher
{
    public const int MAX_CANDIDATES = 5;

    /** How alike two titles must be (similar_text percent) when neither contains the other. */
    public const int TITLE_SIMILARITY = 85;

    /**
     * @param  array<string, mixed>  $book  The `book` part of BookPhotoReader::normalized().
     * @return array{edition: ?Edition, matched_by: ?string, candidates: Collection<int, Edition>, isbn_conflicts: Collection<int, Edition>}
     */
    public function match(array $book): array
    {
        $title = $book['title'] ?? null;
        $authorNames = array_column($book['authors'] ?? [], 'name');
        $isbnConflicts = collect();

        $validIsbns = collect($book['isbns'] ?? [])
            ->where('valid', true)
            ->sortBy(fn (array $isbn): int => $isbn['type'] === 'own' ? 0 : 1)
            ->pluck('value');

        foreach ($validIsbns as $isbn) {
            foreach (Edition::query()->whereIsbn($isbn)->with('authors')->orderBy('id')->get() as $edition) {
                if ($title !== null && $this->titlesAgree($edition->title, $title)) {
                    return ['edition' => $edition, 'matched_by' => 'isbn', 'candidates' => collect(), 'isbn_conflicts' => collect()];
                }

                $isbnConflicts->push($edition);
            }
        }

        $candidates = $title === null ? collect() : $this->similarEditions($title, $authorNames);

        return [
            'edition' => null,
            'matched_by' => null,
            'candidates' => $isbnConflicts->concat($candidates)->unique('id')->take(self::MAX_CANDIDATES)->values(),
            'isbn_conflicts' => $isbnConflicts->unique('id')->values(),
        ];
    }

    /**
     * The same title, a shortened one (cover vs title page) or one with a small
     * reading mistake.
     */
    public function titlesAgree(?string $first, ?string $second): bool
    {
        $a = SearchKey::from($first);
        $b = SearchKey::from($second);

        if ($a === '' || $b === '') {
            return false;
        }

        if ($a === $b || str_starts_with($a, $b) || str_starts_with($b, $a)) {
            return true;
        }

        similar_text($a, $b, $percent);

        return $percent >= self::TITLE_SIMILARITY;
    }

    /**
     * Whether two lists of names share a person: a common surname-sized word.
     *
     * @param  list<string>  $first
     * @param  list<string>  $second
     */
    public function shareAPerson(array $first, array $second): bool
    {
        $words = fn (array $names): array => collect($names)
            ->flatMap(fn (string $name): array => explode(' ', SearchKey::from($name)))
            ->filter(fn (string $word): bool => mb_strlen($word) >= 4)
            ->unique()
            ->all();

        return array_intersect($words($first), $words($second)) !== [];
    }

    /**
     * @param  list<string>  $authorNames
     * @return Collection<int, Edition>
     */
    private function similarEditions(string $title, array $authorNames): Collection
    {
        $key = SearchKey::from($title);
        $firstWords = implode(' ', array_slice(explode(' ', $key), 0, 3));

        if (mb_strlen($firstWords) < 3) {
            return collect();
        }

        return Edition::query()
            ->where('search_text', 'like', addcslashes($firstWords, '%_\\').'%')
            ->with('authors')
            ->limit(50)
            ->get()
            ->filter(fn (Edition $edition): bool => $this->titlesAgree($edition->title, $title)
                && ($authorNames === [] || $edition->authors->isEmpty() || $this->shareAPerson($edition->authors->pluck('name')->all(), $authorNames)))
            ->values();
    }
}

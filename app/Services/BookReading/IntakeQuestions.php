<?php

namespace App\Services\BookReading;

use App\Models\Edition;
use Illuminate\Support\Collection;

/**
 * The few things the user is asked after reading, one at a time: a retake of a
 * photo that could not be read, a missing or doubtful detail, or which of the
 * catalog's similar books theirs is. Nothing else is asked; the rest is shown
 * in the draft, where the user can still change it.
 */
class IntakeQuestions
{
    /** Details worth a question when missing or doubtful; others are just left empty. */
    public const array ASKED_FIELDS = ['title', 'authors', 'isbns', 'published_year'];

    /**
     * @param  array<string, mixed>  $reading  BookPhotoReader::normalized().
     * @param  array{edition: ?Edition, candidates: Collection<int, Edition>}  $match  CatalogMatcher::match().
     * @return list<array{key: string, type: string, field?: string, photo?: int, kind?: string, reason?: string, candidates?: list<int>, answer: null}>
     */
    public function build(array $reading, array $match): array
    {
        $questions = [];

        foreach ($reading['photos'] as $photo) {
            if (! $photo['readable']) {
                $questions[] = ['key' => "retake-{$photo['index']}", 'type' => 'retake', 'photo' => $photo['index'], 'kind' => $photo['kind'], 'answer' => null];
            }
        }

        if ($match['edition'] === null && $match['candidates']->isNotEmpty()) {
            $questions[] = ['key' => 'edition', 'type' => 'pick_edition', 'candidates' => $match['candidates']->pluck('id')->all(), 'answer' => null];
        }

        $book = $reading['book'];
        $missing = [
            'title' => blank($book['title']),
            'authors' => $book['authors'] === [],
            'isbns' => collect($book['isbns'])->contains('valid', false),
            'published_year' => false,
        ];

        // A matched catalog book already has its details; only the photos' own problems remain.
        if ($match['edition'] !== null) {
            return $questions;
        }

        foreach (self::ASKED_FIELDS as $field) {
            $reason = match (true) {
                $missing[$field] => $field === 'isbns' ? 'invalid' : 'missing',
                in_array($field, $reading['uncertain'], true) => 'uncertain',
                default => null,
            };

            if ($reason !== null) {
                $questions[] = ['key' => "field-{$field}", 'type' => 'field', 'field' => $field, 'reason' => $reason, 'answer' => null];
            }
        }

        return $questions;
    }
}

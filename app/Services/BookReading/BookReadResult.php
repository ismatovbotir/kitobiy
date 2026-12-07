<?php

namespace App\Services\BookReading;

/**
 * What reading a book's photos gave: the normalized answer (null when reading
 * failed), every request made (for cost records) and the prepared photos (for
 * cropping the cover), in the order they were sent.
 */
final readonly class BookReadResult
{
    /**
     * @param  array<string, mixed>|null  $book  See BookPhotoReader::normalized().
     * @param  list<ClaudeAnswer>  $answers
     * @param  array<int, PreparedPhoto|null>  $photos  Null for a photo that could not be opened.
     */
    public function __construct(
        public ?array $book,
        public array $answers,
        public array $photos,
        public ?string $error = null,
        public bool $isTemporaryFailure = false,
    ) {}

    public function succeeded(): bool
    {
        return $this->book !== null;
    }

    /**
     * The model whose answer was used.
     */
    public function model(): ?string
    {
        foreach (array_reverse($this->answers) as $answer) {
            if ($answer->succeeded()) {
                return $answer->model;
            }
        }

        return null;
    }

    public function costMicros(): int
    {
        return array_sum(array_map(fn (ClaudeAnswer $answer): int => $answer->costMicros(), $this->answers));
    }

    public function durationMs(): int
    {
        return array_sum(array_map(fn (ClaudeAnswer $answer): int => $answer->durationMs, $this->answers));
    }
}

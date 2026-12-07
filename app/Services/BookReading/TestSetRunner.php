<?php

namespace App\Services\BookReading;

use App\Enums\BookPhotoKind;
use App\Support\Isbn;
use App\Support\SearchKey;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Reads a folder of photographed books and scores the answers against the true
 * details (expected.json), per model. Used by kitobiy:read-test-set and by the
 * admin page "Test" (through a queued run). Reports are saved on the local disk
 * in reading-tests/, where the admin page and Claude's MCP tool read them.
 */
class TestSetRunner
{
    public const string REPORTS = 'reading-tests';

    /** Reading runs the admin page can start. */
    public const string SITE_SETUP = 'site setup';

    /** @var array<string, BookPhotoKind> */
    private const array PREFIXES = [
        'cover' => BookPhotoKind::Cover,
        'back' => BookPhotoKind::Back,
        'imprint' => BookPhotoKind::Imprint,
        'title' => BookPhotoKind::TitlePage,
        'contents' => BookPhotoKind::Contents,
    ];

    public function __construct(private BookPhotoReader $reader, private CatalogMatcher $matcher) {}

    /**
     * @return Collection<int, string> Book folder paths, sorted.
     */
    public function bookFolders(string $path): Collection
    {
        return File::isDirectory($path) ? collect(File::directories($path))->sort()->values() : collect();
    }

    /**
     * "site setup" reads with the first model and asks the fallback when needed;
     * a model name reads with that model alone.
     *
     * @param  list<string>  $labels
     * @return list<array{label: string, models: ?list<string>}>
     */
    public static function runsFor(array $labels): array
    {
        return array_values(array_map(fn (string $label): array => [
            'label' => $label,
            'models' => $label === self::SITE_SETUP ? null : [$label],
        ], $labels));
    }

    /**
     * @param  Collection<int, string>  $books
     * @param  list<array{label: string, models: ?list<string>}>  $runs
     * @param  (Closure(array<string, mixed> $row, string $run, int $done, int $total): void)|null  $afterBook
     * @return array{file: string, report: array<string, mixed>}
     */
    public function run(Collection $books, array $runs, ?string $effort = null, ?Closure $afterBook = null): array
    {
        $started = now();
        $total = $books->count() * count($runs);
        $done = 0;
        $results = [];

        foreach ($runs as $run) {
            $rows = [];

            foreach ($books as $folder) {
                @set_time_limit(300);
                $photos = $this->photosIn($folder);
                $expected = File::exists("{$folder}/expected.json") ? (array) json_decode(File::get("{$folder}/expected.json"), true) : [];
                $result = $this->reader->read($photos, $run['models'], $effort);

                $row = [
                    'book' => basename($folder),
                    'photos' => count($photos),
                    'model' => $result->model(),
                    'asked_again' => count($result->answers) > 1,
                    'expected' => $expected,
                    'checks' => $this->checks($result, $expected),
                    'cost_micros' => $result->costMicros(),
                    'duration_ms' => $result->durationMs(),
                    'error' => $result->error,
                    'reading' => $result->book,
                ];
                $rows[] = $row;
                $done++;

                if ($afterBook !== null) {
                    $afterBook($row, $run['label'], $done, $total);
                }
            }

            $results[] = ['run' => $run['label'], 'summary' => $this->summary($rows), 'books' => $rows];
        }

        $report = [
            'started_at' => $started->toIso8601String(),
            'finished_at' => now()->toIso8601String(),
            'effort' => $effort,
            'runs' => $results,
        ];
        $file = self::REPORTS.'/'.$started->format('Ymd-His').'.json';
        Storage::disk('local')->put($file, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return ['file' => $file, 'report' => $report];
    }

    /**
     * Saved reports, newest first.
     *
     * @return list<string>
     */
    public function reports(): array
    {
        return collect(Storage::disk('local')->files(self::REPORTS))
            ->filter(fn (string $file): bool => str_ends_with($file, '.json'))
            ->sortDesc()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function report(string $file): ?array
    {
        $file = self::REPORTS.'/'.basename($file);

        return Storage::disk('local')->exists($file) ? json_decode((string) Storage::disk('local')->get($file), true) : null;
    }

    /**
     * A rough price before reading: every photo at Claude's largest size, plus
     * the answer. Real photos are often smaller.
     *
     * @param  Collection<int, string>  $books
     * @param  list<array{label: string, models: ?list<string>}>  $runs
     */
    public function estimateMicros(Collection $books, array $runs): int
    {
        $photos = $books->sum(fn (string $folder): int => count($this->photoFiles($folder)));
        $total = 0;

        foreach ($runs as $run) {
            $model = $run['models'][0] ?? config('services.anthropic.model');
            $price = config("services.anthropic.prices.{$model}");

            if (is_array($price)) {
                $total += $photos * PhotoProcessor::MAX_TILES * $price['input'] + $books->count() * 2000 * $price['output'];
            }
        }

        return (int) round($total);
    }

    /**
     * @return list<array{bytes: string, kind: BookPhotoKind}>
     */
    public function photosIn(string $folder): array
    {
        return array_map(function (string $path): array {
            $name = strtolower(basename($path));
            $kind = collect(self::PREFIXES)->first(fn (BookPhotoKind $kind, string $prefix): bool => str_starts_with($name, $prefix)) ?? BookPhotoKind::Other;

            return ['bytes' => File::get($path), 'kind' => $kind];
        }, $this->photoFiles($folder));
    }

    /**
     * Per field the truth file has: true, false; null when it says nothing.
     *
     * @param  array<string, mixed>  $expected
     * @return array<string, ?bool>
     */
    public function checks(BookReadResult $result, array $expected): array
    {
        $book = $result->book['book'] ?? null;
        $readIsbns = collect($book['isbns'] ?? [])->where('valid', true)->pluck('value');
        $expectedIsbn = isset($expected['isbn']) ? (Isbn::parse((string) $expected['isbn'])['isbn13'] ?? null) : null;
        $readAuthors = array_column($book['authors'] ?? [], 'name');

        return [
            'title' => isset($expected['title']) ? $this->matcher->titlesAgree($book['title'] ?? null, $expected['title']) : null,
            'authors' => isset($expected['authors']) ? collect((array) $expected['authors'])->every(fn (string $name): bool => $this->matcher->shareAPerson([$name], $readAuthors)) : null,
            'isbn' => array_key_exists('isbn', $expected) ? ($expectedIsbn === null ? $readIsbns->isEmpty() : $readIsbns->contains($expectedIsbn)) : null,
            'publisher' => isset($expected['publisher'])
                ? str_contains(SearchKey::from($book['publisher'] ?? ''), SearchKey::from($expected['publisher'])) || $this->matcher->titlesAgree($book['publisher'] ?? null, $expected['publisher'])
                : null,
            'year' => isset($expected['year']) ? ($book['published_year'] ?? null) === (int) $expected['year'] : null,
            'language' => isset($expected['language']) ? ($book['language'] ?? null) === $expected['language'] : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{books: int, failed: int, asked_again: int, fields: array<string, array{right: int, checked: int}>, cost_micros: int, cost_per_book_micros: int, seconds_per_book: float}
     */
    public function summary(array $rows): array
    {
        $count = max(1, count($rows));
        $fields = [];

        foreach (['title', 'authors', 'isbn', 'publisher', 'year', 'language'] as $field) {
            $checked = collect($rows)->pluck("checks.{$field}")->reject(fn (?bool $ok): bool => $ok === null);
            $fields[$field] = ['right' => $checked->filter()->count(), 'checked' => $checked->count()];
        }

        $cost = (int) collect($rows)->sum('cost_micros');

        return [
            'books' => count($rows),
            'failed' => collect($rows)->whereNotNull('error')->count(),
            'asked_again' => collect($rows)->where('asked_again', true)->count(),
            'fields' => $fields,
            'cost_micros' => $cost,
            'cost_per_book_micros' => (int) round($cost / $count),
            'seconds_per_book' => round(collect($rows)->sum('duration_ms') / 1000 / $count, 1),
        ];
    }

    /**
     * @return list<string>
     */
    private function photoFiles(string $folder): array
    {
        return collect(File::files($folder))
            ->filter(fn ($file): bool => in_array(strtolower($file->getExtension()), ['jpg', 'jpeg', 'png', 'webp'], true))
            ->map(fn ($file): string => $file->getPathname())
            ->sort()
            ->values()
            ->all();
    }
}

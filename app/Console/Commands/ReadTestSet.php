<?php

namespace App\Console\Commands;

use App\Enums\BookPhotoKind;
use App\Services\BookReading\BookPhotoReader;
use App\Services\BookReading\BookReadResult;
use App\Services\BookReading\CatalogMatcher;
use App\Support\Isbn;
use App\Support\SearchKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Reads a folder of photographed books and compares the answers with the true
 * details, to choose the model and see what reading costs. One sub-folder per
 * book; photo names start with their side (cover, back, imprint, title,
 * contents, anything else = other); an optional expected.json holds the truth:
 * {"title": "...", "authors": ["..."], "isbn": "...", "publisher": "...", "year": 2020, "language": "uz"}.
 * Spends real money on the Claude API, so it asks first.
 */
class ReadTestSet extends Command
{
    /**
     * @var string
     */
    protected $signature = 'kitobiy:read-test-set
        {path : Folder with one sub-folder of photos per book}
        {--model=* : Read every book with each of these models alone (e.g. claude-haiku-5-5 claude-opus-5-5); default: the site setup, first model then fallback}
        {--effort= : low, medium, high, xhigh or max}
        {--no-fallback : Only the first model (ANTHROPIC_MODEL)}
        {--limit=0 : Read only this many books}
        {--force : Do not ask before spending money}';

    /**
     * @var string
     */
    protected $description = 'Measure how well and how cheaply book photos are read';

    /** @var array<string, BookPhotoKind> */
    private const array PREFIXES = [
        'cover' => BookPhotoKind::Cover,
        'back' => BookPhotoKind::Back,
        'imprint' => BookPhotoKind::Imprint,
        'title' => BookPhotoKind::TitlePage,
        'contents' => BookPhotoKind::Contents,
    ];

    public function handle(BookPhotoReader $reader, CatalogMatcher $matcher): int
    {
        $path = rtrim((string) $this->argument('path'), '/');

        if (! File::isDirectory($path)) {
            $this->error("No such folder: {$path}");

            return self::FAILURE;
        }

        $books = collect(File::directories($path))->sort()->values();

        if ((int) $this->option('limit') > 0) {
            $books = $books->take((int) $this->option('limit'));
        }

        $runs = $this->option('model') !== []
            ? array_map(fn (string $model): array => ['label' => $model, 'models' => [$model]], $this->option('model'))
            : [['label' => $this->option('no-fallback') ? config('services.anthropic.model') : 'site setup', 'models' => $this->option('no-fallback') ? [config('services.anthropic.model')] : null]];

        if ($books->isEmpty()) {
            $this->error('No book folders found.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm(sprintf('Read %d book(s) %d time(s) with the Claude API? This costs money.', $books->count(), count($runs)))) {
            return self::SUCCESS;
        }

        $report = [];

        foreach ($runs as $run) {
            $rows = [];

            foreach ($books as $folder) {
                $photos = $this->photosIn($folder);
                $expected = File::exists("{$folder}/expected.json") ? (array) json_decode(File::get("{$folder}/expected.json"), true) : [];
                $result = $reader->read($photos, $run['models'], $this->option('effort') ?: null);
                $checks = $this->checks($result, $expected, $matcher);

                $rows[] = [
                    'book' => basename($folder),
                    'photos' => count($photos),
                    'model' => $result->model() ?? '—',
                    'asked_again' => count($result->answers) > 1,
                    'checks' => $checks,
                    'cost_micros' => $result->costMicros(),
                    'duration_ms' => $result->durationMs(),
                    'error' => $result->error,
                    'reading' => $result->book,
                ];

                $this->line(sprintf('%-30s %-18s %s  $%.4f  %.1fs%s',
                    mb_substr(basename($folder), 0, 30),
                    $result->model() ?? 'failed',
                    collect($checks)->map(fn (?bool $ok, string $field): string => $field.($ok === null ? ' ·' : ($ok ? ' ✓' : ' ✗')))->implode('  '),
                    $result->costMicros() / 1_000_000,
                    $result->durationMs() / 1000,
                    $result->error ? '  ('.$result->error.')' : '',
                ));
            }

            $report[] = ['run' => $run['label'], 'books' => $rows];
            $this->summary($run['label'], $rows);
        }

        $file = 'reading-tests/'.now()->format('Ymd-His').'.json';
        Storage::disk('local')->put($file, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->info('Full answers saved to '.Storage::disk('local')->path($file));

        return self::SUCCESS;
    }

    /**
     * @return list<array{bytes: string, kind: BookPhotoKind}>
     */
    private function photosIn(string $folder): array
    {
        return collect(File::files($folder))
            ->filter(fn ($file): bool => in_array(strtolower($file->getExtension()), ['jpg', 'jpeg', 'png', 'webp'], true))
            ->sortBy(fn ($file): string => $file->getFilename())
            ->map(function ($file): array {
                $name = strtolower($file->getFilename());
                $kind = collect(self::PREFIXES)->first(fn (BookPhotoKind $kind, string $prefix): bool => str_starts_with($name, $prefix)) ?? BookPhotoKind::Other;

                return ['bytes' => File::get($file->getPathname()), 'kind' => $kind];
            })
            ->values()
            ->all();
    }

    /**
     * True or false per field the truth file has; null when it says nothing.
     *
     * @param  array<string, mixed>  $expected
     * @return array<string, ?bool>
     */
    private function checks(BookReadResult $result, array $expected, CatalogMatcher $matcher): array
    {
        $book = $result->book['book'] ?? null;
        $readIsbns = collect($book['isbns'] ?? [])->where('valid', true)->pluck('value');
        $expectedIsbn = isset($expected['isbn']) ? (Isbn::parse((string) $expected['isbn'])['isbn13'] ?? null) : null;
        $readAuthors = array_column($book['authors'] ?? [], 'name');

        return [
            'title' => isset($expected['title']) ? $matcher->titlesAgree($book['title'] ?? null, $expected['title']) : null,
            'authors' => isset($expected['authors']) ? collect((array) $expected['authors'])->every(fn (string $name): bool => $matcher->shareAPerson([$name], $readAuthors)) : null,
            'isbn' => array_key_exists('isbn', $expected) ? ($expectedIsbn === null ? $readIsbns->isEmpty() : $readIsbns->contains($expectedIsbn)) : null,
            'publisher' => isset($expected['publisher']) ? str_contains(SearchKey::from($book['publisher'] ?? ''), SearchKey::from($expected['publisher'])) || $matcher->titlesAgree($book['publisher'] ?? null, $expected['publisher']) : null,
            'year' => isset($expected['year']) ? ($book['published_year'] ?? null) === (int) $expected['year'] : null,
            'language' => isset($expected['language']) ? ($book['language'] ?? null) === $expected['language'] : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function summary(string $label, array $rows): void
    {
        $count = max(1, count($rows));
        $fields = array_keys($rows[0]['checks'] ?? []);

        $this->newLine();
        $this->info("Run: {$label}");
        $this->table(['', 'right', 'checked', '%'], collect($fields)->map(function (string $field) use ($rows): array {
            $checked = collect($rows)->pluck("checks.{$field}")->reject(fn (?bool $ok): bool => $ok === null);
            $right = $checked->filter()->count();

            return [$field, $right, $checked->count(), $checked->isEmpty() ? '—' : round($right * 100 / $checked->count()).'%'];
        })->all());

        $cost = collect($rows)->sum('cost_micros') / 1_000_000;
        $this->line(sprintf('Books: %d, failed: %d, asked the fallback model: %d', count($rows), collect($rows)->whereNotNull('error')->count(), collect($rows)->where('asked_again', true)->count()));
        $this->line(sprintf('Cost: $%.4f in all, $%.4f per book; %.1f s per book', $cost, $cost / $count, collect($rows)->sum('duration_ms') / 1000 / $count));
        $this->newLine();
    }
}

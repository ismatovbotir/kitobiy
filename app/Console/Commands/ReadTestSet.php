<?php

namespace App\Console\Commands;

use App\Services\BookReading\TestSetRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Reads a folder of photographed books and compares the answers with the true
 * details, to choose the model and see what reading costs. One sub-folder per
 * book; photo names start with their side (cover, back, imprint, title,
 * contents, anything else = other); an optional expected.json holds the truth:
 * {"title": "...", "authors": ["..."], "isbn": "...", "publisher": "...", "year": 2020, "language": "uz"}.
 * Spends real money on the Claude API, so it asks first. The admin page "Test"
 * starts the same reading without a terminal.
 */
class ReadTestSet extends Command
{
    /**
     * @var string
     */
    protected $signature = 'kitobiy:read-test-set
        {path : Folder with one sub-folder of photos per book ("test-set" = the one the bot fills)}
        {--model=* : Read every book with each of these models alone (e.g. claude-haiku-5-5 claude-opus-5-5); default: the site setup, first model then fallback}
        {--effort= : low, medium, high, xhigh or max}
        {--no-fallback : Only the first model (ANTHROPIC_MODEL)}
        {--limit=0 : Read only this many books}
        {--force : Do not ask before spending money}';

    /**
     * @var string
     */
    protected $description = 'Measure how well and how cheaply book photos are read';

    public function handle(TestSetRunner $runner): int
    {
        $path = rtrim((string) $this->argument('path'), '/');

        // "test-set": the folder the Telegram bot's /test mode fills (storage/app/private/test-set).
        if (! File::isDirectory($path) && File::isDirectory(Storage::disk('local')->path($path))) {
            $path = Storage::disk('local')->path($path);
        }

        if (! File::isDirectory($path)) {
            $this->error("No such folder: {$path}");

            return self::FAILURE;
        }

        $books = $runner->bookFolders($path);

        if ((int) $this->option('limit') > 0) {
            $books = $books->take((int) $this->option('limit'));
        }

        if ($books->isEmpty()) {
            $this->error('No book folders found.');

            return self::FAILURE;
        }

        $runs = TestSetRunner::runsFor(match (true) {
            $this->option('model') !== [] => $this->option('model'),
            (bool) $this->option('no-fallback') => [config('services.anthropic.model')],
            default => [TestSetRunner::SITE_SETUP],
        });

        $question = sprintf('Read %d book(s) %d time(s) with the Claude API, about $%.2f? This costs money.',
            $books->count(), count($runs), $runner->estimateMicros($books, $runs) / 1_000_000);

        if (! $this->option('force') && ! $this->confirm($question)) {
            return self::SUCCESS;
        }

        $result = $runner->run($books, $runs, $this->option('effort') ?: null, function (array $row): void {
            $this->line(sprintf('%-30s %-18s %s  $%.4f  %.1fs%s',
                mb_substr($row['book'], 0, 30),
                $row['model'] ?? 'failed',
                collect($row['checks'])->map(fn (?bool $ok, string $field): string => $field.($ok === null ? ' ·' : ($ok ? ' ✓' : ' ✗')))->implode('  '),
                $row['cost_micros'] / 1_000_000,
                $row['duration_ms'] / 1000,
                $row['error'] ? '  ('.$row['error'].')' : '',
            ));
        });

        foreach ($result['report']['runs'] as $run) {
            $summary = $run['summary'];

            $this->newLine();
            $this->info("Run: {$run['run']}");
            $this->table(['', 'right', 'checked', '%'], collect($summary['fields'])->map(fn (array $field, string $name): array => [
                $name, $field['right'], $field['checked'], $field['checked'] === 0 ? '—' : round($field['right'] * 100 / $field['checked']).'%',
            ])->values()->all());
            $this->line(sprintf('Books: %d, failed: %d, asked the fallback model: %d', $summary['books'], $summary['failed'], $summary['asked_again']));
            $this->line(sprintf('Cost: $%.4f in all, $%.4f per book; %.1f s per book', $summary['cost_micros'] / 1_000_000, $summary['cost_per_book_micros'] / 1_000_000, $summary['seconds_per_book']));
        }

        $this->newLine();
        $this->info('Full answers saved to '.Storage::disk('local')->path($result['file']));

        return self::SUCCESS;
    }
}

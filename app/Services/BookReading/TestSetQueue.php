<?php

namespace App\Services\BookReading;

use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * A test-set reading started from the admin page. Reading 30 books takes
 * minutes, longer than a web request may run, so the page only writes the
 * request; the every-minute scheduler runs it (kitobiy:run-test-set) and
 * keeps its progress in the same small file, which the page shows.
 */
class TestSetQueue
{
    public const string STATUS_FILE = 'test-set-run.json';

    /** A run with no progress for this long was cut off (e.g. the server restarted). */
    public const int STUCK_AFTER_MINUTES = 15;

    public function __construct(private TestSetCollector $collector, private TestSetRunner $runner) {}

    /**
     * @return array{state: string, runs?: list<string>, effort?: ?string, requested_by?: string, requested_at?: string, started_at?: string, updated_at?: string, done?: int, total?: int, report?: string, error?: string}|null
     */
    public function status(): ?array
    {
        return Storage::disk('local')->exists(self::STATUS_FILE)
            ? json_decode((string) Storage::disk('local')->get(self::STATUS_FILE), true)
            : null;
    }

    public function isBusy(): bool
    {
        return in_array($this->status()['state'] ?? null, ['waiting', 'running'], true) && ! $this->isStuck();
    }

    /**
     * @param  list<string>  $runs  Model names and/or TestSetRunner::SITE_SETUP.
     */
    public function request(array $runs, ?string $effort, string $requestedBy): bool
    {
        if ($this->isBusy() || $runs === []) {
            return false;
        }

        $this->write([
            'state' => 'waiting',
            'runs' => array_values($runs),
            'effort' => $effort,
            'requested_by' => $requestedBy,
            'requested_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
        ]);

        return true;
    }

    /**
     * Runs a waiting request, if there is one. Returns the saved report's file.
     */
    public function runWaiting(): ?string
    {
        $status = $this->status();

        if (($status['state'] ?? null) === 'running' && $this->isStuck()) {
            $this->write([...$status, 'state' => 'failed', 'error' => 'The reading was cut off. Start it again.']);

            return null;
        }

        if (($status['state'] ?? null) !== 'waiting') {
            return null;
        }

        $books = $this->runner->bookFolders($this->collector->path());
        $runs = TestSetRunner::runsFor($status['runs'] ?? []);

        if ($books->isEmpty()) {
            $this->write([...$status, 'state' => 'failed', 'error' => 'The test set has no books yet.']);

            return null;
        }

        $status = [...$status, 'state' => 'running', 'started_at' => now()->toIso8601String(), 'done' => 0, 'total' => $books->count() * count($runs)];
        $this->write($status);

        try {
            $result = $this->runner->run($books, $runs, $status['effort'] ?? null, function (array $row, string $run, int $done) use (&$status): void {
                $status = [...$status, 'done' => $done];
                $this->write($status);
            });
        } catch (Throwable $exception) {
            $this->write([...$status, 'state' => 'failed', 'error' => mb_substr($exception->getMessage(), 0, 500)]);

            throw $exception;
        }

        $this->write([...$status, 'state' => 'finished', 'report' => basename($result['file'])]);

        return $result['file'];
    }

    private function isStuck(): bool
    {
        $updatedAt = $this->status()['updated_at'] ?? null;

        return ($this->status()['state'] ?? null) === 'running'
            && $updatedAt !== null
            && now()->diffInMinutes($updatedAt, absolute: true) > self::STUCK_AFTER_MINUTES;
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function write(array $status): void
    {
        Storage::disk('local')->put(self::STATUS_FILE, json_encode([...$status, 'updated_at' => now()->toIso8601String()], JSON_UNESCAPED_UNICODE));
    }
}

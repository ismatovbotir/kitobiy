<?php

namespace App\Mcp\Tools;

use App\Support\Redactor;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\File;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('The latest errors from the Laravel log of this server, newest first: time, level, message and the first lines of the stack trace. Secrets, emails and phone numbers are removed and file paths are shortened. Warnings are left out unless include_warnings=true.')]
class RecentErrorsTool extends Tool
{
    /** Only the end of the newest log file is read. */
    private const MAX_BYTES = 1024 * 1024;

    private const ERROR_LEVELS = ['EMERGENCY', 'ALERT', 'CRITICAL', 'ERROR'];

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'include_warnings' => ['sometimes', 'boolean'],
            'stack_lines' => ['sometimes', 'integer', 'min:0', 'max:15'],
        ]);

        $file = $this->newestLogFile();

        if ($file === null) {
            return Response::json(['log_file' => null, 'entries' => []]);
        }

        $levels = ($validated['include_warnings'] ?? false) ? [...self::ERROR_LEVELS, 'WARNING'] : self::ERROR_LEVELS;

        $entries = collect($this->entries($this->tail($file)))
            ->filter(fn (array $entry): bool => in_array($entry['level'], $levels, true))
            ->reverse()
            ->take($validated['limit'] ?? 20)
            ->map(fn (array $entry): array => $this->summarize($entry, $validated['stack_lines'] ?? 5))
            ->values();

        return Response::json([
            'log_file' => basename($file),
            'log_size_kb' => (int) round(filesize($file) / 1024),
            'entries' => $entries->all(),
        ]);
    }

    private function newestLogFile(): ?string
    {
        $files = collect(File::glob(storage_path('logs/*.log')))
            ->sortByDesc(fn (string $path): int => (int) filemtime($path));

        return $files->first();
    }

    private function tail(string $file): string
    {
        $size = (int) filesize($file);
        $handle = fopen($file, 'rb');

        if ($handle === false) {
            return '';
        }

        fseek($handle, max(0, $size - self::MAX_BYTES));
        $text = (string) stream_get_contents($handle);
        fclose($handle);

        return $text;
    }

    /**
     * @return list<array{time: string, level: string, body: string}>
     */
    private function entries(string $text): array
    {
        $parts = preg_split('/^\[(\d{4}-\d{2}-\d{2}[ T][0-9:.+\-]+)\] \w+\.([A-Z]+): /m', $text, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $entries = [];

        // [before, time, level, body, time, level, body, ...]; the first part may be a cut-off entry.
        for ($index = 1; $index + 2 < count($parts); $index += 3) {
            $entries[] = ['time' => $parts[$index], 'level' => $parts[$index + 1], 'body' => $parts[$index + 2] ?? ''];
        }

        return $entries;
    }

    /**
     * @param  array{time: string, level: string, body: string}  $entry
     * @return array<string, mixed>
     */
    private function summarize(array $entry, int $stackLines): array
    {
        $lines = preg_split('/\R/', trim($entry['body'])) ?: [];
        $stack = array_values(array_filter($lines, fn (string $line): bool => preg_match('/^#\d+ /', $line) === 1));

        return [
            'time' => $entry['time'],
            'level' => $entry['level'],
            'message' => mb_substr(Redactor::clean(trim((string) preg_replace('/\s+/', ' ', strstr($entry['body'], '[stacktrace]', true) ?: ($lines[0] ?? '')))), 0, 1000),
            'stack' => array_map(
                fn (string $line): string => mb_substr(Redactor::clean($line), 0, 300),
                array_slice($stack, 0, $stackLines),
            ),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->description('How many entries, newest first (1–50, default 20).'),
            'include_warnings' => $schema->boolean()->description('Also show WARNING entries, e.g. failed lookups (default false).'),
            'stack_lines' => $schema->integer()->description('Stack trace lines per entry (0–15, default 5).'),
        ];
    }
}

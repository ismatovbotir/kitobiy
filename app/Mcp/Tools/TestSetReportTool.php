<?php

namespace App\Mcp\Tools;

use App\Services\BookReading\TestSetCollector;
use App\Services\BookReading\TestSetQueue;
use App\Services\BookReading\TestSetRunner;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('The photo-reading test set and its reports: how many books testers sent through the bot, the state of the latest reading started on the admin page "Test", the list of saved reports, and one report (the newest unless report is given) with per-model accuracy per field, cost and time, and per book what was expected, what was read, the checks and errors. Set include_readings=true for the full answers (long). Book data only; no user data.')]
class TestSetReportTool extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'report' => ['sometimes', 'string', 'max:60'],
            'include_readings' => ['sometimes', 'boolean'],
        ]);

        $collector = app(TestSetCollector::class);
        $runner = app(TestSetRunner::class);
        $reports = $runner->reports();
        $file = $validated['report'] ?? ($reports[0] ?? null);
        $report = $file === null ? null : $runner->report($file);
        $status = app(TestSetQueue::class)->status();

        if ($report !== null && ! ($validated['include_readings'] ?? false)) {
            foreach ($report['runs'] as &$run) {
                foreach ($run['books'] as &$book) {
                    $book['read'] = [
                        'title' => $book['reading']['book']['title'] ?? null,
                        'authors' => array_column($book['reading']['book']['authors'] ?? [], 'name'),
                        'isbns' => array_column($book['reading']['book']['isbns'] ?? [], 'value'),
                        'publisher' => $book['reading']['book']['publisher'] ?? null,
                        'year' => $book['reading']['book']['published_year'] ?? null,
                        'language' => $book['reading']['book']['language'] ?? null,
                        'photo_kinds' => array_column($book['reading']['photos'] ?? [], 'kind'),
                        'contents_items' => count($book['reading']['contents'] ?? []),
                        'uncertain' => $book['reading']['uncertain'] ?? [],
                        'conflicts' => $book['reading']['conflicts'] ?? [],
                    ];
                    unset($book['reading']);
                }
            }
            unset($run, $book);
        }

        return Response::json([
            'test_mode_on' => $collector->settings()['enabled'],
            'books_collected' => $collector->books()->count(),
            'latest_run' => $status === null ? null : array_diff_key($status, ['requested_by' => true]),
            'reports' => $reports === [] ? [] : array_map('basename', $reports),
            'report_file' => $file === null ? null : basename($file),
            'report' => $report,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'report' => $schema->string()->description('A report file name from "reports", e.g. 20261207-153000.json. Default: the newest.'),
            'include_readings' => $schema->boolean()->description('Include the complete normalized answers, contents lists included (default false).'),
        ];
    }
}

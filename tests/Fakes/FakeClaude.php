<?php

namespace Tests\Fakes;

use App\Services\BookReading\Claude;
use App\Services\BookReading\ClaudeAnswer;

/**
 * Answers from a list instead of the Claude API, and remembers what it was asked.
 */
class FakeClaude extends Claude
{
    /** @var list<array{model: string, content: list<array<string, mixed>>, effort: ?string}> */
    public array $requests = [];

    /**
     * @param  list<ClaudeAnswer|array<string, mixed>>  $answers  An array is a successful answer with that data.
     */
    public function __construct(private array $answers = []) {}

    public function isConfigured(): bool
    {
        return true;
    }

    public function structured(string $model, string $system, array $content, array $schema, ?string $effort = null): ClaudeAnswer
    {
        $this->requests[] = ['model' => $model, 'content' => $content, 'effort' => $effort];
        $answer = array_shift($this->answers) ?? new ClaudeAnswer($model, null, error: 'No more fake answers.');

        return $answer instanceof ClaudeAnswer
            ? $answer
            : new ClaudeAnswer($model, $answer, inputTokens: 5000, outputTokens: 400, durationMs: 1200, stopReason: 'end_turn');
    }

    /**
     * A full answer for one book, with the given parts replaced.
     *
     * @param  array<string, mixed>  $book
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function bookAnswer(array $book = [], array $extra = []): array
    {
        return array_replace([
            'photos' => [
                ['index' => 0, 'kind' => 'cover', 'readable' => true, 'rotation' => 0, 'book_box' => ['x1' => 100, 'y1' => 50, 'x2' => 700, 'y2' => 950]],
                ['index' => 1, 'kind' => 'imprint', 'readable' => true, 'rotation' => 0, 'book_box' => null],
            ],
            'book' => array_replace([
                'title' => "O'tkan kunlar",
                'subtitle' => null,
                'authors' => [['name' => 'Abdulla Qodiriy', 'role' => 'author']],
                'publisher' => "G'afur G'ulom",
                'published_year' => 2019,
                'page_count' => 384,
                'language' => 'uz',
                'isbns' => [['value' => '978-9943-03-123-4', 'type' => 'own']],
                'series' => null,
                'volume' => null,
                'udc' => '821.512.133-31',
                'bbk' => '84(5Ў)6',
            ], $book),
            'contents' => [],
            'uncertain' => [],
            'conflicts' => [],
        ], $extra);
    }
}

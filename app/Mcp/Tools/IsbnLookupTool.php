<?php

namespace App\Mcp\Tools;

use App\Models\Edition;
use App\Services\GoogleBooks;
use App\Services\OpenLibrary;
use App\Support\Isbn;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Look up ISBNs the way "Add book" does and show what each source knows: our own catalog, Open Library and Google Books (found or not, title, authors, publisher, year, pages, language, cover). Up to 10 ISBNs per call. Answers are cached by the services; fresh=true asks the sources again.')]
class IsbnLookupTool extends Tool
{
    public const MAX_ISBNS = 10;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'isbns' => ['required', 'array', 'min:1', 'max:'.self::MAX_ISBNS],
            'isbns.*' => ['required', 'string', 'max:20'],
            'fresh' => ['sometimes', 'boolean'],
        ]);

        $fresh = (bool) ($validated['fresh'] ?? false);

        return Response::json(array_map(
            fn (string $input): array => $this->lookUp($input, $fresh),
            $validated['isbns'],
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function lookUp(string $input, bool $fresh): array
    {
        $parsed = Isbn::parse($input);

        if ($parsed === null) {
            return ['input' => $input, 'valid' => false];
        }

        $isbn13 = $parsed['isbn13'];

        if ($fresh) {
            Cache::forget("open-library:isbn:{$isbn13}");
            Cache::forget("google-books:isbn:{$isbn13}");
        }

        return [
            'input' => $input,
            'valid' => true,
            'isbn13' => $isbn13,
            'our_catalog' => Edition::query()
                ->whereIsbn($isbn13)
                ->with(['authors', 'publisher'])
                ->limit(5)
                ->get()
                ->map(fn (Edition $edition): array => [
                    'id' => $edition->id,
                    'title' => $edition->title,
                    'authors' => $edition->authors->pluck('name')->all(),
                    'publisher' => $edition->publisher?->name,
                    'published_year' => $edition->published_year,
                    'language' => $edition->language,
                    'source' => $edition->source->value,
                    'has_cover' => $edition->hasCover(),
                    'contents_items' => $edition->contents()->count(),
                    'libraries' => $edition->libraryCount(),
                ])
                ->all(),
            'open_library' => $this->timed(fn (): ?array => app(OpenLibrary::class)->findByIsbn($isbn13)),
            'google_books' => $this->timed(fn (): ?array => app(GoogleBooks::class)->findByIsbn($isbn13)),
        ];
    }

    /**
     * @param  callable(): ?array<string, mixed>  $lookup
     * @return array<string, mixed>
     */
    private function timed(callable $lookup): array
    {
        $started = microtime(true);
        $book = $lookup();
        $ms = (int) round((microtime(true) - $started) * 1000);

        if ($book === null) {
            return ['found' => false, 'ms' => $ms];
        }

        return ['found' => true, 'ms' => $ms] + array_intersect_key($book, array_flip([
            'title', 'subtitle', 'authors', 'publisher', 'published_year', 'page_count', 'language', 'cover_url',
        ]));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'isbns' => $schema->array()->items($schema->string())->description('ISBN-10 or ISBN-13, with or without dashes. At most 10.')->required(),
            'fresh' => $schema->boolean()->description('Forget cached answers and ask Open Library and Google Books again (default false).'),
        ];
    }
}

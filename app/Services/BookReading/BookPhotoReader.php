<?php

namespace App\Services\BookReading;

use App\Enums\BookPhotoKind;
use App\Enums\ContributorRole;
use App\Enums\IsbnType;
use App\Support\Isbn;
use App\Support\Language;

/**
 * Reads a book from its photos with Claude: the cover, back, imprint, title and
 * contents pages in one request. The first model (Haiku) reads every book; the
 * fallback model (Opus) reads again only when that answer is incomplete or
 * doubtful. Each request is returned with its cost.
 */
class BookPhotoReader
{
    public const int MAX_PHOTOS = 12;

    /** Fields Claude may list as uncertain. */
    public const array FIELDS = [
        'title', 'subtitle', 'authors', 'publisher', 'published_year', 'page_count',
        'language', 'isbns', 'series', 'volume', 'udc', 'bbk', 'contents',
    ];

    public function __construct(private Claude $claude, private PhotoProcessor $processor) {}

    /**
     * @param  list<array{bytes: string, kind: BookPhotoKind}>  $photos
     * @param  list<string>|null  $models  Ask exactly these models in turn, each until one succeeds (the test set); null = the configured model, then the fallback when needed.
     */
    public function read(array $photos, ?array $models = null, ?string $effort = null): BookReadResult
    {
        $prepared = [];
        $content = [];

        foreach (array_slice($photos, 0, self::MAX_PHOTOS) as $index => $photo) {
            $prepared[$index] = $this->processor->prepare($photo['bytes']);

            if ($prepared[$index] === null) {
                continue;
            }

            $content[] = ['type' => 'text', 'text' => "Photo {$index} (the sender marked it as: {$photo['kind']->value})"];
            $content[] = $prepared[$index]->imageBlock();
        }

        if ($content === []) {
            return new BookReadResult(null, [], $prepared, 'None of the photos could be opened.');
        }

        $content[] = ['type' => 'text', 'text' => 'Read this book.'];
        $effort ??= config('services.anthropic.effort') ?: null;
        $answers = [];
        $chosen = null;

        foreach ($models ?? [config('services.anthropic.model')] as $model) {
            $answer = $this->claude->structured($model, $this->instructions(), $content, $this->schema(), $effort);
            $answers[] = $answer;

            if ($answer->isTemporaryFailure) {
                return new BookReadResult(null, $answers, $prepared, $answer->error, isTemporaryFailure: true);
            }

            if ($answer->succeeded()) {
                $chosen = $this->normalized($answer->data, count($prepared));
                break;
            }
        }

        $fallback = config('services.anthropic.fallback_model');

        if ($models === null && filled($fallback) && $fallback !== $answers[0]->model
            && ($chosen === null || $this->reasonsToAskAgain($chosen) !== [])) {
            $answer = $this->claude->structured($fallback, $this->instructions(), $content, $this->schema(), $effort);
            $answers[] = $answer;

            if ($answer->succeeded()) {
                $chosen = $this->normalized($answer->data, count($prepared));
            } elseif ($chosen === null && $answer->isTemporaryFailure) {
                return new BookReadResult(null, $answers, $prepared, $answer->error, isTemporaryFailure: true);
            }
        }

        return new BookReadResult($chosen, $answers, $prepared, $chosen === null ? (end($answers)->error ?? 'No answer.') : null);
    }

    /**
     * Why the first answer is not good enough to show the user as it is.
     *
     * @param  array<string, mixed>  $book  A normalized answer.
     * @return list<string>
     */
    public function reasonsToAskAgain(array $book): array
    {
        $reasons = [];

        if (blank($book['book']['title'])) {
            $reasons[] = 'no title';
        }

        if ($book['book']['authors'] === []) {
            $reasons[] = 'no authors';
        }

        foreach ($book['book']['isbns'] as $isbn) {
            if (! $isbn['valid'] && preg_match('/^(97[89]\d{10}|\d{9}[\dX])$/', $isbn['value'])) {
                $reasons[] = "ISBN {$isbn['value']} fails its check digit";
            }
        }

        foreach (array_intersect($book['uncertain'], ['title', 'authors', 'isbns']) as $field) {
            $reasons[] = "uncertain {$field}";
        }

        if ($book['conflicts'] !== []) {
            $reasons[] = 'conflicts between photos';
        }

        return $reasons;
    }

    /**
     * Cleans Claude's answer: trims and limits text, checks ISBNs and the
     * language code, drops photos and fields that do not exist.
     *
     * @param  array<string, mixed>  $data
     * @return array{photos: list<array{index: int, kind: string, readable: bool, rotation: int, book_box: ?array{x1: int, y1: int, x2: int, y2: int}}>, book: array<string, mixed>, contents: list<array{title: string, people: list<array{name: string, role: string}>, page: ?string, section: ?string}>, uncertain: list<string>, conflicts: list<string>}
     */
    public function normalized(array $data, int $photoCount): array
    {
        $text = fn (mixed $value, int $max = 255): ?string => is_string($value) && trim($value) !== ''
            ? mb_substr(trim(preg_replace('/\s+/u', ' ', $value)), 0, $max)
            : null;
        $number = fn (mixed $value, int $min, int $max): ?int => is_int($value) && $value >= $min && $value <= $max ? $value : null;
        $book = is_array($data['book'] ?? null) ? $data['book'] : [];
        $roles = array_column(ContributorRole::cases(), 'value');
        $isbnTypes = array_column(IsbnType::cases(), 'value');
        $kinds = array_column(BookPhotoKind::cases(), 'value');

        $photos = collect($data['photos'] ?? [])
            ->filter(fn (mixed $photo): bool => is_array($photo) && is_int($photo['index'] ?? null) && $photo['index'] >= 0 && $photo['index'] < $photoCount)
            ->unique('index')
            ->map(function (array $photo) use ($kinds): array {
                $box = $photo['book_box'] ?? null;
                $hasBox = is_array($box) && collect(['x1', 'y1', 'x2', 'y2'])->every(fn (string $key): bool => is_numeric($box[$key] ?? null));

                return [
                    'index' => $photo['index'],
                    'kind' => in_array($photo['kind'] ?? null, $kinds, true) ? $photo['kind'] : BookPhotoKind::Other->value,
                    'readable' => (bool) ($photo['readable'] ?? true),
                    'rotation' => in_array((int) ($photo['rotation'] ?? 0), [0, 90, 180, 270], true) ? (int) $photo['rotation'] : 0,
                    'book_box' => $hasBox ? array_map('intval', array_intersect_key($box, array_flip(['x1', 'y1', 'x2', 'y2']))) : null,
                ];
            })
            ->values()
            ->all();

        $isbns = collect($book['isbns'] ?? [])
            ->filter(fn (mixed $isbn): bool => is_array($isbn) && is_string($isbn['value'] ?? null))
            ->map(function (array $isbn) use ($isbnTypes): array {
                $value = strtoupper(preg_replace('/[^0-9Xx]/', '', $isbn['value']));
                $parsed = Isbn::parse($value);

                return [
                    'value' => $parsed['isbn13'] ?? mb_substr($value, 0, 20),
                    'type' => in_array($isbn['type'] ?? null, $isbnTypes, true) ? $isbn['type'] : IsbnType::Own->value,
                    'valid' => $parsed !== null,
                ];
            })
            ->filter(fn (array $isbn): bool => $isbn['value'] !== '')
            ->unique('value')
            ->values()
            ->all();

        $people = fn (mixed $list, array $allowedRoles): array => collect(is_array($list) ? $list : [])
            ->filter(fn (mixed $person): bool => is_array($person) && filled($text($person['name'] ?? null)))
            ->map(fn (array $person): array => [
                'name' => $text($person['name']),
                'role' => in_array($person['role'] ?? null, $allowedRoles, true) ? $person['role'] : ContributorRole::Author->value,
            ])
            ->unique(fn (array $person): string => mb_strtolower($person['name']).'|'.$person['role'])
            ->take(20)
            ->values()
            ->all();

        $language = is_string($book['language'] ?? null) ? strtolower(trim($book['language'])) : null;

        return [
            'photos' => $photos,
            'book' => [
                'title' => $text($book['title'] ?? null),
                'subtitle' => $text($book['subtitle'] ?? null),
                'authors' => $people($book['authors'] ?? [], $roles),
                'publisher' => $text($book['publisher'] ?? null),
                'published_year' => $number($book['published_year'] ?? null, 1450, (int) date('Y') + 1),
                'page_count' => $number($book['page_count'] ?? null, 1, 20000),
                'language' => $language !== null && Language::isValid($language) ? $language : null,
                'isbns' => $isbns,
                'series' => $text($book['series'] ?? null),
                'volume' => $text($book['volume'] ?? null, 50),
                'udc' => $text($book['udc'] ?? null, 100),
                'bbk' => $text($book['bbk'] ?? null, 100),
            ],
            'contents' => collect($data['contents'] ?? [])
                ->filter(fn (mixed $item): bool => is_array($item) && filled($text($item['title'] ?? null)))
                ->map(fn (array $item): array => [
                    'title' => $text($item['title'], 500),
                    'people' => $people($item['people'] ?? [], [ContributorRole::Author->value, ContributorRole::Translator->value]),
                    'page' => $text($item['page'] ?? null, 20),
                    'section' => $text($item['section'] ?? null, 255),
                ])
                ->take(300)
                ->values()
                ->all(),
            'uncertain' => array_values(array_intersect(self::FIELDS, is_array($data['uncertain'] ?? null) ? $data['uncertain'] : [])),
            'conflicts' => collect($data['conflicts'] ?? [])->map(fn (mixed $note): ?string => $text($note, 300))->filter()->take(10)->values()->all(),
        ];
    }

    /**
     * Stays the same for every book, so it is cached between requests.
     */
    public function instructions(): string
    {
        return <<<'TEXT'
            You catalog books for Kitobiy, a home-library service in Uzbekistan. You get photos of one book: usually the front cover, the back cover (often with the ISBN barcode), the imprint page (выходные данные / nashr ma'lumotlari, with publisher, year, ISBN, УДК/UDC and ББК/BBK), the title page and table-of-contents pages (mundarija / содержание). Books are mostly in Uzbek (Latin or Cyrillic script), Russian, Karakalpak or English.

            Read what is printed. Never invent a value: use null (or an empty list) for anything not visible.

            Book details:
            - Copy names and titles in the script they are printed in; do not transliterate or translate. If a title is printed only in capital letters, write it with normal capitalization (first word and proper names capitalized).
            - Prefer the title page and imprint page over the cover for title, authors, publisher, year and ISBN. The cover may show a shortened or decorated title.
            - authors: every person named as a contributor, with role author, translator (tarjimon, tarjima, переводчик, перевод), compiler (tuzuvchi, to'plovchi, составитель), editor (muharrir, mas'ul muharrir, редактор) or illustrator (rassom, художник). Write each name as printed; do not add titles like "prof.".
            - publisher: the publishing house name without the city and without words like "nashriyoti" only if they are clearly not part of the name; keep the name as printed otherwise.
            - published_year: the year of this edition (four digits).
            - page_count: the number of pages, often printed on the imprint page as "320 b." or "320 с.".
            - language: the ISO 639-1 code of the book's main text (uz, ru, en, kk, tg, ky, tr...; Karakalpak is kaa).
            - isbns: every ISBN you can read, digits only (keep a final X). type: own (this book), set (the whole multi-volume set), volume (another volume), co_publisher (a partner publisher's ISBN). Check the barcode digits under the barcode on the back cover.
            - series and volume: the series name and the volume number if the book is part of one.
            - udc and bbk: the УДК/UDC and ББК/BBK classification codes exactly as printed.

            Contents: one item per work or chapter listed in the table of contents, in order, with the people named for it (author or translator), the page number as printed, and the section heading it sits under (null if none). Leave contents empty if there is no contents page.

            Photos: for each photo give its index, what it shows (kind: cover, back, imprint, title_page, contents or other), whether its text is readable (false when blurry, cut off or too dark to read), rotation (the clockwise degrees, 0, 90, 180 or 270, that would turn the photo so its text reads upright) and, for the front cover photo only, book_box: the cover's bounding box in pixels of the photo exactly as given to you (before any rotation), x1,y1 the top-left and x2,y2 the bottom-right corner. Use null for book_box on every other photo, and when the cover's edges are not all visible.

            uncertain: the fields you could only partly read or had to choose between different readings. conflicts: short English notes when photos disagree (for example, the cover and the imprint page give different titles or years).
            TEXT;
    }

    /**
     * The JSON schema of Claude's answer (structured outputs).
     *
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        $nullableString = ['type' => ['string', 'null']];
        $person = fn (array $roles): array => [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'role' => ['type' => 'string', 'enum' => $roles],
            ],
            'required' => ['name', 'role'],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'properties' => [
                'photos' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'index' => ['type' => 'integer'],
                            'kind' => ['type' => 'string', 'enum' => array_column(BookPhotoKind::cases(), 'value')],
                            'readable' => ['type' => 'boolean'],
                            'rotation' => ['type' => 'integer', 'enum' => [0, 90, 180, 270]],
                            'book_box' => [
                                'anyOf' => [
                                    [
                                        'type' => 'object',
                                        'properties' => [
                                            'x1' => ['type' => 'integer'],
                                            'y1' => ['type' => 'integer'],
                                            'x2' => ['type' => 'integer'],
                                            'y2' => ['type' => 'integer'],
                                        ],
                                        'required' => ['x1', 'y1', 'x2', 'y2'],
                                        'additionalProperties' => false,
                                    ],
                                    ['type' => 'null'],
                                ],
                            ],
                        ],
                        'required' => ['index', 'kind', 'readable', 'rotation', 'book_box'],
                        'additionalProperties' => false,
                    ],
                ],
                'book' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => $nullableString,
                        'subtitle' => $nullableString,
                        'authors' => ['type' => 'array', 'items' => $person(array_column(ContributorRole::cases(), 'value'))],
                        'publisher' => $nullableString,
                        'published_year' => ['type' => ['integer', 'null']],
                        'page_count' => ['type' => ['integer', 'null']],
                        'language' => $nullableString,
                        'isbns' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'value' => ['type' => 'string'],
                                    'type' => ['type' => 'string', 'enum' => array_column(IsbnType::cases(), 'value')],
                                ],
                                'required' => ['value', 'type'],
                                'additionalProperties' => false,
                            ],
                        ],
                        'series' => $nullableString,
                        'volume' => $nullableString,
                        'udc' => $nullableString,
                        'bbk' => $nullableString,
                    ],
                    'required' => ['title', 'subtitle', 'authors', 'publisher', 'published_year', 'page_count', 'language', 'isbns', 'series', 'volume', 'udc', 'bbk'],
                    'additionalProperties' => false,
                ],
                'contents' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'people' => ['type' => 'array', 'items' => $person([ContributorRole::Author->value, ContributorRole::Translator->value])],
                            'page' => $nullableString,
                            'section' => $nullableString,
                        ],
                        'required' => ['title', 'people', 'page', 'section'],
                        'additionalProperties' => false,
                    ],
                ],
                'uncertain' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::FIELDS]],
                'conflicts' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['photos', 'book', 'contents', 'uncertain', 'conflicts'],
            'additionalProperties' => false,
        ];
    }
}

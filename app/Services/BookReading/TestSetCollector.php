<?php

namespace App\Services\BookReading;

use App\Models\User;
use App\Services\Telegram;
use App\Support\Isbn;
use App\Support\Language;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Builds the reading test set from the Telegram bot: a tester (chosen by a super
 * admin on the admin page "Test", while test mode is on) sends /test,
 * a book's photos and an optional line with its true details, then /test for
 * the next book. Each book becomes a folder on the local disk (test-set/01, 02…)
 * that kitobiy:read-test-set reads. Photos keep no side in their names, so the
 * test also shows how well Claude sorts unsorted photos, as in the real bot.
 */
class TestSetCollector
{
    public const string DIRECTORY = 'test-set';

    public const int MAX_PHOTOS_PER_BOOK = 12;

    public const string SETTINGS_FILE = 'test-set/settings.json';

    public function __construct(private Telegram $telegram) {}

    /**
     * Whether this user may send test books to the bot now: test mode is on
     * (admin page "Test") and the user is one of the testers chosen there.
     */
    public function allows(?User $user): bool
    {
        $settings = $this->settings();

        return $user !== null && $settings['enabled'] && in_array($user->id, $settings['tester_ids'], true);
    }

    /**
     * @return array{enabled: bool, tester_ids: list<int>}
     */
    public function settings(): array
    {
        $saved = Storage::disk('local')->exists(self::SETTINGS_FILE)
            ? json_decode((string) Storage::disk('local')->get(self::SETTINGS_FILE), true)
            : null;

        return [
            'enabled' => (bool) ($saved['enabled'] ?? false),
            'tester_ids' => array_values(array_unique(array_map('intval', (array) ($saved['tester_ids'] ?? [])))),
        ];
    }

    /**
     * @param  list<int>  $testerIds
     */
    public function saveSettings(bool $enabled, array $testerIds): void
    {
        Storage::disk('local')->put(self::SETTINGS_FILE, json_encode([
            'enabled' => $enabled,
            'tester_ids' => array_values(array_unique(array_map('intval', $testerIds))),
        ]));
    }

    /**
     * Deletes every collected book; the settings stay.
     */
    public function clear(): void
    {
        foreach ($this->books() as $book) {
            Storage::disk('local')->deleteDirectory($this->folder($book));
        }
    }

    /**
     * The true details typed for a book, or an empty array.
     *
     * @return array<string, mixed>
     */
    public function details(string $book): array
    {
        $file = $this->folder($book).'/expected.json';

        return Storage::disk('local')->exists($file) ? (array) json_decode((string) Storage::disk('local')->get($file), true) : [];
    }

    /**
     * Starts the next numbered book folder and returns its number.
     */
    public function startBook(User $user): string
    {
        $number = str_pad((string) ($this->books()->map(fn (string $book): int => (int) $book)->max() + 1), 2, '0', STR_PAD_LEFT);
        Storage::disk('local')->makeDirectory($this->folder($number));
        Cache::put($this->cacheKey($user), $number, now()->addDay());

        return $number;
    }

    /**
     * The book now being photographed, or null outside test mode.
     */
    public function currentBook(User $user): ?string
    {
        $number = Cache::get($this->cacheKey($user));

        return is_string($number) && Storage::disk('local')->directoryExists($this->folder($number)) ? $number : null;
    }

    public function finish(User $user): void
    {
        Cache::forget($this->cacheKey($user));
    }

    /**
     * Downloads a photo into the current book. The Telegram message id keeps the
     * photos in the order they were sent, also when an album arrives at once.
     */
    public function addPhoto(string $book, string $fileId, int $messageId): bool
    {
        if ($this->photoCount($book) >= self::MAX_PHOTOS_PER_BOOK) {
            return false;
        }

        $bytes = $this->telegram->downloadFile($fileId);

        return $bytes !== null
            && Storage::disk('local')->put($this->folder($book).'/photo-'.str_pad((string) $messageId, 12, '0', STR_PAD_LEFT).'.jpg', $bytes);
    }

    /**
     * Saves "title; authors; ISBN; year" as expected.json. After the authors the
     * parts may come in any order or be left out: a four-digit number is the
     * year, a valid ISBN the ISBN, "-" or "yo'q" means the book has none, a
     * language code the language, other text the publisher.
     *
     * @return array<string, mixed>
     */
    public function saveDetails(string $book, string $line): array
    {
        $parts = array_values(array_filter(array_map('trim', explode(';', $line)), fn (string $part): bool => $part !== ''));
        $expected = [];

        if (isset($parts[0])) {
            $expected['title'] = $parts[0];
        }

        if (isset($parts[1])) {
            $expected['authors'] = array_values(array_filter(array_map('trim', explode(',', $parts[1]))));
        }

        foreach (array_slice($parts, 2) as $part) {
            match (true) {
                (bool) preg_match('/^\d{4}$/', $part) => $expected['year'] = (int) $part,
                Isbn::parse($part) !== null => $expected['isbn'] = Isbn::parse($part)['isbn13'],
                in_array(mb_strtolower($part), ['-', "yo'q", 'yo‘q', 'нет', "isbn yo'q", 'isbn yo‘q', 'no isbn'], true) => $expected['isbn'] = null,
                Language::isValid(mb_strtolower($part)) => $expected['language'] = mb_strtolower($part),
                default => $expected['publisher'] = $part,
            };
        }

        Storage::disk('local')->put($this->folder($book).'/expected.json', json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $expected;
    }

    public function photoCount(string $book): int
    {
        return count(array_filter(Storage::disk('local')->files($this->folder($book)), fn (string $file): bool => str_ends_with($file, '.jpg')));
    }

    /**
     * @return Collection<int, string>
     */
    public function books(): Collection
    {
        return collect(Storage::disk('local')->directories(self::DIRECTORY))
            ->map(fn (string $path): string => basename($path))
            ->filter(fn (string $name): bool => ctype_digit($name))
            ->sort()
            ->values();
    }

    public function path(): string
    {
        return Storage::disk('local')->path(self::DIRECTORY);
    }

    private function folder(string $book): string
    {
        return self::DIRECTORY.'/'.$book;
    }

    private function cacheKey(User $user): string
    {
        return 'test-set:current-book:'.$user->id;
    }
}

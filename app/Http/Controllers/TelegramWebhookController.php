<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\BookReading\TestSetCollector;
use App\Services\Telegram;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Traits\Localizable;

class TelegramWebhookController extends Controller
{
    use Localizable;

    /**
     * Messages sent to the bot. Telegram proves it is Telegram with the secret it
     * was given when the webhook was set. Only private chats count, and a 200 is
     * always returned for them, or Telegram would keep resending the message.
     */
    public function __invoke(Request $request, Telegram $telegram): Response
    {
        abort_unless($telegram->hasToken() && hash_equals($telegram->webhookSecret(), (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        $chatId = $request->integer('message.chat.id');
        $text = trim((string) $request->input('message.text'));

        if ($chatId === 0 || $request->input('message.chat.type') !== 'private') {
            return response()->noContent();
        }

        $user = User::query()->where('telegram_chat_id', $chatId)->first();

        if (app(TestSetCollector::class)->allows($user) && ($reply = $this->testSet($request, $user, $text)) !== null) {
            if ($reply !== '') {
                $telegram->sendMessage($chatId, $reply);
            }

            return response()->noContent();
        }

        $reply = match (true) {
            str_starts_with($text, '/start ') => $this->connect(trim(substr($text, 7)), $chatId),
            $text === '/stop' => $this->disconnect($user),
            default => $this->withLocaleOf($user, fn (): string => $user
                ? __('Your Telegram is connected to Kitobiy. Send /stop to disconnect it.')
                : __('To connect, open your profile on Kitobiy and press “Connect Telegram”.')),
        };

        $telegram->sendMessage($chatId, $reply);

        return response()->noContent();
    }

    /**
     * Testers build the reading test set: /test starts a book, photos and one
     * line of true details go into it, /done ends. Null when the message is not
     * for the test set; an empty string means "saved, nothing to say" (each photo
     * of an album is its own message).
     */
    private function testSet(Request $request, User $user, string $text): ?string
    {
        $collector = app(TestSetCollector::class);
        $book = $collector->currentBook($user);
        $fileId = $this->imageFileId($request);

        return $this->withLocaleOf($user, function () use ($collector, $user, $book, $text, $fileId, $request): ?string {
            if ($text === '/test') {
                $summary = $book !== null ? __('Book :number: :count photo(s).', ['number' => $book, 'count' => $collector->photoCount($book)])."\n\n" : '';
                $next = $collector->startBook($user);

                return $summary.__('Test set, book :number. Send its photos (cover, back, imprint page, contents), then if you like one line: title; authors; ISBN; year. Send /test for the next book, /done to finish.', ['number' => $next]);
            }

            if ($text === '/done') {
                $collector->finish($user);
                $books = $collector->books();

                return ($book !== null ? __('Book :number: :count photo(s).', ['number' => $book, 'count' => $collector->photoCount($book)])."\n\n" : '')
                    .__('Test set ready: :books book(s), :photos photo(s). Tell Claude it can be read.', [
                        'books' => $books->count(),
                        'photos' => $books->sum(fn (string $number): int => $collector->photoCount($number)),
                    ]);
            }

            if ($book === null) {
                return $fileId !== null ? __('Send /test first to start a book for the test set.') : null;
            }

            if ($fileId !== null) {
                if ($collector->photoCount($book) >= TestSetCollector::MAX_PHOTOS_PER_BOOK) {
                    return __('Book :number already has :max photos. Send /test for the next book.', ['number' => $book, 'max' => TestSetCollector::MAX_PHOTOS_PER_BOOK]);
                }

                return $collector->addPhoto($book, $fileId, $request->integer('message.message_id'))
                    ? ''
                    : __('This photo could not be saved. Please send it again.');
            }

            if ($text !== '' && ! str_starts_with($text, '/')) {
                $details = $collector->saveDetails($book, $text);

                return __('Details saved for book :number: :details', [
                    'number' => $book,
                    'details' => collect($details)->map(fn (mixed $value): string => is_array($value) ? implode(', ', $value) : ($value ?? '—'))->implode(' · '),
                ]);
            }

            return null;
        });
    }

    /**
     * A photo, or a picture sent "as a file" (full quality): the largest size.
     */
    private function imageFileId(Request $request): ?string
    {
        $sizes = $request->input('message.photo');

        if (is_array($sizes) && $sizes !== []) {
            $largest = collect($sizes)->sortByDesc(fn (mixed $size): int => (int) ($size['width'] ?? 0))->first();

            return is_string($largest['file_id'] ?? null) ? $largest['file_id'] : null;
        }

        $document = $request->input('message.document');

        return is_array($document) && str_starts_with((string) ($document['mime_type'] ?? ''), 'image/') && is_string($document['file_id'] ?? null)
            ? $document['file_id']
            : null;
    }

    private function connect(string $token, int $chatId): string
    {
        $user = User::connectTelegramByToken($token, $chatId);

        return $this->withLocaleOf($user, fn (): string => match (true) {
            $user === null => __('This link has expired. Go back to Kitobiy and get a new link.'),
            $user->wasChanged('confirmed_at') => __('The Kitobiy account of :name is confirmed. You can go back to the site. If this is not you, send /stop.', ['name' => $user->name]),
            default => __('Connected to the Kitobiy account of :name. If this is not you, send /stop.', ['name' => $user->name]),
        });
    }

    private function disconnect(?User $user): string
    {
        $user?->disconnectTelegram();

        return $this->withLocaleOf($user, fn (): string => __('Disconnected. You will no longer get messages here.'));
    }

    private function withLocaleOf(?User $user, callable $callback): string
    {
        return $this->withLocale($user?->preferredLocale() ?? App::getLocale(), $callback);
    }
}

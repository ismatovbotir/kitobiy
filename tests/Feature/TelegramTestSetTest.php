<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BookReading\Claude;
use App\Services\BookReading\TestSetCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeClaude;
use Tests\TestCase;

class TelegramTestSetTest extends TestCase
{
    use RefreshDatabase;

    private const string TELEGRAM = 'https://api.telegram.org';

    private const string SECRET = 'test-webhook-secret';

    private const int CHAT_ID = 555;

    private User $tester;

    private int $messageId = 100;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config([
            'services.telegram.token' => '123:test-token',
            'services.telegram.url' => self::TELEGRAM,
            'services.telegram.webhook_secret' => self::SECRET,
        ]);
        Http::fake([
            self::TELEGRAM.'/bot123:test-token/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/file_1.jpg']]),
            self::TELEGRAM.'/file/bot123:test-token/*' => Http::response($this->jpeg()),
            '*' => Http::response(['ok' => true]),
        ]);

        $this->tester = User::factory()->create(['locale' => 'en']);
        $this->tester->forceFill(['telegram_chat_id' => self::CHAT_ID])->save();
        app(TestSetCollector::class)->saveSettings(true, [$this->tester->id]);
    }

    public function test_a_tester_photographs_books_into_numbered_folders(): void
    {
        $this->send(['text' => '/test']);
        $this->assertBotSaid('Test set, book 01.');

        $this->send(['photo' => [['file_id' => 'small', 'width' => 90], ['file_id' => 'big', 'width' => 1280]]]);
        $this->send(['document' => ['file_id' => 'as-file', 'mime_type' => 'image/jpeg']]);
        $this->send(['text' => "O'tkan kunlar; Abdulla Qodiriy; 978-9943-03-123-4; 2019; G'afur G'ulom"]);
        $this->assertBotSaid('Details saved for book 01');

        $this->send(['text' => '/test']);
        $this->assertBotSaid('Book 01: 2 photo(s).');
        $this->send(['photo' => [['file_id' => 'second-book', 'width' => 1280]]]);
        $this->send(['text' => "Shum bola; G'afur G'ulom; yo'q"]);
        $this->send(['text' => '/done']);
        $this->assertBotSaid('Test set ready: 2 book(s), 3 photo(s).');

        $files = Storage::disk('local')->files('test-set/01');
        $this->assertCount(3, $files);
        $this->assertSame(
            ['title' => "O'tkan kunlar", 'authors' => ['Abdulla Qodiriy'], 'isbn' => '9789943031234', 'year' => 2019, 'publisher' => "G'afur G'ulom"],
            json_decode(Storage::disk('local')->get('test-set/01/expected.json'), true),
        );
        $this->assertNull(json_decode(Storage::disk('local')->get('test-set/02/expected.json'), true)['isbn']);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/getFile') && $request['file_id'] === 'big');

        // After /done, photos are no longer collected.
        $this->send(['photo' => [['file_id' => 'late', 'width' => 1280]]]);
        $this->assertBotSaid('Send /test first');
        $this->assertCount(2, Storage::disk('local')->directories('test-set'));
    }

    public function test_the_test_set_command_reads_the_bots_folder_by_name(): void
    {
        $this->send(['text' => '/test']);
        $this->send(['photo' => [['file_id' => 'big', 'width' => 1280]]]);
        $this->send(['text' => "O'tkan kunlar; Abdulla Qodiriy"]);
        $this->app->instance(Claude::class, new FakeClaude([FakeClaude::bookAnswer()]));

        $this->artisan('kitobiy:read-test-set', ['path' => 'test-set', '--no-fallback' => true, '--force' => true])
            ->expectsOutputToContain('title ✓  authors ✓')
            ->assertSuccessful();
    }

    public function test_only_chosen_testers_while_test_mode_is_on(): void
    {
        app(TestSetCollector::class)->saveSettings(false, [$this->tester->id]);
        $this->send(['text' => '/test']);
        $this->assertSame([], Storage::disk('local')->directories('test-set'));

        app(TestSetCollector::class)->saveSettings(true, []);
        $this->send(['text' => '/test']);
        $this->send(['photo' => [['file_id' => 'big', 'width' => 1280]]]);

        $this->assertSame([], Storage::disk('local')->directories('test-set'));
        $this->assertBotSaid('Your Telegram is connected');
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function send(array $message): void
    {
        $this->postJson(route('telegram.webhook'), ['message' => $message + [
            'message_id' => $this->messageId++,
            'chat' => ['id' => self::CHAT_ID, 'type' => 'private'],
        ]], ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertNoContent();
    }

    private function assertBotSaid(string $text): void
    {
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) $request['text'], $text));
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(600, 800);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }
}

<?php

namespace Tests\Feature;

use App\Enums\BookIntakeStatus;
use App\Enums\BookPhotoKind;
use App\Models\Author;
use App\Models\BookIntake;
use App\Models\BookIntakePhoto;
use App\Models\Edition;
use App\Services\BookReading\BookPhotoReader;
use App\Services\BookReading\CatalogMatcher;
use App\Services\BookReading\Claude;
use App\Services\BookReading\ClaudeAnswer;
use App\Services\BookReading\IntakeReader;
use App\Services\BookReading\PhotoProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeClaude;
use Tests\TestCase;

class BookPhotoReadingTest extends TestCase
{
    use RefreshDatabase;

    private const string TELEGRAM = 'https://api.telegram.org';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'services.telegram.token' => '123:test-token',
            'services.telegram.url' => self::TELEGRAM,
            'services.telegram.admin_group_id' => '-1001234',
        ]);
    }

    public function test_photos_are_sent_at_the_size_claude_reads_so_coordinates_need_no_conversion(): void
    {
        $this->assertSame([2212, 1659], PhotoProcessor::sizeForClaude(4032, 3024));
        $this->assertSame([1659, 2212], PhotoProcessor::sizeForClaude(3024, 4032));
        $this->assertSame([2352, 1568], PhotoProcessor::sizeForClaude(3000, 2000));
        $this->assertSame([1280, 960], PhotoProcessor::sizeForClaude(1280, 960));

        $photo = app(PhotoProcessor::class)->prepare($this->jpeg(3000, 2000));

        $this->assertSame([2352, 1568], [$photo->width, $photo->height]);
        $this->assertSame([2352, 1568], array_slice(getimagesizefromstring($photo->jpeg), 0, 2));
        $this->assertNull(app(PhotoProcessor::class)->prepare('not an image'));
    }

    public function test_the_cover_is_cut_out_and_turned_upright(): void
    {
        $processor = app(PhotoProcessor::class);
        $photo = $processor->prepare($this->jpeg(3000, 2000));

        // The box is in the pixels Claude saw (2352×1568), the crop in the full photo.
        $upright = getimagesizefromstring($processor->cropCover($photo, ['x1' => 0, 'y1' => 0, 'x2' => 1176, 'y2' => 784]));
        $this->assertEqualsWithDelta(1280, $upright[0], 2);
        $this->assertEqualsWithDelta(853, $upright[1], 2);

        $turned = getimagesizefromstring($processor->cropCover($photo, ['x1' => 0, 'y1' => 0, 'x2' => 1176, 'y2' => 784], rotation: 90));
        $this->assertEqualsWithDelta(853, $turned[0], 2);
        $this->assertEqualsWithDelta(1280, $turned[1], 2);

        $this->assertNull($processor->cropCover($photo, ['x1' => 10, 'y1' => 10, 'x2' => 40, 'y2' => 40]), 'A tiny box is not a cover.');
    }

    public function test_a_complete_first_answer_is_used_without_asking_the_fallback_model(): void
    {
        $claude = $this->fakeClaude([FakeClaude::bookAnswer()]);

        $result = app(BookPhotoReader::class)->read($this->photos());

        $this->assertTrue($result->succeeded());
        $this->assertSame('claude-haiku-5-5', $result->model());
        $this->assertSame(['claude-haiku-5-5'], array_column($claude->requests, 'model'));
        $this->assertSame('9789943031234', $result->book['book']['isbns'][0]['value']);
        $this->assertTrue($result->book['book']['isbns'][0]['valid']);
        $this->assertSame(5000 * 0.10 + 400 * 0.50, (float) $result->costMicros());

        $sent = $claude->requests[0]['content'];
        $this->assertSame('image', $sent[1]['type']);
        $this->assertSame('image/jpeg', $sent[1]['source']['mediaType']);
        $this->assertStringContainsString('marked it as: cover', $sent[0]['text']);
    }

    public function test_a_doubtful_first_answer_is_read_again_by_the_fallback_model(): void
    {
        $claude = $this->fakeClaude([
            FakeClaude::bookAnswer(['authors' => [], 'isbns' => [['value' => '9789943031235', 'type' => 'own']]]),
            FakeClaude::bookAnswer(),
        ]);

        $reader = app(BookPhotoReader::class);
        $first = $reader->normalized(FakeClaude::bookAnswer(['authors' => [], 'isbns' => [['value' => '9789943031235', 'type' => 'own']]]), 2);
        $this->assertSame(['no authors', 'ISBN 9789943031235 fails its check digit'], $reader->reasonsToAskAgain($first));

        $result = $reader->read($this->photos());

        $this->assertSame(['claude-haiku-5-5', 'claude-opus-5-5'], array_column($claude->requests, 'model'));
        $this->assertSame('claude-opus-5-5', $result->model());
        $this->assertSame('Abdulla Qodiriy', $result->book['book']['authors'][0]['name']);
        $this->assertCount(2, $result->answers);
    }

    public function test_no_fallback_when_it_is_switched_off(): void
    {
        config(['services.anthropic.fallback_model' => null]);
        $claude = $this->fakeClaude([FakeClaude::bookAnswer(['authors' => []])]);

        $result = app(BookPhotoReader::class)->read($this->photos());

        $this->assertCount(1, $claude->requests);
        $this->assertSame([], $result->book['book']['authors']);
    }

    public function test_answers_are_cleaned_before_use(): void
    {
        $book = app(BookPhotoReader::class)->normalized(FakeClaude::bookAnswer([
            'title' => "  O'tkan   kunlar ",
            'language' => 'uzbek',
            'published_year' => 3020,
            'isbns' => [['value' => '99-4303-123-9', 'type' => 'own'], ['value' => '99-4303-123-9', 'type' => 'set'], ['value' => '12345', 'type' => 'weird']],
            'authors' => [['name' => 'Abdulla Qodiriy', 'role' => 'author'], ['name' => 'abdulla qodiriy', 'role' => 'author'], ['name' => ' ', 'role' => 'author']],
        ], [
            'photos' => [['index' => 7, 'kind' => 'cover', 'readable' => true, 'rotation' => 45, 'book_box' => null]],
            'uncertain' => ['title', 'nonsense'],
        ]), 2);

        $this->assertSame("O'tkan kunlar", $book['book']['title']);
        $this->assertNull($book['book']['language']);
        $this->assertNull($book['book']['published_year']);
        $this->assertSame('9789943031234', $book['book']['isbns'][0]['value'], 'ISBN-10 is kept in its ISBN-13 form.');
        $this->assertCount(2, $book['book']['isbns']);
        $this->assertFalse($book['book']['isbns'][1]['valid']);
        $this->assertSame('own', $book['book']['isbns'][1]['type']);
        $this->assertCount(1, $book['book']['authors']);
        $this->assertSame([], $book['photos'], 'A photo that was never sent is dropped.');
        $this->assertSame(['title'], $book['uncertain']);
    }

    public function test_an_isbn_match_needs_an_agreeing_title(): void
    {
        $edition = Edition::factory()->create(['title' => "O'tkan kunlar", 'isbn_13' => '9789943031234']);
        $other = Edition::factory()->create(['title' => 'Mehrobdan chayon', 'isbn_13' => '9789943031241']);
        $matcher = app(CatalogMatcher::class);
        $reader = app(BookPhotoReader::class);

        $match = $matcher->match($reader->normalized(FakeClaude::bookAnswer(['title' => 'OʻTKAN KUNLAR (roman)']), 2)['book']);
        $this->assertTrue($edition->is($match['edition']));
        $this->assertSame('isbn', $match['matched_by']);

        $reused = $matcher->match($reader->normalized(FakeClaude::bookAnswer(['title' => 'Kecha va kunduz', 'isbns' => [['value' => '9789943031241', 'type' => 'own']]]), 2)['book']);
        $this->assertNull($reused['edition'], 'A reused ISBN with another title is not a match.');
        $this->assertSame([$other->id], $reused['isbn_conflicts']->pluck('id')->all());
    }

    public function test_without_an_isbn_similar_titles_by_the_same_author_are_offered(): void
    {
        $edition = Edition::factory()->create(['title' => "O'tkan kunlar"]);
        $edition->authors()->attach(Author::factory()->create(['name' => 'Абдулла Қодирий']), ['role' => 'author', 'position' => 0]);
        $stranger = Edition::factory()->create(['title' => "O'tkan kunlar"]);
        $stranger->authors()->attach(Author::factory()->create(['name' => 'Boshqa Odam']), ['role' => 'author', 'position' => 0]);

        $match = app(CatalogMatcher::class)->match(app(BookPhotoReader::class)->normalized(FakeClaude::bookAnswer(['isbns' => []]), 2)['book']);

        $this->assertNull($match['edition']);
        $this->assertSame([$edition->id], $match['candidates']->pluck('id')->all());
    }

    public function test_a_queued_book_is_read_into_a_draft_with_its_cover_and_costs(): void
    {
        $edition = Edition::factory()->create(['title' => "O'tkan kunlar", 'isbn_13' => '9789943031234']);
        $intake = $this->queuedIntake();
        $this->fakeClaude([FakeClaude::bookAnswer()]);
        $this->fakeTelegram();

        $reader = app(IntakeReader::class);
        $this->assertTrue($intake->is($reader->claimNext()));
        $this->assertNull($reader->claimNext(), 'A book being read is not taken twice.');
        $reader->read($intake->fresh());

        $intake->refresh();
        $this->assertSame(BookIntakeStatus::Draft, $intake->status);
        $this->assertTrue($edition->is($intake->edition));
        $this->assertSame('isbn', $intake->matched_by);
        $this->assertSame([], $intake->questions);
        $this->assertSame("O'tkan kunlar", $intake->extracted['book']['title']);
        $this->assertSame('claude-haiku-5-5', $intake->extracted['model']);
        $this->assertSame('cropped-cover-id', $intake->extracted['cover_file_id']);
        $this->assertSame('cropped-cover-id', $intake->photos[0]->processed_file_id);
        $this->assertSame(BookPhotoKind::Imprint, $intake->photos[1]->kind, 'An unsorted photo gets the kind Claude saw.');
        $this->assertNotNull($intake->read_at);

        $reading = $intake->readings()->sole();
        $this->assertSame('claude-haiku-5-5', $reading->model);
        $this->assertSame(700, $reading->cost_micros);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendPhoto')
            && str_contains($request->body(), '-1001234'));
    }

    public function test_missing_details_become_questions(): void
    {
        $intake = $this->queuedIntake();
        $this->fakeClaude([
            FakeClaude::bookAnswer(['authors' => [], 'isbns' => []], ['uncertain' => ['published_year'], 'photos' => [
                ['index' => 0, 'kind' => 'cover', 'readable' => true, 'rotation' => 0, 'book_box' => null],
                ['index' => 1, 'kind' => 'imprint', 'readable' => false, 'rotation' => 0, 'book_box' => null],
            ]]),
            new ClaudeAnswer('claude-opus-5-5', null, error: 'The answer was not valid JSON.'),
        ]);
        $this->fakeTelegram();

        app(IntakeReader::class)->read($intake);

        $intake->refresh();
        $this->assertSame(BookIntakeStatus::Asking, $intake->status);
        $this->assertSame(['retake-1', 'field-authors', 'field-published_year'], array_column($intake->questions, 'key'));
        $this->assertNull($intake->extracted['cover_file_id']);
        $this->assertSame(2, $intake->readings()->count(), 'The failed fallback request is recorded too.');
    }

    public function test_temporary_failures_are_retried_then_the_book_fails(): void
    {
        $intake = $this->queuedIntake();
        $busy = fn (): ClaudeAnswer => new ClaudeAnswer('claude-haiku-5-5', null, error: 'OverloadedException: busy', isTemporaryFailure: true);
        $this->fakeClaude([$busy(), $busy(), $busy()]);
        $this->fakeTelegram();
        $reader = app(IntakeReader::class);

        $reader->read($intake);
        $this->assertSame(BookIntakeStatus::Queued, $intake->fresh()->status);

        $reader->read($intake->fresh());
        $this->assertSame(BookIntakeStatus::Queued, $intake->fresh()->status);

        $reader->read($intake->fresh());
        $this->assertSame(BookIntakeStatus::Failed, $intake->fresh()->status);
        $this->assertStringContainsString('busy', $intake->fresh()->error);
    }

    public function test_cut_off_readings_are_queued_again(): void
    {
        $stuck = BookIntake::factory()->create(['status' => BookIntakeStatus::Reading]);
        BookIntake::query()->whereKey($stuck->id)->update(['updated_at' => now()->subMinutes(20)]);
        $busy = BookIntake::factory()->create(['status' => BookIntakeStatus::Reading]);

        $this->assertSame(1, app(IntakeReader::class)->requeueStuck());
        $this->assertSame(BookIntakeStatus::Queued, $stuck->fresh()->status);
        $this->assertSame(BookIntakeStatus::Reading, $busy->fresh()->status);
    }

    public function test_the_scheduled_command_reads_waiting_books(): void
    {
        $intake = $this->queuedIntake();
        $this->fakeClaude([FakeClaude::bookAnswer()]);
        $this->fakeTelegram();

        $this->artisan('kitobiy:read-intakes')->assertSuccessful();

        $this->assertSame(BookIntakeStatus::Draft, $intake->fresh()->status);
        $this->artisan('kitobiy:read-intakes')->expectsOutput('No books waiting.')->assertSuccessful();
    }

    public function test_nothing_is_read_without_an_api_key(): void
    {
        $intake = $this->queuedIntake();

        $this->artisan('kitobiy:read-intakes')->expectsOutput('ANTHROPIC_API_KEY is not set; nothing read.')->assertSuccessful();
        $this->assertSame(BookIntakeStatus::Queued, $intake->fresh()->status);
        $this->assertNull((new Claude)->structured('claude-haiku-5-5', '', [], [])->data);
    }

    public function test_the_test_set_command_scores_each_book(): void
    {
        Storage::fake('local');
        $folder = sys_get_temp_dir().'/kitobiy-test-set-'.uniqid();
        File::ensureDirectoryExists("{$folder}/01-otkan-kunlar");
        File::put("{$folder}/01-otkan-kunlar/cover.jpg", $this->jpeg(900, 1200));
        File::put("{$folder}/01-otkan-kunlar/imprint.jpg", $this->jpeg(900, 1200));
        File::put("{$folder}/01-otkan-kunlar/expected.json", json_encode(['title' => "O'tkan kunlar", 'authors' => ['Abdulla Qodiriy'], 'isbn' => '9789943031234', 'year' => 2020]));
        $claude = $this->fakeClaude([FakeClaude::bookAnswer()]);

        $this->artisan('kitobiy:read-test-set', ['path' => $folder, '--model' => ['claude-haiku-5-5'], '--force' => true])
            ->expectsOutputToContain('title ✓  authors ✓  isbn ✓  publisher ·  year ✗')
            ->assertSuccessful();

        $this->assertSame('cover', $this->kindSent($claude, 0));
        $this->assertSame('imprint', $this->kindSent($claude, 2));
        $this->assertCount(1, Storage::disk('local')->files('reading-tests'));

        File::deleteDirectory($folder);
    }

    private function kindSent(FakeClaude $claude, int $block): string
    {
        preg_match('/marked it as: (\w+)/', $claude->requests[0]['content'][$block]['text'], $match);

        return $match[1];
    }

    /**
     * @param  list<ClaudeAnswer|array<string, mixed>>  $answers
     */
    private function fakeClaude(array $answers): FakeClaude
    {
        $claude = new FakeClaude($answers);
        $this->app->instance(Claude::class, $claude);

        return $claude;
    }

    private function fakeTelegram(): void
    {
        Http::fake([
            self::TELEGRAM.'/bot123:test-token/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/file_1.jpg']]),
            self::TELEGRAM.'/file/bot123:test-token/*' => Http::response($this->jpeg(800, 1000)),
            self::TELEGRAM.'/bot123:test-token/sendPhoto' => Http::response(['ok' => true, 'result' => ['photo' => [
                ['file_id' => 'small-id', 'file_unique_id' => 's', 'width' => 90, 'height' => 120],
                ['file_id' => 'cropped-cover-id', 'file_unique_id' => 'c', 'width' => 600, 'height' => 900],
            ]]]),
        ]);
    }

    private function queuedIntake(): BookIntake
    {
        $intake = BookIntake::factory()->create(['status' => BookIntakeStatus::Queued]);
        $intake->forceFill(['queued_at' => now()])->save();
        BookIntakePhoto::factory()->for($intake, 'intake')->create(['kind' => BookPhotoKind::Cover, 'position' => 0]);
        BookIntakePhoto::factory()->for($intake, 'intake')->create(['kind' => BookPhotoKind::Other, 'position' => 1]);

        return $intake;
    }

    /**
     * @return list<array{bytes: string, kind: BookPhotoKind}>
     */
    private function photos(): array
    {
        return [
            ['bytes' => $this->jpeg(800, 1000), 'kind' => BookPhotoKind::Cover],
            ['bytes' => $this->jpeg(800, 1000), 'kind' => BookPhotoKind::Imprint],
        ];
    }

    private function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 120, 60));
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }
}

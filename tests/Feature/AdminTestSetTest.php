<?php

namespace Tests\Feature;

use App\Mcp\Servers\KitobiyServer;
use App\Mcp\Tools\TestSetReportTool;
use App\Models\User;
use App\Services\BookReading\Claude;
use App\Services\BookReading\TestSetCollector;
use App\Services\BookReading\TestSetQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Fakes\FakeClaude;
use Tests\TestCase;

class AdminTestSetTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->admin = User::factory()->superAdmin()->create();
    }

    public function test_the_page_is_for_super_admins_only_and_in_the_admin_menu(): void
    {
        $this->actingAs(User::factory()->create())->get(route('admin.test-set'))->assertForbidden();

        $this->actingAs($this->admin)->get(route('admin.test-set'))
            ->assertOk()
            ->assertSee(__('Reading test'))
            ->assertSee(route('admin.test-set'));
    }

    public function test_test_mode_is_turned_on_and_testers_are_chosen_by_email(): void
    {
        $maryam = User::factory()->create(['name' => 'Maryam', 'email' => 'maryam@example.com']);
        $collector = app(TestSetCollector::class);

        $page = Livewire::actingAs($this->admin)->test('pages::admin.test-set')
            ->set('enabled', true)
            ->set('testerEmail', 'nobody@example.com')
            ->call('addTester')
            ->assertHasErrors('testerEmail')
            ->set('testerEmail', 'maryam@example.com')
            ->call('addTester')
            ->assertHasNoErrors()
            ->assertSee('Maryam')
            ->assertSee(__('Telegram not connected'));

        $this->assertTrue($collector->allows($maryam));

        $page->set('enabled', false);
        $this->assertFalse($collector->allows($maryam), 'Turning test mode off stops testers.');

        $page->set('enabled', true)->call('removeTester', $maryam->id)->assertDontSee('maryam@example.com');
        $this->assertFalse($collector->allows($maryam));
    }

    public function test_a_reading_is_queued_run_by_the_scheduler_and_its_report_shown(): void
    {
        $this->collectBook('01', ['title' => "O'tkan kunlar", 'authors' => ['Abdulla Qodiriy']]);
        $this->app->instance(Claude::class, new FakeClaude([FakeClaude::bookAnswer(), FakeClaude::bookAnswer()]));

        Livewire::actingAs($this->admin)->test('pages::admin.test-set')
            ->set('runs', ['claude-haiku-5-5', 'claude-opus-5-5'])
            ->call('startReading')
            ->assertHasNoErrors()
            ->assertSee(__('Waiting for the server to start (within a minute)…'))
            ->call('startReading')
            ->assertHasErrors('runs');

        $this->artisan('kitobiy:run-test-set')->assertSuccessful();
        $this->artisan('kitobiy:run-test-set')->expectsOutput('No reading requested.');

        $this->assertSame('finished', app(TestSetQueue::class)->status()['state']);
        $this->assertSame(2, app(TestSetQueue::class)->status()['done']);

        Livewire::actingAs($this->admin)->test('pages::admin.test-set')
            ->assertSee(__('Report'))
            ->assertSee('claude-haiku-5-5')
            ->assertSee('claude-opus-5-5')
            ->assertSee("O'tkan kunlar")
            ->assertSee('100%');
    }

    public function test_nothing_is_queued_without_books(): void
    {
        $this->app->instance(Claude::class, new FakeClaude);

        Livewire::actingAs($this->admin)->test('pages::admin.test-set')
            ->call('startReading')
            ->assertHasErrors('runs');

        $this->assertNull(app(TestSetQueue::class)->status());
    }

    public function test_collected_books_can_be_deleted(): void
    {
        $this->collectBook('01', []);

        Livewire::actingAs($this->admin)->test('pages::admin.test-set')
            ->assertSee(__('Books collected: :count', ['count' => 1]))
            ->call('clearBooks')
            ->assertSee(__('Books collected: :count', ['count' => 0]));
    }

    public function test_claude_reads_the_report_through_mcp_without_user_data(): void
    {
        $maryam = User::factory()->create(['email' => 'maryam@example.com']);
        app(TestSetCollector::class)->saveSettings(true, [$maryam->id]);
        $this->collectBook('01', ['title' => "O'tkan kunlar"]);
        $this->app->instance(Claude::class, new FakeClaude([FakeClaude::bookAnswer()]));
        app(TestSetQueue::class)->request(['site setup'], null, $this->admin->email);
        app(TestSetQueue::class)->runWaiting();

        KitobiyServer::tool(TestSetReportTool::class)
            ->assertOk()
            ->assertSee(['"test_mode_on":true', '"books_collected":1', '"state":"finished"', '"title":"O\'tkan kunlar"', '"photo_kinds"'])
            ->assertDontSee(['maryam@example.com', $this->admin->email, '"reading"']);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function collectBook(string $number, array $details): void
    {
        $image = imagecreatetruecolor(600, 800);
        ob_start();
        imagejpeg($image);
        Storage::disk('local')->put("test-set/{$number}/photo-000000000001.jpg", (string) ob_get_clean());
        Storage::disk('local')->put("test-set/{$number}/expected.json", json_encode($details));
    }
}

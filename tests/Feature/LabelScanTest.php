<?php

namespace Tests\Feature;

use App\Enums\CopyStatus;
use App\Enums\LibraryRole;
use App\Models\Copy;
use App\Models\Library;
use App\Models\Loan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LabelScanTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Library $library;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->library = Library::factory()->ownedBy($this->owner)->create();
    }

    public function test_a_scanned_label_or_typed_code_finds_the_book(): void
    {
        $copy = Copy::factory()->for($this->library)->create(['short_code' => '0A1B1C2']);

        $this->assertTrue($copy->is(Copy::findByScan($copy->foundPageUrl())));
        $this->assertTrue($copy->is(Copy::findByScan(strtoupper($copy->foundPageUrl()))));
        $this->assertTrue($copy->is(Copy::findByScan('https://kitobiy.uz/c/'.$copy->public_id.'?ref=label')));
        $this->assertTrue($copy->is(Copy::findByScan('kitobiy.uz/t/oa1b1c2')));
        $this->assertTrue($copy->is(Copy::findByScan(' 0a1b-1c2 ')));
        $this->assertNull(Copy::findByScan('https://example.com/something-else'));
        $this->assertNull(Copy::findByScan('9789943000000'));
    }

    public function test_the_page_is_for_members_and_listed_in_the_menu(): void
    {
        $this->actingAs($this->owner)->get(route('library.scan'))
            ->assertOk()
            ->assertSee(__('Scan labels'))
            ->assertSee(route('library.scan'));

        auth()->logout();
        $this->get(route('library.scan'))->assertRedirect(route('login'));
    }

    public function test_find_opens_the_book(): void
    {
        $copy = Copy::factory()->for($this->library)->create();

        Livewire::actingAs($this->owner)->test('pages::library.scan')
            ->call('scan', $copy->foundPageUrl())
            ->assertRedirect(route('books.show', $copy));
    }

    public function test_books_of_other_libraries_are_never_touched(): void
    {
        $stranger = Copy::factory()->create();
        Loan::factory()->for($stranger)->create();

        Livewire::actingAs($this->owner)->test('pages::library.scan')
            ->set('mode', 'return')
            ->call('scan', $stranger->foundPageUrl())
            ->assertSee(__('This book is not in this library.'))
            ->assertNoRedirect();

        $this->assertNotNull($stranger->activeLoan());
    }

    public function test_unknown_codes_are_reported(): void
    {
        Livewire::actingAs($this->owner)->test('pages::library.scan')
            ->set('typedCode', 'ZZZZZZZ')
            ->call('scanTyped')
            ->assertSee(__('No book has this code.'))
            ->assertSet('typedCode', '');
    }

    public function test_take_back_marks_scanned_books_returned(): void
    {
        $lent = Copy::factory()->for($this->library)->create();
        $loan = Loan::factory()->for($lent)->create(['borrower_name' => 'Aziz', 'borrower_phone' => '+998901234567']);
        $onShelf = Copy::factory()->for($this->library)->create();

        Livewire::actingAs($this->owner)->test('pages::library.scan')
            ->set('mode', 'return')
            ->call('scan', $lent->foundPageUrl())
            ->call('scan', $onShelf->short_code)
            ->assertSee(__('Returned by :name.', ['name' => 'Aziz']))
            ->assertSee(__('This book was not lent out.'));

        $loan->refresh();
        $this->assertNotNull($loan->returned_at);
        $this->assertNull($loan->borrower_phone);
    }

    public function test_lend_gives_each_scanned_book_to_the_same_person(): void
    {
        [$first, $second] = Copy::factory()->for($this->library)->count(2)->create();
        $lost = Copy::factory()->for($this->library)->create(['status' => CopyStatus::Lost]);

        $page = Livewire::actingAs($this->owner)->test('pages::library.scan')
            ->set('mode', 'lend')
            ->call('scan', $first->foundPageUrl())
            ->assertHasErrors('borrowerName');

        $this->assertNull($first->activeLoan());

        $page->set('borrowerName', 'Dilnoza')
            ->set('dueOn', now(Loan::TIMEZONE)->addWeek()->toDateString())
            ->call('scan', $first->foundPageUrl())
            ->call('scan', $second->foundPageUrl())
            ->call('scan', $first->foundPageUrl())
            ->call('scan', $lost->foundPageUrl())
            ->assertSee(__('Already lent to :name.', ['name' => 'Dilnoza']))
            ->assertSee(__('This book cannot be lent now.'));

        $this->assertSame('Dilnoza', $first->activeLoan()?->borrower_name);
        $this->assertSame('Dilnoza', $second->activeLoan()?->borrower_name);
        $this->assertSame(1, $first->loans()->count());
        $this->assertNull($lost->activeLoan());
    }

    public function test_check_shelves_lists_books_not_scanned_yet(): void
    {
        [$scanned, $missing] = Copy::factory()->for($this->library)->count(2)->create();
        $lent = Copy::factory()->for($this->library)->create();
        Loan::factory()->for($lent)->create(['borrower_name' => 'Aziz']);
        $lost = Copy::factory()->for($this->library)->create(['status' => CopyStatus::Lost]);

        $page = Livewire::actingAs($this->owner)->test('pages::library.scan')
            ->set('mode', 'stock')
            ->call('scan', $scanned->foundPageUrl())
            ->call('scan', $scanned->foundPageUrl())
            ->call('scan', $lost->foundPageUrl())
            ->assertSee(__(':seen of :expected books found', ['seen' => 1, 'expected' => 2]))
            ->assertSee($missing->shortBookId())
            ->assertDontSee($scanned->shortBookId())
            ->assertSee(__('Marked as lost, but it is here. Open it to change that.'));

        $this->assertSame(CopyStatus::Lost, $lost->fresh()->status);

        Livewire::actingAs($this->owner)->test('pages::library.scan')
            ->set('mode', 'stock')
            ->assertSee(__(':seen of :expected books found', ['seen' => 1, 'expected' => 2]))
            ->call('restartStockTake')
            ->assertSee(__(':seen of :expected books found', ['seen' => 0, 'expected' => 2]));
    }

    public function test_viewers_can_only_find(): void
    {
        $viewer = User::factory()->create();
        $this->library->members()->attach($viewer, ['role' => LibraryRole::Viewer->value]);
        $copy = Copy::factory()->for($this->library)->create();
        $loan = Loan::factory()->for($copy)->create();

        Livewire::actingAs($viewer)->test('pages::library.scan')
            ->assertDontSee(__('Take back'))
            ->set('mode', 'return')
            ->assertSet('mode', 'find')
            ->call('scan', $copy->foundPageUrl())
            ->assertRedirect(route('books.show', $copy));

        $this->assertNull($loan->fresh()->returned_at);
    }
}

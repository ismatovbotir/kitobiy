<?php

namespace Tests\Feature;

use App\Enums\LibraryRole;
use App\Models\Copy;
use App\Models\Library;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BookCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_book_gets_its_own_code(): void
    {
        $codes = Copy::factory()->count(30)->create()->pluck('short_code');

        $this->assertCount(30, $codes->unique());
        $codes->each(fn (string $code) => $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{7}$/', $code));
    }

    public function test_typed_codes_forgive_case_spaces_and_look_alike_letters(): void
    {
        $this->assertSame('0A1B1C2', Copy::normalizeShortCode(' oa1-b l c2 '));
        $this->assertSame('01K2M3N', Copy::normalizeShortCode('OIK 2M3N'));
        $this->assertNull(Copy::normalizeShortCode('ABC'));
        $this->assertNull(Copy::normalizeShortCode('ABCDEFU'));
    }

    public function test_a_finder_types_the_code_and_reaches_the_books_page(): void
    {
        $copy = Copy::factory()->create(['short_code' => '0A1B1C2']);

        $this->get(route('copies.lookup'))->assertOk()->assertSee(__('Found a book?'));

        Livewire::test('pages::copies.lookup')
            ->set('code', 'oa1b lc2')
            ->call('open')
            ->assertRedirect(route('copies.found', $copy->public_id));
    }

    public function test_the_code_in_the_address_opens_the_book_directly(): void
    {
        $copy = Copy::factory()->create(['short_code' => '0A1B1C2']);

        $this->get('/t/0a1b1c2')->assertRedirect(route('copies.found', $copy->public_id));
        $this->get('/t/ZZZZZZZ')->assertOk()->assertSee(__('No book has this code. Check the letters and digits on the label.'));
    }

    public function test_tries_are_limited_so_codes_cannot_be_guessed(): void
    {
        $page = Livewire::test('pages::copies.lookup');

        for ($try = 0; $try < 10; $try++) {
            $page->set('code', 'ZZZZZZZ')->call('open')->assertHasErrors('code');
        }

        $copy = Copy::factory()->create();

        $page->set('code', $copy->short_code)
            ->call('open')
            ->assertHasErrors('code')
            ->assertSee(__('Too many tries. Please wait a minute.'))
            ->assertNoRedirect();
    }

    public function test_members_of_the_library_are_offered_their_own_book_page(): void
    {
        $member = User::factory()->create();
        $copy = Copy::factory()->for(Library::factory()->withMember($member, LibraryRole::Viewer))->create();

        $this->actingAs($member)->get($copy->foundPageUrl())
            ->assertOk()
            ->assertSee(__('This book is in your library.'))
            ->assertSee(route('books.show', $copy));

        $this->actingAs(User::factory()->create())->get($copy->foundPageUrl())
            ->assertOk()
            ->assertDontSee(__('This book is in your library.'));

        auth()->logout();
        $this->get($copy->foundPageUrl())->assertOk()->assertDontSee(__('This book is in your library.'));
    }
}

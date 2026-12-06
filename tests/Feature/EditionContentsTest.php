<?php

namespace Tests\Feature;

use App\Enums\ContributorRole;
use App\Enums\EditionSource;
use App\Enums\LibraryRole;
use App\Models\Author;
use App\Models\Copy;
use App\Models\Edition;
use App\Models\Library;
use App\Models\Publisher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class EditionContentsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Library $library;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->library = Library::factory()->ownedBy($this->user)->create();
    }

    public function test_a_member_lists_the_works_of_a_collection_under_headings(): void
    {
        $copy = Copy::factory()->for($this->library)->create();

        $this->contentsOf($copy)
            ->call('edit')
            ->set('rows.0.title', 'Mehrobdan chayon')
            ->set('rows.0.authors', 'Abdulla Qodiriy')
            ->set('rows.0.page', '5')
            ->call('addRow', true)
            ->set('rows.1.title', 'Hikoyalar')
            ->call('addRow')
            ->set('rows.2.title', 'Jinlar bazmi')
            ->set('rows.2.authors', 'Abdulla Qodiriy')
            ->set('rows.2.translators', 'Ivan Petrov, Anna Ivanova')
            ->set('rows.2.page', 'XII')
            ->call('addRow')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('editing', false)
            ->assertSee('Hikoyalar')
            ->assertSee('Jinlar bazmi');

        $contents = $copy->edition->contents()->with('contributors')->get();

        $this->assertSame(['Mehrobdan chayon', 'Jinlar bazmi'], $contents->pluck('title')->all());
        $this->assertSame([null, 'Hikoyalar'], $contents->pluck('section')->all());
        $this->assertSame(['5', 'XII'], $contents->pluck('page')->all());
        $this->assertSame(1, Author::where('name', 'Abdulla Qodiriy')->count());
        $this->assertSame(
            ['Ivan Petrov', 'Anna Ivanova'],
            $contents[1]->contributors->where('pivot.role', ContributorRole::Translator->value)->pluck('name')->values()->all(),
        );
    }

    public function test_editing_shows_the_saved_rows_and_rows_can_be_moved_and_removed(): void
    {
        $copy = Copy::factory()->for($this->library)->create();
        $copy->edition->replaceContents([
            $this->item('First', section: 'Part one', authors: 'Erkin Vohidov'),
            $this->item('Second', section: 'Part one'),
        ]);

        $page = $this->contentsOf($copy)->call('edit');

        $this->assertSame(['Part one', 'First', 'Second'], array_column($page->get('rows'), 'title'));
        $this->assertSame('Erkin Vohidov', $page->get('rows.1.authors'));

        $page->call('moveRow', 2, -1)->call('removeRow', 0)->call('save')->assertHasNoErrors();

        $this->assertSame(['Second', 'First'], $copy->edition->contents()->pluck('title')->all());
        $this->assertSame([null, null], $copy->edition->contents()->pluck('section')->all());
    }

    public function test_a_work_needs_a_title_when_other_fields_are_filled(): void
    {
        $copy = Copy::factory()->for($this->library)->create();

        $this->contentsOf($copy)
            ->call('edit')
            ->set('rows.0.authors', 'Cho‘lpon')
            ->call('save')
            ->assertHasErrors('rows.0.title');

        $this->assertSame(0, $copy->edition->contents()->count());
    }

    public function test_contents_of_a_shared_edition_can_be_added_once_but_not_changed(): void
    {
        $edition = Edition::factory()->create();
        $copy = Copy::factory()->for($this->library)->for($edition)->create();
        Copy::factory()->for($edition)->create();

        $this->contentsOf($copy)->assertSee(__('Add contents'))->call('edit')->set('rows.0.title', 'Ufq')->call('save')->assertHasNoErrors();
        $this->assertSame(['Ufq'], $edition->contents()->pluck('title')->all());

        $this->contentsOf($copy)->assertDontSee(__('Edit contents'))->call('edit')->assertForbidden();
    }

    public function test_viewers_and_readers_of_a_publishers_book_cannot_edit_contents(): void
    {
        $viewer = User::factory()->create();
        $copy = Copy::factory()->for(Library::factory()->withMember($viewer, LibraryRole::Viewer))->create();

        Livewire::actingAs($viewer)
            ->test('edition-contents', ['edition' => $copy->edition, 'copyId' => $copy->id])
            ->call('edit')
            ->assertForbidden();

        $publisherBook = Edition::factory()->create(['source' => EditionSource::Publisher, 'publisher_id' => Publisher::factory()]);
        $ownCopy = Copy::factory()->for($this->library)->for($publisherBook)->create();

        $this->contentsOf($ownCopy)->call('edit')->assertForbidden();
    }

    public function test_a_copy_of_another_edition_does_not_open_editing(): void
    {
        $copy = Copy::factory()->for($this->library)->create();
        $otherEdition = Edition::factory()->create();

        Livewire::actingAs($this->user)
            ->test('edition-contents', ['edition' => $otherEdition, 'copyId' => $copy->id])
            ->call('edit')
            ->assertForbidden();
    }

    public function test_a_publisher_edits_the_contents_of_its_own_book_only(): void
    {
        $member = User::factory()->create();
        $publisher = Publisher::factory()->withMember($member)->create();
        $edition = Edition::factory()->create(['source' => EditionSource::Publisher, 'publisher_id' => $publisher->id]);

        Livewire::actingAs($member)
            ->test('pages::publisher.book', ['publisher' => $publisher, 'edition' => $edition])
            ->assertSee(__('Add contents'));

        Livewire::actingAs($member)
            ->test('edition-contents', ['edition' => $edition, 'publisherId' => $publisher->id])
            ->call('edit')
            ->set('rows.0.title', 'Kecha va kunduz')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['Kecha va kunduz'], $edition->contents()->pluck('title')->all());

        $someoneElses = Edition::factory()->create();

        Livewire::actingAs($member)
            ->test('edition-contents', ['edition' => $someoneElses, 'publisherId' => $publisher->id])
            ->call('edit')
            ->assertForbidden();
    }

    public function test_typed_in_people_removed_from_the_contents_are_deleted_but_people_still_named_stay(): void
    {
        $edition = Edition::factory()->create();
        $edition->syncAuthorNames('Oybek');
        $edition->replaceContents([$this->item('Navoiy', authors: 'Oybek, Oybeek')]);
        $verified = Author::factory()->create(['name' => 'Alisher Navoiy', 'is_verified' => true]);
        $edition->replaceContents([$this->item('Navoiy', authors: 'Oybek, Oybeek, Alisher Navoiy')]);

        $edition->replaceContents([$this->item('Navoiy')]);

        $this->assertDatabaseMissing('authors', ['name' => 'Oybeek']);
        $this->assertDatabaseHas('authors', ['name' => 'Oybek']);
        $this->assertModelExists($verified);
    }

    public function test_a_person_named_only_in_contents_is_kept_when_removed_from_the_book_itself(): void
    {
        $edition = Edition::factory()->create();
        $edition->syncAuthorNames('Hamid Olimjon');
        $edition->replaceContents([$this->item('O‘rik gullaganda', authors: 'Hamid Olimjon')]);

        $edition->syncAuthorNames('Zulfiya');

        $person = Author::where('name', 'Hamid Olimjon')->sole();
        $this->assertTrue($person->isUsed());
        $this->assertSame(1, $person->contents()->count());
    }

    public function test_merging_people_moves_their_works_in_contents(): void
    {
        $edition = Edition::factory()->create();
        $edition->replaceContents([$this->item('Kuz', authors: 'Abdulhamid Sulaymon'), $this->item('Bahor', authors: 'Cho‘lpon, Abdulhamid Sulaymon')]);
        $duplicate = Author::where('name', 'Abdulhamid Sulaymon')->sole();
        $target = Author::where('name', 'Cho‘lpon')->sole();

        $duplicate->mergeInto($target);

        $this->assertModelMissing($duplicate);
        $this->assertSame(['Bahor', 'Kuz'], $target->contents()->orderBy('title')->pluck('title')->all());
    }

    public function test_library_search_and_person_filter_find_a_book_by_a_work_inside_it(): void
    {
        $collection = Copy::factory()->for($this->library)->create();
        Copy::factory()->for($this->library)->create();
        $collection->edition->replaceContents([$this->item('Shum bola', authors: 'G‘afur G‘ulom')]);
        $person = Author::where('name', 'G‘afur G‘ulom')->sole();

        $this->assertSame([$collection->id], $this->library->copies()->matching('shum bola')->pluck('id')->all());
        $this->assertSame([$collection->id], $this->library->copies()->matching('G‘afur')->pluck('id')->all());

        Livewire::actingAs($this->user)
            ->test('pages::books.index')
            ->set('person', (string) $person->id)
            ->assertSee($collection->edition->title);
    }

    public function test_the_public_book_page_lists_contents_and_people_get_a_page_with_their_works(): void
    {
        $edition = Edition::factory()->create(['title' => 'Tanlangan asarlar']);
        $edition->replaceContents([$this->item('Sarob', section: 'Romanlar', authors: 'Abdulla Qahhor')]);
        $person = Author::where('name', 'Abdulla Qahhor')->sole();

        $this->assertTrue($person->isPubliclyListed());

        $this->get($edition->publicUrl())
            ->assertOk()
            ->assertSee('Romanlar')
            ->assertSee('Sarob')
            ->assertSee($person->publicUrl(), false);

        $this->get($person->publicUrl())
            ->assertOk()
            ->assertSee('Sarob')
            ->assertSee('Tanlangan asarlar');

        $this->get(route('catalog.index', ['q' => 'sarob']))->assertOk()->assertSee('Tanlangan asarlar');
    }

    public function test_works_in_a_hidden_book_do_not_make_a_person_public(): void
    {
        $edition = Edition::factory()->create(['hidden_from_catalog' => true]);
        $edition->replaceContents([$this->item('Sarob', authors: 'Abdulla Qahhor')]);

        $person = Author::where('name', 'Abdulla Qahhor')->sole();

        $this->assertFalse($person->isPubliclyListed());
        $this->get($person->publicUrl())->assertNotFound();
    }

    private function contentsOf(Copy $copy): Testable
    {
        return Livewire::actingAs($this->user)->test('edition-contents', ['edition' => $copy->edition, 'copyId' => $copy->id]);
    }

    /**
     * @return array{section: ?string, title: string, page: ?string, people: array<string, string>}
     */
    private function item(string $title, ?string $section = null, string $authors = ''): array
    {
        return ['section' => $section, 'title' => $title, 'page' => null, 'people' => [ContributorRole::Author->value => $authors]];
    }
}

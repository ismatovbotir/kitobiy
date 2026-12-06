<?php

use App\Enums\ContributorRole;
use App\Models\Copy;
use App\Models\Edition;
use App\Models\EditionContent;
use App\Models\Publisher;
use App\Support\Concerns\SuggestsContributorNames;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A book's table of contents: the works inside it (stories, poems, novels of a
 * collection), shown to everyone who sees the book and edited row by row.
 * Opened from a library copy (CopyPolicy::updateContents) or from the
 * publisher's own book form (only for that publisher's editions).
 */
new class extends Component
{
    use SuggestsContributorNames;

    /** Rows a table of contents may have, headings included. */
    public const MAX_ROWS = 300;

    public Edition $edition;

    #[Locked]
    public ?int $copyId = null;

    #[Locked]
    public ?int $publisherId = null;

    public bool $editing = false;

    public bool $saved = false;

    /** @var list<array{key: string, heading: bool, title: string, authors: string, translators: string, page: string}> */
    public array $rows = [];

    /**
     * @return Collection<int, EditionContent>
     */
    #[Computed]
    public function contents(): Collection
    {
        return $this->edition->contents()->with('contributors')->get();
    }

    #[Computed]
    public function canEdit(): bool
    {
        $user = auth()->user();

        if ($this->publisherId !== null) {
            $publisher = Publisher::find($this->publisherId);

            return $publisher !== null
                && $this->edition->publisher_id === $publisher->id
                && $user->can('manageBooks', $publisher);
        }

        $copy = $this->copyId !== null ? Copy::find($this->copyId) : null;

        return $copy !== null
            && $copy->edition_id === $this->edition->id
            && $user->can('updateContents', $copy);
    }

    public function edit(): void
    {
        abort_unless($this->canEdit, 403);

        $section = null;
        $this->rows = [];

        foreach ($this->contents as $content) {
            if ($content->section !== $section) {
                $section = $content->section;
                $this->rows[] = $this->newRow(heading: true, title: (string) $section);
            }

            $this->rows[] = $this->newRow(
                title: $content->title,
                authors: $this->namesInRole($content, ContributorRole::Author),
                translators: $this->namesInRole($content, ContributorRole::Translator),
                page: (string) $content->page,
            );
        }

        if ($this->rows === []) {
            $this->rows[] = $this->newRow();
        }

        $this->saved = false;
        $this->editing = true;
    }

    public function cancel(): void
    {
        $this->reset('editing', 'rows');
        $this->resetErrorBag();
    }

    public function addRow(bool $heading = false): void
    {
        if (count($this->rows) < self::MAX_ROWS) {
            $this->rows[] = $this->newRow(heading: $heading);
        }
    }

    public function removeRow(int $index): void
    {
        unset($this->rows[$index]);
        $this->rows = array_values($this->rows);
        $this->resetErrorBag();
    }

    public function moveRow(int $index, int $step): void
    {
        $target = $index + $step;

        if (! isset($this->rows[$index], $this->rows[$target])) {
            return;
        }

        [$this->rows[$index], $this->rows[$target]] = [$this->rows[$target], $this->rows[$index]];
        $this->resetErrorBag();
    }

    public function save(): void
    {
        abort_unless($this->canEdit, 403);

        $this->validate([
            'rows' => ['array', 'max:'.self::MAX_ROWS],
            'rows.*.heading' => ['boolean'],
            'rows.*.title' => ['nullable', 'string', 'max:255', 'required_with:rows.*.authors,rows.*.translators,rows.*.page'],
            'rows.*.authors' => ['nullable', 'string', 'max:500'],
            'rows.*.translators' => ['nullable', 'string', 'max:500'],
            'rows.*.page' => ['nullable', 'string', 'max:16'],
        ], attributes: [
            'rows.*.title' => __('Title'),
            'rows.*.authors' => __('Authors'),
            'rows.*.translators' => __('Translators'),
            'rows.*.page' => __('Page'),
        ]);

        $section = null;
        $items = [];

        foreach ($this->rows as $row) {
            $title = trim($row['title']);

            if ($row['heading']) {
                $section = $title !== '' ? $title : null;

                continue;
            }

            if ($title === '') {
                continue;
            }

            $items[] = [
                'section' => $section,
                'title' => $title,
                'page' => trim($row['page']) ?: null,
                'people' => [
                    ContributorRole::Author->value => $row['authors'],
                    ContributorRole::Translator->value => $row['translators'],
                ],
            ];
        }

        $this->edition->replaceContents($items);

        $this->reset('editing', 'rows');
        $this->saved = true;
        unset($this->contents, $this->canEdit);
    }

    /**
     * @return array{key: string, heading: bool, title: string, authors: string, translators: string, page: string}
     */
    private function newRow(bool $heading = false, string $title = '', string $authors = '', string $translators = '', string $page = ''): array
    {
        return ['key' => Str::random(8), 'heading' => $heading, 'title' => $title, 'authors' => $authors, 'translators' => $translators, 'page' => $page];
    }

    private function namesInRole(EditionContent $content, ContributorRole $role): string
    {
        return $content->contributors
            ->filter(fn ($person): bool => $person->pivot->role === $role->value)
            ->pluck('name')
            ->join(', ');
    }
};
?>

<div>
    @if ($editing)
        <form wire:submit="save" class="space-y-4 rounded-xl border border-ink/10 bg-white p-4 sm:p-6">
            <div>
                <h2 class="font-serif text-xl font-semibold">{{ __('Contents') }}</h2>
                <p class="mt-1 text-sm text-ink-soft">{{ __('The works inside the book: novels, stories, poems. Add a heading when the book groups them, e.g. “Stories”.') }}</p>
            </div>

            <ol class="space-y-3">
                @foreach ($rows as $index => $row)
                    <li wire:key="contents-row-{{ $row['key'] }}" class="rounded-lg border border-ink/10 p-3 {{ $row['heading'] ? 'bg-paper' : '' }}">
                        <div class="flex items-start gap-2">
                            <div class="min-w-0 flex-1 space-y-2">
                                @if ($row['heading'])
                                    <label for="contents-{{ $row['key'] }}-title" class="form-label">{{ __('Heading') }}</label>
                                    <input wire:model="rows.{{ $index }}.title" id="contents-{{ $row['key'] }}-title" type="text" maxlength="255" class="form-input font-medium">
                                @else
                                    <div class="flex gap-2">
                                        <div class="min-w-0 flex-1">
                                            <label for="contents-{{ $row['key'] }}-title" class="form-label">{{ __('Title') }}</label>
                                            <input wire:model="rows.{{ $index }}.title" id="contents-{{ $row['key'] }}-title" type="text" maxlength="255" class="form-input">
                                        </div>
                                        <div class="w-20 shrink-0">
                                            <label for="contents-{{ $row['key'] }}-page" class="form-label">{{ __('Page') }}</label>
                                            <input wire:model="rows.{{ $index }}.page" id="contents-{{ $row['key'] }}-page" type="text" maxlength="16" class="form-input">
                                        </div>
                                    </div>
                                    <div class="grid gap-2 sm:grid-cols-2">
                                        <div>
                                            <label for="contents-{{ $row['key'] }}-authors" class="form-label">{{ __('Authors') }}</label>
                                            <x-people-input id="contents-{{ $row['key'] }}-authors" wire:model="rows.{{ $index }}.authors" />
                                        </div>
                                        <div>
                                            <label for="contents-{{ $row['key'] }}-translators" class="form-label">{{ __('Translators') }}</label>
                                            <x-people-input id="contents-{{ $row['key'] }}-translators" wire:model="rows.{{ $index }}.translators" />
                                        </div>
                                    </div>
                                @endif
                                @error('rows.'.$index.'.title') <p class="form-error">{{ $message }}</p> @enderror
                                @error('rows.'.$index.'.authors') <p class="form-error">{{ $message }}</p> @enderror
                                @error('rows.'.$index.'.translators') <p class="form-error">{{ $message }}</p> @enderror
                                @error('rows.'.$index.'.page') <p class="form-error">{{ $message }}</p> @enderror
                            </div>
                            <div class="flex shrink-0 flex-col items-center pt-6 text-ink-soft">
                                <button type="button" wire:click="moveRow({{ $index }}, -1)" @disabled($loop->first) class="flex size-8 items-center justify-center rounded hover:bg-paper hover:text-ink disabled:opacity-30" aria-label="{{ __('Move up') }}">↑</button>
                                <button type="button" wire:click="moveRow({{ $index }}, 1)" @disabled($loop->last) class="flex size-8 items-center justify-center rounded hover:bg-paper hover:text-ink disabled:opacity-30" aria-label="{{ __('Move down') }}">↓</button>
                                <button type="button" wire:click="removeRow({{ $index }})" class="flex size-8 items-center justify-center rounded hover:bg-red-50 hover:text-red-700" aria-label="{{ __('Delete') }}">✕</button>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ol>
            @error('rows') <p class="form-error">{{ $message }}</p> @enderror

            @if (count($rows) < $this::MAX_ROWS)
                <div class="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                    <button type="button" wire:click="addRow" class="link">+ {{ __('Add a work') }}</button>
                    <button type="button" wire:click="addRow(true)" class="link">+ {{ __('Add a heading') }}</button>
                </div>
            @endif

            <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                <button type="submit" class="btn-primary sm:w-auto" wire:loading.attr="disabled" wire:target="save">{{ __('Save') }}</button>
                <button type="button" wire:click="cancel" class="text-sm text-ink-soft hover:text-ink">{{ __('Cancel') }}</button>
            </div>
        </form>
    @elseif ($this->contents->isNotEmpty() || $this->canEdit)
        <section class="rounded-xl border border-ink/10 bg-white p-4 sm:p-6">
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                <h2 class="font-serif text-xl font-semibold">{{ __('Contents') }}</h2>
                @if ($this->canEdit)
                    <button type="button" wire:click="edit" class="link text-sm">{{ $this->contents->isEmpty() ? __('Add contents') : __('Edit contents') }}</button>
                @endif
            </div>
            @if ($saved)
                <p class="mt-2 text-sm text-green-800">{{ __('Changes saved.') }}</p>
            @endif
            @if ($this->contents->isEmpty())
                <p class="mt-2 text-sm text-ink-soft">{{ __('Is this a collection? List the works inside it, so each one can be found by its title and author.') }}</p>
            @else
                <x-contents-list :contents="$this->contents" class="mt-2" />
            @endif
        </section>
    @endif
</div>

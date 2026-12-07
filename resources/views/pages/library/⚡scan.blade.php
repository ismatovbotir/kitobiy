<?php

use App\Enums\CopyStatus;
use App\Models\Copy;
use App\Models\Library;
use App\Models\Loan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Scan the QR codes on this library's labels (or type a Book ID) to find a
 * book, take returned books back, lend several books to one person, or check
 * the shelves. Books of other libraries are never touched. Stock-taking is kept
 * in the session, so it survives a reload but not a new login.
 */
new class extends Component
{
    public const MODES = ['find', 'return', 'lend', 'stock'];

    /** How many recent scans are listed under the camera. */
    public const MAX_RESULTS_SHOWN = 30;

    /** How many unseen books the stock-take lists. */
    public const MAX_MISSING_SHOWN = 100;

    public string $mode = 'find';

    public string $typedCode = '';

    public string $borrowerName = '';

    public string $borrowerPhone = '';

    public string $dueOn = '';

    /** @var list<array{title: string, message: string, tone: string, url: ?string}> */
    public array $results = [];

    public function mount(): void
    {
        $this->authorize('view', $this->library);
    }

    #[Computed]
    public function library(): Library
    {
        return auth()->user()->libraryOrCreateDefault();
    }

    #[Computed]
    public function canEditBooks(): bool
    {
        return $this->library->roleOf(auth()->user())?->canEditBooks() ?? false;
    }

    public function updatedMode(): void
    {
        if (! in_array($this->mode, self::MODES, true) || ($this->mode !== 'find' && ! $this->canEditBooks)) {
            $this->mode = 'find';
        }

        $this->results = [];
        $this->resetErrorBag();
    }

    public function scanTyped(): void
    {
        $this->validate(['typedCode' => ['required', 'string', 'max:200']]);

        $this->scan($this->typedCode);

        $this->reset('typedCode');
    }

    /**
     * Called by the camera for every label it reads, and by the typed Book ID.
     */
    public function scan(string $scanned): void
    {
        $copy = Copy::findByScan(mb_substr($scanned, 0, 200));

        if ($copy === null) {
            $this->addResult('', __('No book has this code.'), 'error');

            return;
        }

        if ($copy->library_id !== $this->library->id) {
            $this->addResult('', __('This book is not in this library.'), 'error');

            return;
        }

        if ($this->mode !== 'find' && ! $this->canEditBooks) {
            $this->mode = 'find';
        }

        match ($this->mode) {
            'return' => $this->takeBack($copy),
            'lend' => $this->lend($copy),
            'stock' => $this->checkOnShelf($copy),
            default => $this->redirectRoute('books.show', $copy, navigate: true),
        };
    }

    private function takeBack(Copy $copy): void
    {
        $loan = $copy->activeLoan();

        if ($loan === null) {
            $this->addResult($copy->edition->title, __('This book was not lent out.'), 'warning', $copy);

            return;
        }

        $this->authorize('update', $copy);
        $loan->markReturned();

        $this->addResult($copy->edition->title, __('Returned by :name.', ['name' => $loan->borrower_name]), 'success', $copy);
    }

    private function lend(Copy $copy): void
    {
        $validated = $this->validate([
            'borrowerName' => ['required', 'string', 'max:255'],
            'borrowerPhone' => ['nullable', 'string', 'max:40'],
            'dueOn' => ['nullable', 'date', 'after_or_equal:'.now(Loan::TIMEZONE)->toDateString()],
        ]);

        if ($activeLoan = $copy->activeLoan()) {
            $this->addResult($copy->edition->title, __('Already lent to :name.', ['name' => $activeLoan->borrower_name]), 'warning', $copy);

            return;
        }

        if (auth()->user()->cannot('lend', $copy)) {
            $this->addResult($copy->edition->title, __('This book cannot be lent now.'), 'error', $copy);

            return;
        }

        $copy->pendingLoanLink()?->cancelLink();
        $copy->lendToPerson(
            auth()->user(),
            trim($validated['borrowerName']),
            trim((string) $validated['borrowerPhone']) ?: null,
            $validated['dueOn'] ?: null,
        );

        $this->addResult($copy->edition->title, __('Lent to :name.', ['name' => trim($validated['borrowerName'])]), 'success', $copy);
    }

    private function checkOnShelf(Copy $copy): void
    {
        $seen = $this->seenIds();

        if (! in_array($copy->id, $seen, true)) {
            session()->put($this->stockTakeKey(), [...$seen, $copy->id]);
            unset($this->stockTake);
        }

        [$message, $tone] = match (true) {
            $copy->isLost() => [__('Marked as lost, but it is here. Open it to change that.'), 'warning'],
            ($loan = $copy->activeLoan()) !== null => [__('Marked as lent to :name. Open it to take it back.', ['name' => $loan->borrower_name]), 'warning'],
            default => [__('On the shelf.'), 'success'],
        };

        $this->addResult($copy->edition->title, $message, $tone, $copy);
    }

    /**
     * @return array{expected: int, seen: int, missing: Collection<int, Copy>}
     */
    #[Computed]
    public function stockTake(): array
    {
        $onShelf = $this->library->copies()
            ->where('status', CopyStatus::Available)
            ->whereDoesntHave('loans', fn (Builder $loans) => $loans->active());

        $seen = $this->seenIds();

        return [
            'expected' => (clone $onShelf)->count(),
            'seen' => (clone $onShelf)->whereIn('id', $seen)->count(),
            'missing' => (clone $onShelf)->whereNotIn('id', $seen)
                ->with('edition')
                ->orderBy('id')
                ->limit(self::MAX_MISSING_SHOWN)
                ->get(),
        ];
    }

    public function restartStockTake(): void
    {
        session()->forget($this->stockTakeKey());
        unset($this->stockTake);
        $this->results = [];
    }

    /**
     * @return list<int>
     */
    private function seenIds(): array
    {
        return array_values(array_map('intval', session()->get($this->stockTakeKey(), [])));
    }

    private function stockTakeKey(): string
    {
        return 'stock-take.'.$this->library->id;
    }

    private function addResult(string $title, string $message, string $tone, ?Copy $copy = null): void
    {
        array_unshift($this->results, [
            'title' => $title,
            'message' => $message,
            'tone' => $tone,
            'url' => $copy ? route('books.show', $copy) : null,
        ]);

        $this->results = array_slice($this->results, 0, self::MAX_RESULTS_SHOWN);
    }

    public function render()
    {
        return $this->view()->title(__('Scan labels'));
    }
};
?>

@php
    $modes = [
        'find' => [__('Find'), __('Scan a label to open the book.')],
        'return' => [__('Take back'), __('Scan books that came back. Each one is marked as returned.')],
        'lend' => [__('Lend'), __('Type who borrows, then scan each book they take.')],
        'stock' => [__('Check shelves'), __('Scan every book on the shelves to see which ones are missing.')],
    ];
    if (! $this->canEditBooks) {
        $modes = array_intersect_key($modes, ['find' => true]);
    }
@endphp

<div class="max-w-2xl">
    <h1 class="font-serif text-2xl font-semibold">{{ __('Scan labels') }}</h1>

    @if (count($modes) > 1)
        <div class="mt-4 flex flex-wrap gap-2" role="radiogroup" aria-label="{{ __('What to do') }}">
            @foreach ($modes as $key => [$label])
                <label wire:key="mode-{{ $key }}" @class([
                    'min-h-11 cursor-pointer rounded-lg border px-3 py-2 text-sm font-medium',
                    'border-accent bg-accent text-white' => $mode === $key,
                    'border-ink/15 bg-white text-ink hover:border-accent' => $mode !== $key,
                ])>
                    <input type="radio" wire:model.live="mode" value="{{ $key }}" class="sr-only">
                    {{ $label }}
                </label>
            @endforeach
        </div>
    @endif

    <p class="mt-3 text-sm text-ink-soft">{{ $modes[$mode][1] ?? $modes['find'][1] }}</p>

    @if ($mode === 'lend')
        <div class="mt-4 grid gap-3 rounded-xl border border-ink/10 bg-white p-4 sm:grid-cols-3">
            <div class="sm:col-span-3">
                <label for="borrowerName" class="form-label">{{ __('Who borrows') }}</label>
                <input wire:model="borrowerName" id="borrowerName" type="text" maxlength="255" class="form-input">
                @error('borrowerName') <p class="form-error">{{ $message }}</p> @enderror
            </div>
            <div class="sm:col-span-2">
                <label for="borrowerPhone" class="form-label">{{ __('Phone (optional)') }}</label>
                <input wire:model="borrowerPhone" id="borrowerPhone" type="tel" maxlength="40" class="form-input">
                @error('borrowerPhone') <p class="form-error">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="dueOn" class="form-label">{{ __('Return by (optional)') }}</label>
                <input wire:model="dueOn" id="dueOn" type="date" class="form-input">
                @error('dueOn') <p class="form-error">{{ $message }}</p> @enderror
            </div>
        </div>
    @endif

    <div wire:ignore x-data="labelScanner" class="mt-4">
        <template x-if="supported">
            <div>
                <button type="button" x-show="! scanning" x-on:click="start()" class="btn-primary sm:w-auto">📷 {{ __('Start the camera') }}</button>
                <div x-show="scanning" x-cloak class="space-y-2">
                    <video x-ref="video" playsinline muted class="w-full max-w-sm rounded-lg border border-ink/10 bg-ink"></video>
                    <button type="button" x-on:click="stop()" class="text-sm text-ink-soft hover:text-ink">{{ __('Stop scanning') }}</button>
                </div>
                <p x-show="failed" x-cloak class="form-error">{{ __('Could not open the camera. Type the Book ID instead.') }}</p>
            </div>
        </template>
    </div>

    <form wire:submit="scanTyped" class="mt-4 flex items-end gap-2">
        <div class="grow">
            <label for="typedCode" class="form-label">{{ __('Or type the Book ID') }}</label>
            <input wire:model="typedCode" id="typedCode" type="text" maxlength="200" autocomplete="off" autocapitalize="characters" spellcheck="false"
                   placeholder="A1B2C3D" class="form-input font-mono tracking-widest uppercase">
        </div>
        <button type="submit" class="min-h-11 rounded-lg border border-accent px-4 text-sm font-medium text-accent hover:bg-accent hover:text-white">{{ __('OK') }}</button>
    </form>
    @error('typedCode') <p class="form-error">{{ $message }}</p> @enderror

    @if ($results !== [])
        <ul class="mt-6 divide-y divide-ink/10 rounded-xl border border-ink/10 bg-white" aria-live="polite">
            @foreach ($results as $index => $result)
                <li wire:key="result-{{ count($results) - $index }}" class="flex items-start gap-3 px-4 py-3 text-sm">
                    <span aria-hidden="true">{{ ['success' => '✅', 'warning' => '⚠️', 'error' => '❌'][$result['tone']] ?? '' }}</span>
                    <div>
                        @if ($result['title'] !== '')
                            @if ($result['url'])
                                <a href="{{ $result['url'] }}" wire:navigate class="link font-medium">{{ $result['title'] }}</a>
                            @else
                                <span class="font-medium">{{ $result['title'] }}</span>
                            @endif
                        @endif
                        <p @class(['text-ink-soft' => $result['tone'] === 'success', 'text-amber-800' => $result['tone'] === 'warning', 'text-red-700' => $result['tone'] === 'error'])>{{ $result['message'] }}</p>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($mode === 'stock')
        @php
            $stock = $this->stockTake;
        @endphp
        <section class="mt-8">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="font-serif text-xl font-semibold">{{ __(':seen of :expected books found', ['seen' => $stock['seen'], 'expected' => $stock['expected']]) }}</h2>
                <button type="button" wire:click="restartStockTake" wire:confirm="{{ __('Start the check again? Books scanned so far are forgotten.') }}"
                        class="text-sm text-ink-soft hover:text-ink">{{ __('Start again') }}</button>
            </div>
            <p class="mt-1 text-sm text-ink-soft">{{ __('Lent and lost books are not counted.') }}</p>

            @if ($stock['missing']->isNotEmpty())
                <h3 class="mt-4 text-sm font-semibold">{{ __('Not scanned yet') }}</h3>
                <ul class="mt-2 divide-y divide-ink/10 rounded-xl border border-ink/10 bg-white">
                    @foreach ($stock['missing'] as $copy)
                        <li wire:key="missing-{{ $copy->id }}" class="flex justify-between gap-3 px-4 py-2 text-sm">
                            <a href="{{ route('books.show', $copy) }}" wire:navigate class="link">{{ $copy->edition->title }}</a>
                            <span class="font-mono text-ink-soft">{{ $copy->shortBookId() }}</span>
                        </li>
                    @endforeach
                </ul>
            @elseif ($stock['expected'] > 0)
                <p class="mt-4 text-sm font-medium text-green-800">{{ __('Every book is in its place.') }}</p>
            @endif
        </section>
    @endif
</div>

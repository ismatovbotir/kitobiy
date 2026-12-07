<?php

use App\Models\User;
use App\Services\BookReading\Claude;
use App\Services\BookReading\TestSetCollector;
use App\Services\BookReading\TestSetQueue;
use App\Services\BookReading\TestSetRunner;
use App\Support\Concerns\RequiresSuperAdmin;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * The photo-reading test: turn the bot's test mode on, choose who may send test
 * books (/test in the bot), see what was collected, start a reading with the
 * chosen models and read the report. Claude reads the same reports through the
 * MCP tool test-set-report-tool.
 */
new class extends Component {
    use RequiresSuperAdmin;

    public const array EFFORTS = ['', 'low', 'medium', 'high'];

    public bool $enabled = false;

    public string $testerEmail = '';

    /** @var list<string> */
    public array $runs = [TestSetRunner::SITE_SETUP];

    public string $effort = '';

    public ?string $reportFile = null;

    public function mount(): void
    {
        $this->enabled = app(TestSetCollector::class)->settings()['enabled'];
    }

    public function updatedEnabled(): void
    {
        $collector = app(TestSetCollector::class);
        $collector->saveSettings($this->enabled, $collector->settings()['tester_ids']);
    }

    public function addTester(): void
    {
        $this->validate(['testerEmail' => ['required', 'email', 'max:255']]);

        $user = User::query()->where('email', trim($this->testerEmail))->first();

        if ($user === null) {
            $this->addError('testerEmail', __('No account has this email.'));

            return;
        }

        $collector = app(TestSetCollector::class);
        $settings = $collector->settings();
        $collector->saveSettings($settings['enabled'], [...$settings['tester_ids'], $user->id]);

        $this->reset('testerEmail');
        unset($this->testers);
    }

    public function removeTester(int $userId): void
    {
        $collector = app(TestSetCollector::class);
        $settings = $collector->settings();
        $collector->saveSettings($settings['enabled'], array_values(array_diff($settings['tester_ids'], [$userId])));

        unset($this->testers);
    }

    /**
     * @return Collection<int, User>
     */
    #[Computed]
    public function testers(): Collection
    {
        return User::query()->whereIn('id', app(TestSetCollector::class)->settings()['tester_ids'])->orderBy('name')->get();
    }

    /**
     * @return list<array{number: string, photos: int, details: array<string, mixed>}>
     */
    #[Computed]
    public function books(): array
    {
        $collector = app(TestSetCollector::class);

        return $collector->books()->map(fn (string $number): array => [
            'number' => $number,
            'photos' => $collector->photoCount($number),
            'details' => $collector->details($number),
        ])->all();
    }

    public function clearBooks(): void
    {
        abort_if(app(TestSetQueue::class)->isBusy(), 409);

        app(TestSetCollector::class)->clear();
        unset($this->books);
    }

    /**
     * What a reading can be run with: the site's own setup and each priced model.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function runOptions(): array
    {
        $setup = __('Site setup: :model, then :fallback when needed', [
            'model' => config('services.anthropic.model'),
            'fallback' => config('services.anthropic.fallback_model') ?: '—',
        ]);

        return [TestSetRunner::SITE_SETUP => $setup]
            + collect(array_keys(config('services.anthropic.prices')))->mapWithKeys(fn (string $model): array => [$model => __(':model alone', ['model' => $model])])->all();
    }

    #[Computed]
    public function estimateMicros(): int
    {
        $runner = app(TestSetRunner::class);

        return $runner->estimateMicros($runner->bookFolders(app(TestSetCollector::class)->path()), TestSetRunner::runsFor($this->chosenRuns()));
    }

    public function startReading(): void
    {
        $runs = $this->chosenRuns();

        if ($runs === []) {
            $this->addError('runs', __('Choose at least one way to read.'));

            return;
        }

        if ($this->books === []) {
            $this->addError('runs', __('The test set has no books yet.'));

            return;
        }

        if (! app(Claude::class)->isConfigured()) {
            $this->addError('runs', __('ANTHROPIC_API_KEY is not set on this server.'));

            return;
        }

        if (! app(TestSetQueue::class)->request($runs, in_array($this->effort, self::EFFORTS, true) && $this->effort !== '' ? $this->effort : null, auth()->user()->email)) {
            $this->addError('runs', __('A reading is already waiting or running.'));

            return;
        }

        $this->reportFile = null;
        unset($this->status);
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function status(): ?array
    {
        return app(TestSetQueue::class)->status();
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function reports(): array
    {
        return array_map('basename', app(TestSetRunner::class)->reports());
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function report(): ?array
    {
        $file = $this->reportFile ?? ($this->reports[0] ?? null);

        return $file === null ? null : app(TestSetRunner::class)->report($file);
    }

    public function showReport(string $file): void
    {
        $this->reportFile = in_array($file, $this->reports, true) ? $file : null;
        unset($this->report);
    }

    /**
     * @return list<string>
     */
    private function chosenRuns(): array
    {
        return array_values(array_intersect(array_keys($this->runOptions), $this->runs));
    }

    public function render()
    {
        return $this->view()->layout('layouts::admin')->title(__('Reading test'));
    }
};
?>

@php
    $status = $this->status;
    $isBusy = in_array($status['state'] ?? null, ['waiting', 'running'], true);
    $botUsername = app(\App\Services\Telegram::class)->botUsername();
    $percent = fn (array $field): string => $field['checked'] === 0 ? '—' : round($field['right'] * 100 / $field['checked']).'%';
    $dollars = fn (int $micros): string => '$'.number_format($micros / 1_000_000, $micros < 10_000 ? 4 : 2);
@endphp

<div>
    <h1 class="font-serif text-3xl font-semibold">{{ __('Reading test') }}</h1>
    <p class="mt-2 text-ink-soft">{{ __('Testers send photos of real books to the Telegram bot. Then read them here with the chosen models to see how often each detail is right and what it costs.') }}</p>

    <section class="mt-8 rounded-xl border border-ink/10 bg-white p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-serif text-2xl font-semibold">{{ __('Test mode') }}</h2>
            <label class="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-medium">
                <input type="checkbox" wire:model.live="enabled" class="size-5 rounded border-ink/30 text-accent">
                {{ $enabled ? __('On: testers can send books') : __('Off') }}
            </label>
        </div>

        <h3 class="mt-6 text-sm font-semibold">{{ __('Testers') }}</h3>
        @if ($this->testers->isEmpty())
            <p class="mt-1 text-sm text-ink-soft">{{ __('No testers yet.') }}</p>
        @else
            <ul class="mt-2 divide-y divide-ink/10 rounded-lg border border-ink/10">
                @foreach ($this->testers as $tester)
                    <li wire:key="tester-{{ $tester->id }}" class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
                        <span>
                            <span class="font-medium">{{ $tester->name }}</span>
                            <span class="text-ink-soft">{{ $tester->email }}</span>
                            @if ($tester->telegram_chat_id)
                                <span class="ml-1 rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800">{{ __('Telegram connected') }}</span>
                            @else
                                <span class="ml-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">{{ __('Telegram not connected') }}</span>
                            @endif
                        </span>
                        <button type="button" wire:click="removeTester({{ $tester->id }})" class="text-ink-soft hover:text-ink">{{ __('Remove') }}</button>
                    </li>
                @endforeach
            </ul>
        @endif

        <form wire:submit="addTester" class="mt-3 flex flex-wrap items-end gap-2">
            <div class="grow">
                <label for="testerEmail" class="form-label">{{ __('Add a tester by email') }}</label>
                <input wire:model="testerEmail" id="testerEmail" type="email" maxlength="255" class="form-input">
            </div>
            <button type="submit" class="min-h-11 rounded-lg border border-accent px-4 text-sm font-medium text-accent hover:bg-accent hover:text-white">{{ __('Add') }}</button>
        </form>
        @error('testerEmail') <p class="form-error">{{ $message }}</p> @enderror

        <details class="mt-4 text-sm">
            <summary class="cursor-pointer font-medium">{{ __('What testers do') }}</summary>
            <ol class="mt-2 list-decimal space-y-1 pl-5 text-ink-soft">
                <li>{{ __('Connect Telegram in their Kitobiy profile (once).') }}</li>
                <li>{{ __('Open the bot:') }} @if ($botUsername) <a href="https://t.me/{{ $botUsername }}" class="link" target="_blank" rel="noopener">{{ '@'.$botUsername }}</a> @endif</li>
                <li>{{ __('Send /test, then all photos of one book: cover, back, imprint page, contents. No need to name or sort them.') }}</li>
                <li>{{ __('If they like, one line with the true details: title; authors; ISBN; year (for example: O‘tkan kunlar; Abdulla Qodiriy; 9789943031234; 2019). Without it the book is read but not scored.') }}</li>
                <li>{{ __('Send /test for the next book, and /done at the end.') }}</li>
            </ol>
        </details>
    </section>

    <section class="mt-6 rounded-xl border border-ink/10 bg-white p-4 sm:p-6">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="font-serif text-2xl font-semibold">{{ __('Books collected: :count', ['count' => count($this->books)]) }}</h2>
            @if ($this->books !== [] && ! $isBusy)
                <button type="button" wire:click="clearBooks" wire:confirm="{{ __('Delete all collected test books and their photos? Saved reports stay.') }}"
                        class="text-sm text-red-700 hover:underline">{{ __('Delete all') }}</button>
            @endif
        </div>
        @if ($this->books === [])
            <p class="mt-1 text-sm text-ink-soft">{{ __('None yet. Turn test mode on, add a tester and ask them to send books to the bot.') }}</p>
        @else
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-ink-soft">
                        <tr><th class="py-1 pr-3 font-medium">#</th><th class="py-1 pr-3 font-medium">{{ __('Photos') }}</th><th class="py-1 font-medium">{{ __('True details') }}</th></tr>
                    </thead>
                    <tbody class="divide-y divide-ink/10">
                        @foreach ($this->books as $book)
                            <tr wire:key="book-{{ $book['number'] }}">
                                <td class="py-1.5 pr-3 font-mono">{{ $book['number'] }}</td>
                                <td class="py-1.5 pr-3">{{ $book['photos'] }}</td>
                                <td class="py-1.5 text-ink-soft">
                                    {{ collect($book['details'])->map(fn ($value) => is_array($value) ? implode(', ', $value) : ($value ?? '—'))->implode(' · ') ?: __('not given') }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="mt-6 rounded-xl border border-ink/10 bg-white p-4 sm:p-6" @if ($isBusy) wire:poll.5s @endif>
        <h2 class="font-serif text-2xl font-semibold">{{ __('Read and score') }}</h2>

        @if ($isBusy)
            <p class="mt-3 text-sm font-medium">
                @if ($status['state'] === 'waiting')
                    {{ __('Waiting for the server to start (within a minute)…') }}
                @else
                    {{ __('Reading: :done of :total', ['done' => $status['done'] ?? 0, 'total' => $status['total'] ?? 0]) }}
                @endif
            </p>
            @if (($status['total'] ?? 0) > 0)
                <div class="mt-2 h-2 overflow-hidden rounded-full bg-paper">
                    <div class="h-full bg-accent" style="width: {{ round(($status['done'] ?? 0) * 100 / $status['total']) }}%"></div>
                </div>
            @endif
        @else
            @if (($status['state'] ?? null) === 'failed')
                <p class="mt-3 form-error">{{ __('The last reading stopped: :error', ['error' => $status['error'] ?? '']) }}</p>
            @endif

            <fieldset class="mt-3 space-y-2">
                <legend class="form-label">{{ __('Read with') }}</legend>
                @foreach ($this->runOptions as $value => $label)
                    <label wire:key="run-{{ $value }}" class="flex items-center gap-2 text-sm">
                        <input type="checkbox" wire:model.live="runs" value="{{ $value }}" class="rounded border-ink/30 text-accent">
                        {{ $label }}
                    </label>
                @endforeach
            </fieldset>

            <div class="mt-3 max-w-xs">
                <label for="effort" class="form-label">{{ __('Effort') }}</label>
                <select wire:model="effort" id="effort" class="form-input">
                    @foreach ($this::EFFORTS as $level)
                        <option value="{{ $level }}">{{ $level === '' ? __('Model default') : $level }}</option>
                    @endforeach
                </select>
            </div>

            <div class="mt-4 flex flex-wrap items-center gap-3">
                <button type="button" wire:click="startReading"
                        wire:confirm="{{ __('Read the test set now? It uses the Claude API and costs about :cost.', ['cost' => $dollars($this->estimateMicros)]) }}"
                        class="btn-primary sm:w-auto">{{ __('Start reading') }}</button>
                <span class="text-sm text-ink-soft">{{ __('At most about :cost', ['cost' => $dollars($this->estimateMicros)]) }}</span>
            </div>
            @error('runs') <p class="form-error">{{ $message }}</p> @enderror
        @endif
    </section>

    @if ($this->report)
        @php
            $report = $this->report;
        @endphp
        <section class="mt-6 rounded-xl border border-ink/10 bg-white p-4 sm:p-6">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="font-serif text-2xl font-semibold">{{ __('Report') }}</h2>
                @if (count($this->reports) > 1)
                    <select wire:change="showReport($event.target.value)" class="form-input w-auto text-sm" aria-label="{{ __('Report') }}">
                        @foreach ($this->reports as $file)
                            <option value="{{ $file }}" @selected($file === ($reportFile ?? $this->reports[0]))>{{ $file }}</option>
                        @endforeach
                    </select>
                @endif
            </div>
            <p class="mt-1 text-sm text-ink-soft">
                {{ \Illuminate\Support\Carbon::parse($report['started_at'])->timezone('Asia/Tashkent')->format('d.m.Y H:i') }}
                · {{ __('Claude can read this report too (test-set-report-tool).') }}
            </p>

            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                @foreach ($report['runs'] as $run)
                    @php
                        $summary = $run['summary'];
                    @endphp
                    <div wire:key="run-summary-{{ $loop->index }}" class="rounded-lg border border-ink/10 p-3">
                        <h3 class="font-semibold">{{ $run['run'] }}</h3>
                        <p class="mt-1 text-sm text-ink-soft">
                            {{ __(':books books, :failed failed, fallback asked :again times', ['books' => $summary['books'], 'failed' => $summary['failed'], 'again' => $summary['asked_again']]) }}<br>
                            {{ __(':total in all, :per per book, :seconds s per book', ['total' => $dollars($summary['cost_micros']), 'per' => $dollars($summary['cost_per_book_micros']), 'seconds' => $summary['seconds_per_book']]) }}
                        </p>
                        <table class="mt-2 w-full text-sm">
                            @foreach ($summary['fields'] as $name => $field)
                                <tr>
                                    <td class="py-0.5 pr-3">{{ $name }}</td>
                                    <td class="py-0.5 pr-3 text-ink-soft">{{ $field['right'] }}/{{ $field['checked'] }}</td>
                                    <td class="py-0.5 font-medium">{{ $percent($field) }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </div>
                @endforeach
            </div>

            <div class="mt-6 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-ink-soft">
                        <tr>
                            <th class="py-1 pr-3 font-medium">#</th>
                            <th class="py-1 pr-3 font-medium">{{ __('Read with') }}</th>
                            <th class="py-1 pr-3 font-medium">{{ __('Title read') }}</th>
                            <th class="py-1 pr-3 font-medium">{{ __('Checks') }}</th>
                            <th class="py-1 pr-3 font-medium">{{ __('Cost') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ink/10">
                        @foreach ($report['runs'] as $run)
                            @foreach ($run['books'] as $book)
                                <tr wire:key="row-{{ $loop->parent->index }}-{{ $book['book'] }}">
                                    <td class="py-1.5 pr-3 font-mono">{{ $book['book'] }}</td>
                                    <td class="py-1.5 pr-3 text-ink-soft">{{ $book['model'] ?? '—' }}@if ($book['asked_again']) ↻ @endif</td>
                                    <td class="py-1.5 pr-3">
                                        {{ $book['reading']['book']['title'] ?? '—' }}
                                        @if ($book['error']) <span class="block text-xs text-red-700">{{ $book['error'] }}</span> @endif
                                    </td>
                                    <td class="py-1.5 pr-3 whitespace-nowrap">
                                        @foreach ($book['checks'] as $field => $ok)
                                            @if ($ok !== null)
                                                <span title="{{ $field }}">{{ $ok ? '✅' : '❌' }}</span>
                                            @endif
                                        @endforeach
                                    </td>
                                    <td class="py-1.5 pr-3 whitespace-nowrap text-ink-soft">{{ $dollars($book['cost_micros']) }}</td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>

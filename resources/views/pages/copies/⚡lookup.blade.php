<?php

use App\Models\Copy;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

/**
 * kitobiy.uz/t: whoever finds a book without scanning its QR code types the
 * Book ID from the label here and lands on the book's public page.
 * kitobiy.uz/t/CODE opens it directly. Tries are limited, so codes cannot be guessed.
 */
new class extends Component
{
    /** Wrong or right, this many tries per visitor per minute. */
    public const MAX_TRIES_PER_MINUTE = 10;

    public string $code = '';

    public function mount(?string $code = null): void
    {
        if ($code !== null) {
            $this->code = $code;
            $this->open();
        }
    }

    public function open(): void
    {
        $this->validate(['code' => ['required', 'string', 'max:20']]);

        $limiterKey = 'book-code:'.request()->ip();

        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_TRIES_PER_MINUTE)) {
            $this->addError('code', __('Too many tries. Please wait a minute.'));

            return;
        }

        RateLimiter::hit($limiterKey, 60);

        $copy = Copy::findByShortCode($this->code);

        if ($copy === null) {
            $this->addError('code', __('No book has this code. Check the letters and digits on the label.'));

            return;
        }

        $this->redirectRoute('copies.found', $copy->public_id);
    }

    public function render()
    {
        return $this->view()
            ->layout('layouts::public')
            ->title(__('Found a book?'));
    }
};
?>

<div class="max-w-md">
    <form wire:submit="open" class="space-y-4 rounded-xl border border-ink/10 bg-white p-4 sm:p-6">
        <div>
            <h1 class="font-serif text-2xl font-semibold">{{ __('Found a book?') }}</h1>
            <p class="mt-1 text-sm text-ink-soft">{{ __('Enter the Book ID from its label. You can then write to the owner without seeing their contact details.') }}</p>
        </div>
        <div>
            <label for="code" class="form-label">{{ __('Book ID') }}</label>
            <input wire:model="code" id="code" type="text" required maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false"
                   placeholder="A1B2C3D" class="form-input font-mono text-lg tracking-widest uppercase">
            @error('code') <p class="form-error">{{ $message }}</p> @enderror
        </div>
        <button type="submit" class="btn-primary sm:w-auto" wire:loading.attr="disabled">{{ __('Open') }}</button>
    </form>
</div>

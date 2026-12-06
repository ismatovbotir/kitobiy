@props(['contents', 'public' => false])

{{--
    A book's table of contents (App\Models\EditionContent with `contributors` loaded),
    under its section headings. People link to their public page in the catalog
    ($public) or to their books in the library.
--}}
@php
    $section = null;
@endphp
<ol {{ $attributes->merge(['class' => 'divide-y divide-ink/10']) }}>
    @foreach ($contents as $content)
        @if ($content->section !== $section)
            @php
                $section = $content->section;
            @endphp
            @if ($section !== null)
                <li wire:key="contents-section-{{ $content->id }}" class="pt-4 pb-1 font-medium text-ink-soft first:pt-1">{{ $section }}</li>
            @endif
        @endif
        <li wire:key="contents-item-{{ $content->id }}" class="flex items-baseline justify-between gap-3 py-2">
            <div class="min-w-0">
                <p>{{ $content->title }}</p>
                @php
                    $people = collect(\App\Enums\ContributorRole::cases())
                        ->map(fn ($role) => ['role' => $role, 'people' => $content->contributors->where('pivot.role', $role->value)])
                        ->filter(fn ($group) => $group['people']->isNotEmpty());
                @endphp
                @if ($people->isNotEmpty())
                    <p class="text-sm text-ink-soft">
                        @foreach ($people as $group)
                            @if ($group['role'] !== \App\Enums\ContributorRole::Author){{ $group['role']->label() }}: @endif
                            @foreach ($group['people'] as $person)<a href="{{ $public ? $person->publicUrl() : route('books.index', ['person' => $person->id]) }}" @unless ($public) wire:navigate @endunless class="hover:text-accent hover:underline">{{ $person->name }}</a>@if (! $loop->last), @endif @endforeach
                            @if (! $loop->last) · @endif
                        @endforeach
                    </p>
                @endif
            </div>
            @if ($content->page !== null)
                <span class="shrink-0 text-sm tabular-nums text-ink-soft">{{ $content->page }}</span>
            @endif
        </li>
    @endforeach
</ol>

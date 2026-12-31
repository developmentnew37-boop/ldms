@props([
    'title' => null,
    'caption' => null,
    'tone' => 'neutral',
])

@php
    $surface = $tone === 'theme'
        ? 'rounded-lg border border-rule dark:border-edge bg-white dark:bg-surface p-5 text-ink'
        : 'rounded-lg border border-neutral-200 dark:border-edge bg-white dark:bg-surface p-5';
    $headingClass = $tone === 'theme'
        ? 'text-sm font-semibold text-ink'
        : 'text-sm font-semibold text-neutral-950 dark:text-content';
    $captionClass = $tone === 'theme'
        ? 'mt-1 text-sm text-ink-soft'
        : 'mt-1 text-sm text-neutral-500 dark:text-muted';
@endphp

<section {{ $attributes->merge(['class' => $surface]) }}>
    @if (filled($title))
        <h2 class="{{ $headingClass }}">{{ $title }}</h2>
    @endif
    @if (filled($caption))
        <p class="{{ $captionClass }}">{{ $caption }}</p>
    @endif
    @if (! $slot->isEmpty())
        <div @if (filled($title) || filled($caption)) class="mt-4" @endif>
            {{ $slot }}
        </div>
    @endif
</section>

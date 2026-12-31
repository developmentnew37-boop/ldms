@props([
    'icon',
    'label',
    'href' => null,
    'current' => false,
    'tooltip' => false,
    'child' => false,
])

@php
    $classes = 'nav-row'.($current ? ' is-current' : '').($child ? ' is-child' : '');
@endphp

@if ($tooltip)
    <x-dashboard.tooltip :label="$label" class="nav-tip w-full">
        @if ($href)
            <a href="{{ $href }}" aria-label="{{ $label }}" @if ($current) aria-current="page" @endif class="{{ $classes }}">
                <x-icon :name="$icon" class="nav-icon size-5 shrink-0" />
                <span class="nav-label">{{ $label }}</span>
            </a>
        @else
            <button type="button" aria-label="{{ $label }}" class="{{ $classes }}">
                <x-icon :name="$icon" class="nav-icon size-5 shrink-0" />
                <span class="nav-label">{{ $label }}</span>
            </button>
        @endif
    </x-dashboard.tooltip>
@elseif ($href)
    <a href="{{ $href }}" aria-label="{{ $label }}" @if ($current) aria-current="page" @endif class="{{ $classes }}">
        <x-icon :name="$icon" class="nav-icon size-5 shrink-0" />
        <span class="nav-label">{{ $label }}</span>
    </a>
@else
    <button type="button" aria-label="{{ $label }}" class="{{ $classes }}">
        <x-icon :name="$icon" class="nav-icon size-5 shrink-0" />
        <span class="nav-label">{{ $label }}</span>
    </button>
@endif

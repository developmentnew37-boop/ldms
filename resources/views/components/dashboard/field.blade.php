@props([
    'label',
    'name',
    'type' => 'text',
])

@php
    $controlClass = 'mt-2 block w-full rounded-lg border bg-white dark:bg-surface px-3 py-3 text-base text-ink outline-none focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-logo dark:focus-visible:outline-accent';
@endphp

<label class="block" for="{{ $name }}">
    <span class="text-sm font-medium text-ink">{{ $label }}</span>
    @if ($type === 'textarea')
        <textarea
            id="{{ $name }}"
            name="{{ $name }}"
            rows="4"
            x-model="{{ $name }}"
            :aria-invalid="errors.{{ $name }} !== ''"
            :aria-describedby="errors.{{ $name }} !== '' ? '{{ $name }}-error' : null"
            :class="errors.{{ $name }} !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'"
            {{ $attributes->merge(['class' => $controlClass.' min-h-28']) }}
        ></textarea>
    @else
        <input
            id="{{ $name }}"
            name="{{ $name }}"
            type="text"
            x-model="{{ $name }}"
            :aria-invalid="errors.{{ $name }} !== ''"
            :aria-describedby="errors.{{ $name }} !== '' ? '{{ $name }}-error' : null"
            :class="errors.{{ $name }} !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'"
            {{ $attributes->merge(['class' => $controlClass]) }}
        >
    @endif
    <p
        id="{{ $name }}-error"
        class="mt-2 text-sm text-red-600 dark:text-danger"
        x-show="errors.{{ $name }} !== ''"
        x-cloak
        x-text="errors.{{ $name }}"
    ></p>
</label>

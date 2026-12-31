@props([
    'label',
    'name',
    'type' => 'text',
    'quiet' => false,
    'white' => false,
])

@php
    $inputClass = $quiet
        ? 'block w-full rounded-lg border border-rule bg-white px-3 py-3 text-base text-ink outline-none placeholder:text-ink-soft focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-logo'
        : 'mt-2 block w-full border border-rule '.($white ? 'bg-white' : 'bg-paper').' px-3 py-3 text-base text-ink outline-none focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-logo';

    if ($type === 'password') {
        $inputClass .= ' pr-12';
    }
@endphp

@if ($type === 'password')
    <div>
        <label @class(['text-sm font-medium text-ink', 'sr-only' => $quiet]) for="{{ $name }}">{{ $label }}</label>
        <div @class(['relative', 'mt-2' => ! $quiet]) x-data="{ visible: false }">
            <input
                id="{{ $name }}"
                name="{{ $name }}"
                type="password"
                :type="visible ? 'text' : 'password'"
                {{ $attributes->merge(['class' => $inputClass]) }}
            >
            <button
                type="button"
                class="absolute inset-y-0 right-0 flex w-11 items-center justify-center text-ink-soft focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-logo"
                aria-label="Show password"
                :aria-label="visible ? 'Hide password' : 'Show password'"
                :aria-pressed="visible"
                @click="visible = ! visible"
            >
                <x-icon name="eye" class="size-5" x-show="! visible" />
                <x-icon name="eye-off" class="size-5" x-cloak x-show="visible" />
            </button>
        </div>
    </div>
@else
    <label class="block" for="{{ $name }}">
        <span @class(['text-sm font-medium text-ink', 'sr-only' => $quiet])>{{ $label }}</span>
        <input
            id="{{ $name }}"
            name="{{ $name }}"
            type="{{ $type }}"
            {{ $attributes->merge(['class' => $inputClass]) }}
        >
    </label>
@endif

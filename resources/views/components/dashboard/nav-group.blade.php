@props([
    'id',
    'icon',
    'label',
])

@php
    $items = $slot->toHtml();
@endphp

<div>
    <x-dashboard.tooltip :label="$label" class="nav-tip w-full">
        <button
            type="button"
            class="nav-row flex w-full items-center gap-2.5 rounded-md px-3 py-3 text-left text-sm font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-950 dark:focus-visible:outline-accent"
            @click="$store.shell.toggleGroup(@js($id))"
            :aria-expanded="$store.shell.openGroup === @js($id)"
        >
            <x-icon :name="$icon" class="nav-icon size-4 shrink-0" />
            <span class="nav-label">
                <span class="truncate">{{ $label }}</span>
                <span class="shell-chevron inline-flex" :class="$store.shell.openGroup === @js($id) && 'is-open'">
                    <x-icon name="chevron" class="nav-icon size-4 shrink-0" />
                </span>
            </span>
        </button>
    </x-dashboard.tooltip>

    <div class="shell-accordion" :class="$store.shell.openGroup === @js($id) && 'is-open'" :inert="$store.shell.openGroup !== @js($id)">
        <div class="shell-accordion-inner">
            <div class="flex flex-col gap-1 pt-1 pl-6">
                {!! $items !!}
            </div>
        </div>
    </div>
</div>

@props([
    'id',
    'label',
    'compact' => true,
])

<div
    class="relative shrink-0"
    x-data
    @click.outside="$store.shell.closeDropdown(@js($id))"
    @focusout="$nextTick(() => { if (!$el.contains(document.activeElement)) $store.shell.closeDropdown(@js($id)); })"
>
    <button
        id="{{ $id }}-trigger"
        type="button"
        class="shell-account-trigger {{ $compact ? 'w-11' : '' }}"
        @click="$store.shell.toggleDropdown(@js($id), $el)"
        :aria-expanded="$store.shell.openDropdown === @js($id)"
        aria-controls="{{ $id }}-panel"
        aria-label="{{ $label }}"
        {{ $attributes }}
    >
        {{ $trigger }}
    </button>

    <div
        id="{{ $id }}-panel"
        class="shell-account-panel"
        x-show="$store.shell.openDropdown === @js($id)"
        x-cloak
        role="group"
        aria-labelledby="{{ $id }}-trigger"
        x-transition:enter="transition ease-shell duration-150"
        x-transition:enter-start="translate-y-1 opacity-0"
        x-transition:enter-end="translate-y-0 opacity-100"
        x-transition:leave="transition ease-shell duration-150"
        x-transition:leave-start="translate-y-0 opacity-100"
        x-transition:leave-end="translate-y-1 opacity-0"
    >
        {{ $slot }}
    </div>
</div>

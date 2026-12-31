@props(['label', 'pinned' => false])

<span
    {{ $attributes->merge(['class' => 'relative flex min-w-0']) }}
    @mouseenter="$store.shell.showTooltip($el.querySelector('a, button'), @js($label))"
    @mouseleave="$store.shell.leaveTooltip()"
    @focusin="$store.shell.showTooltip($event.target, @js($label), true)"
    @focusout="$store.shell.hideTooltip()"
    @click="$store.shell.hideTooltip()"
>
    {{ $slot }}
</span>

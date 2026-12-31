<div class="toast-host">
    <div
        x-show="$store.toast.open"
        x-cloak
        x-transition:enter="transition duration-300 ease-out motion-reduce:duration-0"
        x-transition:enter-start="translate-y-2 opacity-0 sm:translate-y-0 sm:translate-x-3"
        x-transition:enter-end="translate-y-0 translate-x-0 opacity-100"
        x-transition:leave="transition duration-200 ease-in motion-reduce:duration-0"
        x-transition:leave-start="translate-x-0 opacity-100"
        x-transition:leave-end="translate-y-1 opacity-0 sm:translate-y-0 sm:translate-x-2"
        class="toast"
        :class="{ 'is-paused': $store.toast.paused }"
        :data-type="$store.toast.type"
        :style="`--toast-life: ${$store.toast.duration}ms`"
        :role="$store.toast.type === 'error' ? 'alert' : 'status'"
        :aria-hidden="!$store.toast.open"
        @mouseenter="$store.toast.hold()"
        @mouseleave="$store.toast.release()"
        @focusin="if (!$el.contains($event.relatedTarget)) $store.toast.hold()"
        @focusout="if (!$el.contains($event.relatedTarget)) $store.toast.release()"
    >
        <span class="toast-rail" aria-hidden="true"></span>
        <span class="toast-mark" aria-hidden="true">
            <x-icon name="check" class="size-4" x-cloak x-show="$store.toast.type === 'success'" />
            <x-icon name="triangle-alert" class="size-4" x-cloak x-show="$store.toast.type === 'warning'" />
            <x-icon name="circle-alert" class="size-4" x-cloak x-show="$store.toast.type === 'error'" />
        </span>
        <div class="toast-copy">
            <p
                class="toast-kicker"
                x-text="$store.toast.type === 'success' ? 'Completed' : ($store.toast.type === 'warning' ? 'Attention' : 'Error')"
            ></p>
            <p class="toast-message" x-text="$store.toast.message"></p>
        </div>
        <button
            type="button"
            class="toast-dismiss"
            @click="$store.toast.dismiss()"
            aria-label="Dismiss notification"
        >
            <x-icon name="x" class="size-4" />
        </button>
        <template x-for="life in [$store.toast.generation]" :key="life">
            <span class="toast-life" aria-hidden="true"></span>
        </template>
    </div>
</div>

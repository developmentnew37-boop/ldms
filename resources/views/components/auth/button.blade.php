@props([
    'idle' => 'Continue',
    'full' => true,
])

<button
    type="submit"
    {{ $attributes->merge([
        'class' => $full
            ? 'inline-flex min-h-11 w-full items-center justify-center gap-2 border border-logo bg-logo px-4 text-sm font-medium text-ink transition-colors duration-200 hover:border-ink hover:bg-ink hover:text-paper focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo disabled:cursor-wait disabled:opacity-70'
            : 'inline-flex min-h-11 w-auto items-center justify-center gap-2 self-start rounded-lg border border-logo bg-logo px-6 text-sm font-medium text-ink transition-colors duration-200 hover:border-ink hover:bg-ink hover:text-paper focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo disabled:cursor-wait disabled:opacity-70',
    ]) }}
    :disabled="loading"
>
    <span
        x-show="loading"
        x-cloak
        class="inline-block size-4 animate-spin rounded-full border-2 border-ink border-t-transparent motion-reduce:animate-none"
        aria-hidden="true"
    ></span>
    <span x-text="label" class="text-white" >{{ $idle }}</span>
</button>

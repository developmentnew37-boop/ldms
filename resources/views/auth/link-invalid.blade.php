<x-auth.shell title="Link expired">
    <p class="text-base leading-relaxed text-ink">{{ $message }}</p>
    <p class="mt-6">
        <a href="{{ route('login') }}" class="inline-flex min-h-11 items-center border border-logo bg-logo px-4 text-sm font-medium text-ink transition-colors duration-200 hover:border-ink hover:bg-ink hover:text-paper focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo">Sign in</a>
    </p>
</x-auth.shell>

<x-auth.shell title="Confirm your email">
    @if ($emailVerified)
        <p class="text-base leading-relaxed text-ink">This email is confirmed. Continue to receive the sign-in code.</p>
    @else
        <p class="text-base leading-relaxed text-ink">Check your email and confirm the address. Then come back to this window and continue.</p>
    @endif

    <form
        method="POST"
        action="{{ route('verification.continue') }}"
        class="mt-8"
        x-data="authForm()"
        data-idle="Continue"
        data-busy="Continuing..."
        @submit.prevent="submit"
    >
        @csrf
        <x-auth.button idle="Continue" />
    </form>

    @unless ($emailVerified)
        <form
            method="POST"
            action="{{ route('verification.resend') }}"
            class="mt-6"
            x-data="authForm()"
            data-idle="Resend email"
            data-busy="Sending..."
            @submit.prevent="submit"
        >
            @csrf
            <button type="submit" class="text-sm font-medium text-ink underline decoration-logo underline-offset-4 hover:decoration-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo disabled:opacity-70" :disabled="loading">
                <span x-text="label">Resend email</span>
            </button>
        </form>
    @endunless
</x-auth.shell>

<x-auth.shell title="Confirm email">
    @if ($emailVerified)
        <p class="text-base leading-relaxed text-ink">This email is already confirmed. Return to the sign-in window and continue.</p>
    @else
        <p class="text-base leading-relaxed text-ink">Confirm this address to finish signing in. This page does not sign you in.</p>

        <form
            method="POST"
            action="{{ request()->fullUrl() }}"
            class="mt-8"
            x-data="authForm()"
            data-idle="Confirm email"
            data-busy="Confirming..."
            @submit.prevent="submit"
        >
            @csrf
            <x-auth.button idle="Confirm email" />
        </form>
    @endif
</x-auth.shell>

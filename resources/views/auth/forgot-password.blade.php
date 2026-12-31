<x-auth.shell title="Reset password" mist>
    <p class="text-base leading-relaxed text-ink">Enter the email on the account. If it exists, we will send a link to choose a new password.</p>

    <form
        method="POST"
        action="{{ route('password.email') }}"
        class="mt-8 space-y-6"
        x-data="authForm()"
        data-idle="Send reset link"
        data-busy="Sending..."
        @submit.prevent="submit"
    >
        @csrf
        <x-auth.field label="Email" name="email" type="email" autocomplete="username" white required />
        <x-auth.button idle="Send reset link" />
    </form>

    <p class="mt-6 text-sm text-ink-soft">
        <a href="{{ route('login') }}" class="font-medium text-ink underline decoration-logo underline-offset-4 hover:decoration-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo">Back to sign in</a>
    </p>
</x-auth.shell>

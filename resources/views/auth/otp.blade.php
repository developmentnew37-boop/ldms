<x-auth.shell title="Enter the code" mist>
    <p class="text-base leading-relaxed text-ink">We sent a 6-digit code to your email. It expires in 10 minutes.</p>

    <form
        method="POST"
        action="{{ route('otp.store') }}"
        class="mt-8 space-y-6"
        x-data="authForm()"
        data-idle="Confirm code"
        data-busy="Checking code..."
        @submit.prevent="submit"
    >
        @csrf
        <x-auth.field label="Code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" white required />
        <x-auth.button idle="Confirm code" />
    </form>

    <form
        method="POST"
        action="{{ route('otp.resend') }}"
        class="mt-6"
        x-data="authForm()"
        data-idle="Resend code"
        data-busy="Sending..."
        @submit.prevent="submit"
    >
        @csrf
        <button type="submit" class="text-sm font-medium text-ink underline decoration-logo underline-offset-4 hover:decoration-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo disabled:opacity-70" :disabled="loading">
            <span x-text="label">Resend code</span>
        </button>
    </form>
</x-auth.shell>

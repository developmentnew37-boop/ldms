<x-auth.shell title="Choose a password" mist>
    <form
        method="POST"
        action="{{ route('password.update') }}"
        class="space-y-6"
        x-data="authForm()"
        data-idle="Save password"
        data-busy="Saving..."
        @submit.prevent="submit"
    >
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <x-auth.field label="Email" name="email" type="email" autocomplete="username" value="{{ $email }}" white readonly required />
        <x-auth.field label="New password" name="password" type="password" autocomplete="new-password" white required />
        <x-auth.field label="Confirm password" name="password_confirmation" type="password" autocomplete="new-password" white required />
        <x-auth.button idle="Save password" />
    </form>
</x-auth.shell>

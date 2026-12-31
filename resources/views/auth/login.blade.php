<x-auth.shell title="Sign in" :image="asset('images/login-page/login-img-1x1.png')" mist>
    <a href="{{ route('home') }}" class="inline-flex focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo">
        <img
            src="{{ asset('logo.png') }}"
            alt="LDMS"
            width="220"
            height="64"
            class="h-14 w-auto max-w-[11rem] object-contain"
        >
    </a>

    <h1 class="mt-8 font-display text-4xl leading-tight font-medium tracking-[-0.03em]">
        <span class="block text-ink">Welcome back,</span>
        <span class="block text-logo">Sign in</span>
    </h1>
    <p class="mt-3 text-sm text-ink-soft">Sign in to manage link distribution.</p>

    <form
        method="POST"
        action="{{ route('login.store') }}"
        class="mt-8 flex flex-col gap-5"
        x-data="authForm()"
        data-idle="Sign in"
        data-busy="Signing in..."
        @submit.prevent="submit"
    >
        @csrf
        <x-auth.field label="Email" name="email" type="email" autocomplete="username" placeholder="Email" quiet required />
        <x-auth.field label="Password" name="password" type="password" autocomplete="current-password" placeholder="Password" quiet required />
        <div class="flex items-center justify-between gap-4">
            <label class="flex items-center gap-3 text-sm font-medium text-ink">
                <input
                    type="checkbox"
                    name="remember"
                    value="1"
                    class="size-4 border border-rule accent-logo focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-logo"
                >
                Remember me
            </label>
            <a href="{{ route('password.request') }}" class="text-sm font-medium text-ink underline decoration-logo underline-offset-4 hover:decoration-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo">Forgot password</a>
        </div>
        <x-auth.button idle="Sign in" :full="false" />
    </form>
</x-auth.shell>

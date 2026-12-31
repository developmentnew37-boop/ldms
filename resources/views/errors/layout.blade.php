<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>@yield('title') — LDMS</title>
        <link rel="icon" href="{{ asset('favicon.ico') }}" type="image/x-icon">
        {{-- Always-on fallback so pages stay readable when Vite assets are missing. --}}
        <style>
            :root {
                --color-logo: #ff4a17;
                --color-mist: #f2f2f2;
                --color-ink: #1c1612;
                --color-ink-soft: #5c534c;
                --font-sans: 'Outfit', ui-sans-serif, system-ui, sans-serif;
                --font-display: 'Fraunces', Georgia, 'Times New Roman', serif;
            }
            * { box-sizing: border-box; }
            body {
                margin: 0;
                min-height: 100vh;
                font-family: var(--font-sans);
                color: var(--color-ink);
                background: var(--color-mist);
                -webkit-font-smoothing: antialiased;
            }
            .error-shell {
                display: grid;
                min-height: 100vh;
                place-items: center;
                padding: 2.5rem 1rem;
            }
            .error-card {
                width: 100%;
                max-width: 28rem;
                padding: 2.5rem 1.5rem;
                border-radius: 1.5rem;
                background: #fff;
                box-shadow: 0 1px 2px rgb(28 22 18 / 6%);
            }
            @media (min-width: 640px) {
                .error-card { padding: 2.5rem; }
            }
            .error-logo {
                display: inline-flex;
                height: 3.5rem;
                width: auto;
                max-width: 11rem;
                object-fit: contain;
            }
            .error-kicker {
                margin: 2rem 0 0;
                font-size: 0.75rem;
                font-weight: 500;
                letter-spacing: 0.18em;
                text-transform: uppercase;
                color: var(--color-ink-soft);
            }
            .error-code {
                margin: 1rem 0 0;
                font-family: var(--font-display);
                font-size: clamp(3.5rem, 12vw, 5rem);
                font-weight: 500;
                line-height: 0.9;
                letter-spacing: -0.03em;
                color: var(--color-logo);
            }
            .error-title {
                margin: 1rem 0 0;
                font-family: var(--font-display);
                font-size: clamp(2rem, 6vw, 2.75rem);
                font-weight: 500;
                line-height: 0.95;
                letter-spacing: -0.03em;
                color: var(--color-ink);
            }
            .error-copy {
                margin: 1.5rem 0 0;
                font-size: 1rem;
                line-height: 1.6;
                color: var(--color-ink);
            }
            .error-actions {
                display: flex;
                flex-wrap: wrap;
                gap: 0.75rem;
                margin-top: 1.75rem;
            }
            .error-button {
                display: inline-flex;
                min-height: 2.75rem;
                align-items: center;
                padding: 0 1rem;
                border: 1px solid var(--color-logo);
                background: var(--color-logo);
                color: var(--color-ink);
                font-family: var(--font-sans);
                font-size: 0.875rem;
                font-weight: 500;
                text-decoration: none;
                transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease;
            }
            .error-button:hover {
                border-color: var(--color-ink);
                background: var(--color-ink);
                color: #f3eee6;
            }
            .error-button:focus-visible {
                outline: 2px solid var(--color-logo);
                outline-offset: 4px;
            }
            .error-button-secondary {
                border-color: #d9cfc3;
                background: #fff;
                color: var(--color-ink);
            }
            .error-button-secondary:hover {
                border-color: var(--color-ink);
                background: var(--color-ink);
                color: #f3eee6;
            }
        </style>
        @fonts
        @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
            @vite(['resources/css/app.css'])
        @endif
    </head>
    <body>
        <main class="error-shell home-ledger min-h-screen bg-mist font-sans text-ink antialiased">
            <div class="error-card w-full max-w-md rounded-3xl bg-white px-6 py-10 shadow-sm sm:px-10">
                <a href="{{ route('home') }}" class="inline-flex focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo">
                    <img
                        src="{{ asset('logo.png') }}"
                        alt="LDMS"
                        width="220"
                        height="64"
                        class="error-logo h-14 w-auto max-w-[11rem] object-contain"
                    >
                </a>
                <p class="error-kicker mt-8 text-xs font-medium tracking-[0.18em] text-ink-soft uppercase">Link distribution</p>
                <p class="error-code mt-4 font-display font-medium tracking-[-0.03em] text-logo" aria-hidden="true">@yield('code')</p>
                <h1 class="error-title mt-4 font-display text-4xl leading-[0.95] font-medium tracking-[-0.03em] text-ink sm:text-5xl">@yield('title')</h1>
                <div class="error-copy mt-6 text-base leading-relaxed text-ink">
                    @yield('message')
                </div>
                <div class="error-actions mt-7 flex flex-wrap gap-3">
                    @hasSection('actions')
                        @yield('actions')
                    @else
                        <a href="{{ route('home') }}" class="error-button inline-flex min-h-11 items-center border border-logo bg-logo px-4 text-sm font-medium text-ink transition-colors duration-200 hover:border-ink hover:bg-ink hover:text-paper focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo">Home</a>
                        @auth
                            <a href="{{ route('admin.dashboard') }}" class="error-button error-button-secondary inline-flex min-h-11 items-center border border-rule bg-white px-4 text-sm font-medium text-ink transition-colors duration-200 hover:border-ink hover:bg-ink hover:text-paper focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo">Dashboard</a>
                        @else
                            <a href="{{ route('login') }}" class="error-button error-button-secondary inline-flex min-h-11 items-center border border-rule bg-white px-4 text-sm font-medium text-ink transition-colors duration-200 hover:border-ink hover:bg-ink hover:text-paper focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo">Sign in</a>
                        @endauth
                    @endif
                </div>
            </div>
        </main>
    </body>
</html>

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-admin-theme>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>@yield('title', 'Dashboard') — LDMS</title>
        <link rel="icon" href="{{ asset('favicon.ico') }}" type="image/x-icon">
        <style>[x-cloak]{display:none !important}</style>
        <script>
            (() => {
                let preference = 'system';
                try {
                    const saved = localStorage.getItem('ldms-theme');
                    if (['light', 'dark', 'system'].includes(saved)) {
                        preference = saved;
                    }
                } catch (error) {
                    // Use the device preference when storage is unavailable.
                }
                const theme = preference === 'system'
                    ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
                    : preference;
                document.documentElement.dataset.theme = theme;
                document.documentElement.style.colorScheme = theme;
            })();
            try {
                if (localStorage.getItem('ldms-sidebar') === '1') {
                    document.documentElement.classList.add('sidebar-collapsed');
                }
            } catch (error) {
                // Storage can be blocked. The sidebar stays expanded.
            }
        </script>
        @fonts
        @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
            @stack('vite-preamble')
            @vite(['resources/css/app.css', 'resources/js/app.js'])
        @endif
    </head>
    <body
        class="dashboard-shell bg-neutral-100 dark:bg-raised font-sans text-neutral-950 dark:text-content antialiased"
        x-data
        @keydown.escape.window="$store.shell.closeOverlays()"
    >
        <x-toast />
        @if (session()->has('toast'))
            <div
                class="hidden"
                x-init="$store.toast.show(@js(session('toast.message')), @js(session('toast.type') ?? 'success'))"
            ></div>
        @endif
        <x-dashboard.sidebar />

        <div class="shell-main flex min-h-screen flex-col" data-sidebar-background>
            <header class="shell-navbar">
                <x-dashboard.topbar />
                <x-dashboard.navbar :title="trim($__env->yieldContent('title', 'Dashboard'))" />
            </header>

            <main class="shell-content flex-1">
                @yield('content')
            </main>

            <x-dashboard.footer />
        </div>
    </body>
</html>

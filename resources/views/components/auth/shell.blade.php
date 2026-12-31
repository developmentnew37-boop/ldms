@props([
    'title',
    'image' => null,
    'mist' => false,
])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>{{ $title }} — LDMS</title>
        <link rel="icon" href="{{ asset('favicon.ico') }}" type="image/x-icon">
        <style>[x-cloak]{display:none !important}</style>
        @fonts
        @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
            @vite(['resources/css/app.css', 'resources/js/app.js'])
        @endif
    </head>
    <body @class([
        'home-ledger min-h-screen font-sans text-ink antialiased',
        'bg-mist' => $mist,
        'bg-paper' => ! $mist,
    ]) x-data>
        <x-toast />

        @if (filled($image))
            <main class="flex min-h-screen items-center px-4 py-10 sm:px-6">
                <div class="mx-auto grid w-full max-w-[1100px] overflow-hidden rounded-3xl bg-white shadow-sm lg:grid-cols-2">
                    <div class="px-6 py-10 sm:px-10 lg:px-12 lg:py-14">
                        {{ $slot }}
                    </div>
                    <div class="relative hidden lg:block">
                        <img
                            src="{{ $image }}"
                            alt="A person distributing links across a network"
                            class="absolute inset-0 size-full object-cover object-center"
                        >
                    </div>
                </div>
            </main>
        @elseif ($mist)
            <main class="grid min-h-screen place-items-center px-4 py-10 sm:px-6">
                <div class="w-full max-w-md rounded-3xl bg-white px-6 py-10 shadow-sm sm:px-10">
                    <a href="{{ route('home') }}" class="inline-flex focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo">
                        <img
                            src="{{ asset('logo.png') }}"
                            alt="LDMS"
                            width="220"
                            height="64"
                            class="h-14 w-auto max-w-[11rem] object-contain"
                        >
                    </a>
                    <p class="mt-8 text-xs font-medium tracking-[0.18em] text-ink-soft uppercase">Link distribution</p>
                    <h1 class="mt-4 font-display text-5xl leading-[0.9] font-medium tracking-[-0.03em] text-ink">{{ $title }}</h1>
                    <div class="mt-8">
                        {{ $slot }}
                    </div>
                </div>
            </main>
        @else
            <div class="mx-auto w-full max-w-[1280px]">
                <header class="flex items-center justify-between gap-4 px-4 pt-6 sm:px-6 lg:px-10 lg:pt-8">
                    <a href="{{ route('home') }}" class="focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-logo">
                        <img
                            src="{{ asset('logo.png') }}"
                            alt="LDMS"
                            width="220"
                            height="64"
                            class="h-14 w-auto max-w-[11rem] object-contain sm:h-16 sm:max-w-[14rem]"
                        >
                    </a>
                </header>

                <main class="px-4 pt-10 pb-16 sm:px-6 lg:px-10 lg:pt-16">
                    <div class="mx-auto max-w-md">
                        <p class="text-xs font-medium tracking-[0.18em] text-ink-soft uppercase">Link distribution</p>
                        <h1 class="mt-4 font-display text-5xl leading-[0.9] font-medium tracking-[-0.03em] text-ink">{{ $title }}</h1>
                        <div class="mt-8">
                            {{ $slot }}
                        </div>
                    </div>
                </main>
            </div>
        @endif
    </body>
</html>

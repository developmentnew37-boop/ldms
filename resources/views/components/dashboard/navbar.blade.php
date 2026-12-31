@props(['title' => 'Dashboard'])

<div class="flex min-w-0 flex-1 items-center justify-between gap-3">
    <nav class="shell-breadcrumb" aria-label="Breadcrumb">
        <a href="{{ route('admin.dashboard') }}" class="hidden shrink-0 rounded-sm sm:inline">Workspace</a>
        <span class="hidden text-neutral-300 dark:text-muted sm:inline" aria-hidden="true">/</span>
        <span class="shell-breadcrumb-current" aria-current="page">{{ $title }}</span>
    </nav>

    <div class="flex shrink-0 items-center gap-2">
        <x-dashboard.dropdown id="theme" label="Theme: System" x-bind:aria-label="$store.theme.label">
            <x-slot:trigger>
                <x-icon name="sun" class="size-5" x-show="$store.theme.preference === 'light'" x-cloak />
                <x-icon name="moon" class="size-5" x-show="$store.theme.preference === 'dark'" x-cloak />
                <x-icon name="monitor" class="size-5" x-show="$store.theme.preference === 'system'" />
            </x-slot:trigger>
            <fieldset class="theme-options">
                <legend class="px-3 pt-2 pb-1 text-xs font-medium text-neutral-500 dark:text-muted">Appearance</legend>
                @foreach (['light' => 'sun', 'dark' => 'moon', 'system' => 'monitor'] as $preference => $icon)
                    <label class="theme-option">
                        <x-icon :name="$icon" class="size-5 shrink-0" />
                        <span class="flex-1">{{ ucfirst($preference) }}</span>
                        <input
                        type="radio"
                        name="workspace-theme"
                        value="{{ $preference }}"
                        :checked="$store.theme.preference === @js($preference)"
                        @change="$store.theme.select(@js($preference))"
                        >
                    </label>
                @endforeach
            </fieldset>
        </x-dashboard.dropdown>
        <x-dashboard.dropdown id="account" label="Account" :compact="false">
            <x-slot:trigger>
                <span class="shell-account-avatar"><x-icon name="user" class="size-5" /></span>
                <span class="shell-account-name">{{ auth()->user()?->name ?: 'Account' }}</span>
                <x-icon name="chevron" class="size-3.5 shrink-0 text-neutral-500 dark:text-muted" />
            </x-slot:trigger>

            <div class="shell-account-details">
                <p class="text-xs text-neutral-500 dark:text-muted">Signed in as</p>
                <p class="mt-1 text-sm font-medium text-neutral-800 dark:text-content">{{ auth()->user()?->name ?: 'Account' }}</p>
                <p class="mt-1 text-xs text-neutral-500 dark:text-muted">{{ auth()->user()?->email }}</p>
            </div>
            <a href="{{ route('admin.profile.edit') }}" class="shell-account-action">My profile</a>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="shell-account-action">Sign out</button>
            </form>
        </x-dashboard.dropdown>
    </div>
</div>

@extends('layouts.dashboard')

@section('title', 'My profile')

@section('content')
    @php
        $initial = mb_strtoupper(mb_substr(trim((string) $user->name), 0, 1) ?: 'U');
        $defaultTab = $errors->hasAny(['current_password', 'password']) ? 'password' : 'profile';
        $canOpenSettings = in_array($user->role, ['super_admin', 'admin'], true);
        $statusLabel = $user->isDisabled() ? 'Deactivated' : ($user->hasVerifiedEmail() ? 'Active' : 'Pending email');
        $statusTone = $user->isDisabled() ? 'warning' : ($user->hasVerifiedEmail() ? 'success' : 'muted');
        $memberSince = $user->created_at?->timezone(config('app.timezone'))->format('M j, Y');
    @endphp

    <div
        class="profile-workspace min-w-0"
        x-data="{ tab: @js($defaultTab) }"
    >
        <header class="mb-7 max-w-3xl">
            <p class="text-xs font-semibold uppercase tracking-[0.14em] text-[var(--color-logo,#ff4a17)]">Account</p>
            <h1 class="profile-page-title mt-2 text-3xl text-ink sm:text-4xl">My profile</h1>
            <p class="mt-2 text-sm leading-relaxed text-ink-soft sm:text-[0.95rem]">
                Review your DiamondLinks identity, update your display name, and keep sign-in credentials current.
            </p>
        </header>

        @if ($errors->any())
            <div class="mb-6 rounded-xl border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-danger-edge dark:bg-danger/10 dark:text-danger" role="alert">
                Fix the highlighted fields and try again.
            </div>
        @endif

        <section class="profile-hero mb-7" aria-label="Account summary">
            <div class="profile-hero-grid" aria-hidden="true"></div>
            <div class="profile-hero-orb profile-hero-orb-a" aria-hidden="true"></div>
            <div class="profile-hero-orb profile-hero-orb-b" aria-hidden="true"></div>

            <div class="relative z-10 flex flex-col gap-6 lg:flex-row lg:items-center lg:justify-between">
                <div class="flex min-w-0 items-start gap-4 sm:items-center sm:gap-5">
                    <span class="profile-hero-avatar" aria-hidden="true">{{ $initial }}</span>
                    <div class="min-w-0">
                        <p class="profile-hero-kicker">Signed in</p>
                        <h2 class="profile-hero-name truncate">{{ $user->name }}</h2>
                        <p class="profile-hero-email truncate">{{ $user->email }}</p>
                        <div class="profile-hero-meta">
                            <span class="profile-badge">{{ $roleLabel }}</span>
                            @if ($user->hasVerifiedEmail())
                                <span class="profile-badge">
                                    <x-icon name="check" class="size-3.5" />
                                    Verified email
                                </span>
                            @endif
                            <span class="profile-badge">Member since {{ $memberSince }}</span>
                        </div>
                    </div>
                </div>

                <div class="profile-hero-actions">
                    @if ($canOpenSettings)
                        <a href="{{ route('admin.settings.edit') }}" class="profile-hero-btn profile-hero-btn-solid">
                            <x-icon name="settings" class="size-4" />
                            Settings
                        </a>
                    @endif
                    <a href="{{ route('admin.dashboard') }}" class="profile-hero-btn profile-hero-btn-ghost">
                        Dashboard
                        <x-icon name="arrow-up-right" class="size-4" />
                    </a>
                </div>
            </div>
        </section>

        <div class="profile-shell">
            <div class="profile-main-panel min-w-0">
                <div class="profile-tabs" role="tablist" aria-label="Profile sections">
                    <button
                        type="button"
                        class="profile-tab"
                        :class="tab === 'profile' && 'is-active'"
                        role="tab"
                        :aria-selected="(tab === 'profile').toString()"
                        @click="tab = 'profile'"
                    >
                        <x-icon name="user" class="size-4" />
                        Profile
                    </button>
                    <button
                        type="button"
                        class="profile-tab"
                        :class="tab === 'password' && 'is-active'"
                        role="tab"
                        :aria-selected="(tab === 'password').toString()"
                        @click="tab = 'password'"
                    >
                        <x-icon name="lock" class="size-4" />
                        Password
                    </button>
                </div>

                <div class="profile-panel-body">
                    <section
                        x-show="tab === 'profile'"
                        x-transition.opacity.duration.150ms
                        x-cloak
                        role="tabpanel"
                        aria-labelledby="profile-details-heading"
                    >
                        <p class="profile-section-eyebrow">Identity</p>
                        <h2 id="profile-details-heading" class="profile-section-title">Profile information</h2>
                        <p class="profile-section-copy">Update the name shown across the workspace. Your email is locked to this login.</p>

                        <form method="post" action="{{ route('admin.profile.update') }}" class="mt-7 space-y-5">
                            @csrf
                            @method('PUT')

                            <label class="profile-field" for="name">
                                <span class="profile-field-label">Display name</span>
                                <div class="profile-input-shell {{ $errors->has('name') ? 'is-invalid' : '' }}">
                                    <span class="profile-field-icon" aria-hidden="true"><x-icon name="user" class="size-4" /></span>
                                    <input
                                        id="name"
                                        name="name"
                                        type="text"
                                        value="{{ old('name', $user->name) }}"
                                        required
                                        maxlength="255"
                                        autocomplete="name"
                                    >
                                </div>
                                @error('name')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field" for="email">
                                <span class="profile-field-label">Email address</span>
                                <div class="profile-input-shell is-disabled">
                                    <span class="profile-field-icon" aria-hidden="true"><x-icon name="mail" class="size-4" /></span>
                                    <input id="email" type="email" value="{{ $user->email }}" disabled>
                                </div>
                                <p class="profile-field-hint">Email changes require a super admin. Contact your team owner if this address is wrong.</p>
                            </label>

                            <div class="profile-actions">
                                <button type="submit" class="domain-button domain-button-primary">
                                    <x-icon name="check" class="size-4" />
                                    Save changes
                                </button>
                                <p class="profile-actions-note">Only your display name is editable here.</p>
                            </div>
                        </form>
                    </section>

                    <section
                        x-show="tab === 'password'"
                        x-transition.opacity.duration.150ms
                        x-cloak
                        role="tabpanel"
                        aria-labelledby="profile-password-heading"
                    >
                        <p class="profile-section-eyebrow">Security</p>
                        <h2 id="profile-password-heading" class="profile-section-title">Change password</h2>
                        <p class="profile-section-copy">Choose a strong password. Updating it will sign out your other active sessions.</p>

                        <form method="post" action="{{ route('admin.profile.update') }}" class="mt-7 space-y-5">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="name" value="{{ old('name', $user->name) }}">

                            <label class="profile-field" for="current_password">
                                <span class="profile-field-label">Current password</span>
                                <div class="profile-input-shell {{ $errors->has('current_password') ? 'is-invalid' : '' }}">
                                    <span class="profile-field-icon" aria-hidden="true"><x-icon name="lock" class="size-4" /></span>
                                    <input
                                        id="current_password"
                                        name="current_password"
                                        type="password"
                                        autocomplete="current-password"
                                    >
                                </div>
                                @error('current_password')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <div class="grid gap-5 sm:grid-cols-2">
                                <label class="profile-field" for="password">
                                    <span class="profile-field-label">New password</span>
                                    <div class="profile-input-shell {{ $errors->has('password') ? 'is-invalid' : '' }}">
                                        <span class="profile-field-icon" aria-hidden="true"><x-icon name="lock" class="size-4" /></span>
                                        <input
                                            id="password"
                                            name="password"
                                            type="password"
                                            autocomplete="new-password"
                                        >
                                    </div>
                                    @error('password')
                                        <p class="profile-field-error">{{ $message }}</p>
                                    @enderror
                                </label>

                                <label class="profile-field" for="password_confirmation">
                                    <span class="profile-field-label">Confirm password</span>
                                    <div class="profile-input-shell">
                                        <span class="profile-field-icon" aria-hidden="true"><x-icon name="shield" class="size-4" /></span>
                                        <input
                                            id="password_confirmation"
                                            name="password_confirmation"
                                            type="password"
                                            autocomplete="new-password"
                                        >
                                    </div>
                                </label>
                            </div>

                            <div class="profile-actions">
                                <button type="submit" class="domain-button domain-button-primary">
                                    <x-icon name="check" class="size-4" />
                                    Update password
                                </button>
                                <p class="profile-actions-note">Minimum 8 characters. OTP sign-in still applies after this change.</p>
                            </div>
                        </form>
                    </section>
                </div>
            </div>

            <aside class="profile-side">
                <section class="profile-card" aria-labelledby="profile-overview-heading">
                    <div class="profile-card-header">
                        <span class="profile-card-icon" aria-hidden="true"><x-icon name="user" class="size-4" /></span>
                        <h2 id="profile-overview-heading" class="profile-card-title">Account overview</h2>
                    </div>
                    <div class="profile-card-body">
                        <div class="profile-stat-row">
                            <p class="profile-stat-label">Display name</p>
                            <p class="profile-stat-value">{{ $user->name }}</p>
                        </div>
                        <div class="profile-stat-row">
                            <p class="profile-stat-label">Email</p>
                            <p class="profile-stat-value">{{ $user->email }}</p>
                        </div>
                        <div class="profile-stat-row">
                            <p class="profile-stat-label">Role</p>
                            <p class="profile-stat-value">{{ $roleLabel }}</p>
                        </div>
                        <div class="profile-stat-row">
                            <p class="profile-stat-label">Status</p>
                            <p class="profile-stat-value">
                                <span class="profile-status profile-status-{{ $statusTone }}">
                                    @if ($statusTone === 'success')
                                        <x-icon name="check" class="size-3.5" />
                                    @endif
                                    {{ $statusLabel }}
                                </span>
                            </p>
                        </div>
                        <div class="profile-stat-row">
                            <p class="profile-stat-label">Member since</p>
                            <p class="profile-stat-value">{{ $memberSince }}</p>
                        </div>
                    </div>
                </section>

                <section class="profile-card profile-card-soft" aria-labelledby="profile-security-heading">
                    <div class="profile-card-header">
                        <span class="profile-card-icon" aria-hidden="true"><x-icon name="shield" class="size-4" /></span>
                        <h2 id="profile-security-heading" class="profile-card-title">Security tips</h2>
                    </div>
                    <div class="profile-card-body">
                        <ul class="profile-tip-list">
                            <li><span class="profile-tip-dot" aria-hidden="true"></span><span>Use at least 8 characters and avoid reused passwords.</span></li>
                            <li><span class="profile-tip-dot" aria-hidden="true"></span><span>Password changes sign out other devices automatically.</span></li>
                            <li><span class="profile-tip-dot" aria-hidden="true"></span><span>Every sign-in still requires email verification and OTP.</span></li>
                        </ul>
                    </div>
                </section>

                <section class="profile-card" aria-labelledby="profile-links-heading">
                    <div class="profile-card-header">
                        <span class="profile-card-icon" aria-hidden="true"><x-icon name="link" class="size-4" /></span>
                        <h2 id="profile-links-heading" class="profile-card-title">Quick links</h2>
                    </div>
                    <div class="profile-card-body space-y-2">
                        <a href="{{ route('admin.batches.index') }}" class="profile-quick-link">
                            <span class="profile-quick-icon"><x-icon name="link" class="size-4" /></span>
                            <span class="profile-quick-copy">
                                <span class="profile-quick-title">Link batches</span>
                                <span class="profile-quick-sub">Create and track distributions</span>
                            </span>
                            <x-icon name="chevron-right" class="profile-quick-chevron size-4" />
                        </a>
                        <a href="{{ route('admin.domains.index') }}" class="profile-quick-link">
                            <span class="profile-quick-icon"><x-icon name="globe" class="size-4" /></span>
                            <span class="profile-quick-copy">
                                <span class="profile-quick-title">Domains</span>
                                <span class="profile-quick-sub">Manage connected sites</span>
                            </span>
                            <x-icon name="chevron-right" class="profile-quick-chevron size-4" />
                        </a>
                        @if ($canOpenSettings)
                            <a href="{{ route('admin.accounts.index') }}" class="profile-quick-link">
                                <span class="profile-quick-icon"><x-icon name="users" class="size-4" /></span>
                                <span class="profile-quick-copy">
                                    <span class="profile-quick-title">Team accounts</span>
                                    <span class="profile-quick-sub">Invite and manage admins</span>
                                </span>
                                <x-icon name="chevron-right" class="profile-quick-chevron size-4" />
                            </a>
                        @endif
                    </div>
                </section>
            </aside>
        </div>
    </div>
@endsection

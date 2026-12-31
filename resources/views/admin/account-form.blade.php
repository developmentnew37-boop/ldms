@extends('layouts.dashboard')

@section('title', $mode === 'create' ? 'New account' : 'Edit account')

@section('content')
    @php
        use App\Support\AccountAccess;
        $isCreate = $mode === 'create';
        $initial = mb_strtoupper(mb_substr(trim((string) ($account->name ?: 'N')), 0, 1) ?: 'N');
    @endphp

    <div class="accounts-workspace min-w-0">
        <header class="mb-7 max-w-3xl">
            <a href="{{ route('admin.accounts.index') }}" class="accounts-back">
                <x-icon name="chevron" class="size-3.5 rotate-90" />
                Team accounts
            </a>
            <p class="mt-4 text-xs font-semibold uppercase tracking-[0.14em] text-[var(--color-logo,#ff4a17)]">
                {{ $isCreate ? 'Create' : 'Manage' }}
            </p>
            <h1 class="accounts-page-title mt-2 text-3xl text-ink sm:text-4xl">
                {{ $isCreate ? 'New account' : 'Edit account' }}
            </h1>
            <p class="mt-2 text-sm leading-relaxed text-ink-soft sm:text-[0.95rem]">
                {{ $isCreate
                    ? 'Invite a teammate with a role and temporary password. They must verify email, then sign in with OTP.'
                    : 'Update this person’s name, role, or password without changing their email address.' }}
            </p>
        </header>

        @if ($errors->any())
            <div class="mb-6 rounded-xl border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-danger-edge dark:bg-danger/10 dark:text-danger" role="alert">
                Fix the highlighted fields and try again.
            </div>
        @endif

        <div class="accounts-form-shell">
            <form
                method="post"
                action="{{ $isCreate ? route('admin.accounts.store') : route('admin.accounts.update', $account) }}"
                class="accounts-form-panel min-w-0"
            >
                @csrf
                @unless ($isCreate)
                    @method('PATCH')
                @endunless

                <div class="accounts-form-panel-body space-y-5">
                    <div>
                        <p class="profile-section-eyebrow">{{ $isCreate ? 'Details' : 'Account' }}</p>
                        <h2 class="profile-section-title">{{ $isCreate ? 'Login details' : 'Profile & access' }}</h2>
                        <p class="profile-section-copy">
                            {{ $isCreate
                                ? 'Share the password securely. They can change it later from My profile.'
                                : 'Role changes take effect on the next signed-in request.' }}
                        </p>
                    </div>

                    <label class="profile-field" for="name">
                        <span class="profile-field-label">Name</span>
                        <div class="profile-input-shell {{ $errors->has('name') ? 'is-invalid' : '' }}">
                            <span class="profile-field-icon" aria-hidden="true"><x-icon name="user" class="size-4" /></span>
                            <input id="name" name="name" type="text" required maxlength="255" value="{{ old('name', $account->name) }}" autocomplete="name">
                        </div>
                        @error('name')
                            <p class="profile-field-error">{{ $message }}</p>
                        @enderror
                    </label>

                    @if ($isCreate)
                        <label class="profile-field" for="email">
                            <span class="profile-field-label">Email</span>
                            <div class="profile-input-shell {{ $errors->has('email') ? 'is-invalid' : '' }}">
                                <span class="profile-field-icon" aria-hidden="true"><x-icon name="mail" class="size-4" /></span>
                                <input id="email" name="email" type="email" required maxlength="255" value="{{ old('email', $account->email) }}" autocomplete="email">
                            </div>
                            @error('email')
                                <p class="profile-field-error">{{ $message }}</p>
                            @enderror
                        </label>
                    @else
                        <label class="profile-field" for="email">
                            <span class="profile-field-label">Email</span>
                            <div class="profile-input-shell is-disabled">
                                <span class="profile-field-icon" aria-hidden="true"><x-icon name="mail" class="size-4" /></span>
                                <input id="email" type="email" value="{{ $account->email }}" disabled>
                            </div>
                            <p class="profile-field-hint">Email stays fixed after creation.</p>
                        </label>
                    @endif

                    <label class="profile-field" for="role">
                        <span class="profile-field-label">Role</span>
                        <div class="profile-input-shell {{ $errors->has('role') ? 'is-invalid' : '' }}">
                            <span class="profile-field-icon" aria-hidden="true"><x-icon name="shield" class="size-4" /></span>
                            <select id="role" name="role" class="w-full border-0 bg-transparent py-3 text-[0.975rem] text-ink outline-none dark:text-content">
                                @foreach ($assignableRoles as $role)
                                    <option value="{{ $role }}" @selected(old('role', $account->role) === $role)>
                                        {{ AccountAccess::roleLabel($role) }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        @error('role')
                            <p class="profile-field-error">{{ $message }}</p>
                        @enderror
                        @unless (AccountAccess::isSuperAdmin($actor))
                            <p class="profile-field-hint">Only a super admin can assign the super admin role.</p>
                        @endunless
                    </label>

                    <div class="grid gap-5 sm:grid-cols-2">
                        <label class="profile-field" for="password">
                            <span class="profile-field-label">{{ $isCreate ? 'Password' : 'New password' }}</span>
                            <div class="profile-input-shell {{ $errors->has('password') ? 'is-invalid' : '' }}">
                                <span class="profile-field-icon" aria-hidden="true"><x-icon name="lock" class="size-4" /></span>
                                <input id="password" name="password" type="password" autocomplete="new-password" @if ($isCreate) required @endif>
                            </div>
                            @error('password')
                                <p class="profile-field-error">{{ $message }}</p>
                            @enderror
                            @unless ($isCreate)
                                <p class="profile-field-hint">Leave blank to keep the current password.</p>
                            @endunless
                        </label>

                        <label class="profile-field" for="password_confirmation">
                            <span class="profile-field-label">Confirm password</span>
                            <div class="profile-input-shell">
                                <span class="profile-field-icon" aria-hidden="true"><x-icon name="shield" class="size-4" /></span>
                                <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" @if ($isCreate) required @endif>
                            </div>
                        </label>
                    </div>

                    <div class="profile-actions">
                        <button type="submit" class="domain-button domain-button-primary">
                            <x-icon name="check" class="size-4" />
                            {{ $isCreate ? 'Create account' : 'Save changes' }}
                        </button>
                        <a href="{{ route('admin.accounts.index') }}" class="domain-button">Cancel</a>
                    </div>
                </div>
            </form>

            <aside class="space-y-4">
                @unless ($isCreate)
                    <section class="accounts-side-card">
                        <div class="accounts-side-head">
                            <span class="accounts-side-icon" aria-hidden="true">{{ $initial }}</span>
                            <h2 class="accounts-side-title">Preview</h2>
                        </div>
                        <div class="accounts-side-body space-y-3">
                            <div>
                                <p class="profile-stat-label">Name</p>
                                <p class="profile-stat-value">{{ $account->name }}</p>
                            </div>
                            <div>
                                <p class="profile-stat-label">Email</p>
                                <p class="profile-stat-value">{{ $account->email }}</p>
                            </div>
                            <div>
                                <p class="profile-stat-label">Current role</p>
                                <p class="profile-stat-value">{{ AccountAccess::roleLabel((string) $account->role) }}</p>
                            </div>
                        </div>
                    </section>
                @endunless

                <section class="accounts-side-card accounts-side-card-soft">
                    <div class="accounts-side-head">
                        <span class="accounts-side-icon" aria-hidden="true"><x-icon name="shield" class="size-4" /></span>
                        <h2 class="accounts-side-title">Access rules</h2>
                    </div>
                    <div class="accounts-side-body">
                        <ul class="accounts-tip-list">
                            <li><span class="accounts-tip-dot" aria-hidden="true"></span><span>Super admin accounts cannot be deleted.</span></li>
                            <li><span class="accounts-tip-dot" aria-hidden="true"></span><span>Accounts with owned data should be deactivated, not deleted.</span></li>
                            <li><span class="accounts-tip-dot" aria-hidden="true"></span><span>New users must verify email before OTP sign-in.</span></li>
                        </ul>
                    </div>
                </section>
            </aside>
        </div>
    </div>
@endsection

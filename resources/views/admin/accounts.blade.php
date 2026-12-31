@extends('layouts.dashboard')

@section('title', 'Team accounts')

@section('content')
    @php
        use App\Support\AccountAccess;

        $total = $users->count();
        $active = $users->filter(fn ($u) => ! $u->isDisabled() && $u->hasVerifiedEmail())->count();
        $pending = $users->filter(fn ($u) => ! $u->isDisabled() && ! $u->hasVerifiedEmail())->count();
        $deactivated = $users->filter(fn ($u) => $u->isDisabled())->count();
        $admins = $users->filter(fn ($u) => in_array($u->role, ['admin', 'super_admin'], true))->count();
    @endphp

    <div class="accounts-workspace min-w-0">
        <header class="mb-7 flex flex-wrap items-end justify-between gap-5">
            <div class="max-w-2xl">
                <p class="text-xs font-semibold uppercase tracking-[0.14em] text-[var(--color-logo,#ff4a17)]">Administration</p>
                <h1 class="accounts-page-title mt-2 text-3xl text-ink sm:text-4xl">Team accounts</h1>
                <p class="mt-2 text-sm leading-relaxed text-ink-soft sm:text-[0.95rem]">
                    Create workspace logins, assign roles, and deactivate access without breaking owned data.
                </p>
            </div>
            <a href="{{ route('admin.accounts.create') }}" class="domain-button domain-button-primary">
                <x-icon name="plus" class="size-4" />
                New account
            </a>
        </header>

        @error('account')
            <div class="mb-6 rounded-xl border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-danger-edge dark:bg-danger/10 dark:text-danger" role="alert">
                {{ $message }}
            </div>
        @enderror

        <section class="accounts-hero mb-6" aria-label="Account totals">
            <div class="accounts-stat-grid">
                <div class="accounts-stat">
                    <p class="accounts-stat-label">Total</p>
                    <p class="accounts-stat-value">{{ $total }}</p>
                </div>
                <div class="accounts-stat">
                    <p class="accounts-stat-label">Active</p>
                    <p class="accounts-stat-value">{{ $active }}</p>
                </div>
                <div class="accounts-stat">
                    <p class="accounts-stat-label">Pending email</p>
                    <p class="accounts-stat-value">{{ $pending }}</p>
                </div>
                <div class="accounts-stat">
                    <p class="accounts-stat-label">Admins</p>
                    <p class="accounts-stat-value">{{ $admins }}</p>
                </div>
            </div>
            @if ($deactivated > 0)
                <p class="mt-3 text-xs text-ink-soft">{{ $deactivated }} deactivated {{ $deactivated === 1 ? 'account' : 'accounts' }} hidden from sign-in.</p>
            @endif
        </section>

        <section class="accounts-panel">
            <div class="accounts-panel-head">
                <div>
                    <h2 class="accounts-panel-title">Directory</h2>
                    <p class="accounts-panel-copy">Everyone with access to this DiamondLinks workspace.</p>
                </div>
                <span class="rounded-md border border-rule bg-white px-2 py-0.5 text-xs tabular-nums text-ink-soft dark:border-edge dark:bg-raised">{{ $total }}</span>
            </div>

            <div class="hidden overflow-x-auto sm:block" role="region" aria-label="Team accounts table" tabindex="0">
                <table class="accounts-table">
                    <thead>
                        <tr>
                            <th>Person</th>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($users as $account)
                            @php
                                $initial = mb_strtoupper(mb_substr(trim((string) $account->name), 0, 1) ?: 'U');
                                $isYou = (int) $account->id === (int) $actor->id;
                            @endphp
                            <tr>
                                <td>
                                    <div class="accounts-person">
                                        <span class="accounts-avatar" aria-hidden="true">{{ $initial }}</span>
                                        <div class="min-w-0">
                                            <p class="accounts-person-name truncate">
                                                {{ $account->name }}
                                                @if ($isYou)
                                                    <span class="text-xs font-medium text-ink-soft">(you)</span>
                                                @endif
                                            </p>
                                            <p class="accounts-person-meta">Joined {{ $account->created_at?->timezone(config('app.timezone'))->format('M Y') }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td><span class="accounts-email">{{ $account->email }}</span></td>
                                <td>
                                    <span class="accounts-role accounts-role-{{ $account->role }}">
                                        {{ AccountAccess::roleLabel((string) $account->role) }}
                                    </span>
                                </td>
                                <td>
                                    @if ($account->isDisabled())
                                        <span class="accounts-status accounts-status-warning">Deactivated</span>
                                    @elseif ($account->hasVerifiedEmail())
                                        <span class="accounts-status accounts-status-success">
                                            <x-icon name="check" class="size-3.5" />
                                            Active
                                        </span>
                                    @else
                                        <span class="accounts-status accounts-status-muted">Pending email</span>
                                    @endif
                                </td>
                                <td>
                                    <div class="accounts-actions">
                                        @if ($isYou)
                                            <a href="{{ route('admin.profile.edit') }}" class="accounts-action">Profile</a>
                                        @else
                                            <a href="{{ route('admin.accounts.edit', $account) }}" class="accounts-action">Edit</a>

                                            @if (AccountAccess::canDeactivate($actor, $account))
                                                <form method="post" action="{{ route('admin.accounts.deactivate', $account) }}" onsubmit="return confirm('Deactivate this account? They will not be able to sign in.')">
                                                    @csrf
                                                    <button type="submit" class="accounts-action">Deactivate</button>
                                                </form>
                                            @elseif (AccountAccess::canReactivate($actor, $account))
                                                <form method="post" action="{{ route('admin.accounts.reactivate', $account) }}">
                                                    @csrf
                                                    <button type="submit" class="accounts-action accounts-action-primary">Reactivate</button>
                                                </form>
                                            @endif

                                            @if (AccountAccess::canDelete($actor, $account))
                                                <form method="post" action="{{ route('admin.accounts.destroy', $account) }}" onsubmit="return confirm('Permanently delete this account?')">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="accounts-action accounts-action-danger">Delete</button>
                                                </form>
                                            @endif
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5">
                                    <div class="accounts-empty">
                                        <span class="accounts-empty-icon"><x-icon name="users" class="size-5" /></span>
                                        <p class="text-sm font-medium text-ink">No accounts yet</p>
                                        <p class="mt-1 text-sm text-ink-soft">Create the first team login to get started.</p>
                                        <a href="{{ route('admin.accounts.create') }}" class="domain-button domain-button-primary mt-4">
                                            <x-icon name="plus" class="size-4" />
                                            New account
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="space-y-3 p-4 sm:hidden">
                @forelse ($users as $account)
                    @php
                        $initial = mb_strtoupper(mb_substr(trim((string) $account->name), 0, 1) ?: 'U');
                        $isYou = (int) $account->id === (int) $actor->id;
                    @endphp
                    <article class="accounts-mobile-card">
                        <div class="accounts-person">
                            <span class="accounts-avatar" aria-hidden="true">{{ $initial }}</span>
                            <div class="min-w-0">
                                <p class="accounts-person-name">{{ $account->name }} @if ($isYou)<span class="text-xs text-ink-soft">(you)</span>@endif</p>
                                <p class="accounts-person-meta truncate">{{ $account->email }}</p>
                            </div>
                        </div>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <span class="accounts-role accounts-role-{{ $account->role }}">{{ AccountAccess::roleLabel((string) $account->role) }}</span>
                            @if ($account->isDisabled())
                                <span class="accounts-status accounts-status-warning">Deactivated</span>
                            @elseif ($account->hasVerifiedEmail())
                                <span class="accounts-status accounts-status-success">Active</span>
                            @else
                                <span class="accounts-status accounts-status-muted">Pending email</span>
                            @endif
                        </div>
                        <div class="accounts-actions mt-3">
                            @if ($isYou)
                                <a href="{{ route('admin.profile.edit') }}" class="accounts-action">Profile</a>
                            @else
                                <a href="{{ route('admin.accounts.edit', $account) }}" class="accounts-action">Edit</a>
                            @endif
                        </div>
                    </article>
                @empty
                    <div class="accounts-empty">
                        <p class="text-sm text-ink-soft">No accounts yet.</p>
                    </div>
                @endforelse
            </div>
        </section>
    </div>
@endsection

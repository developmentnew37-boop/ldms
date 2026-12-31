@extends('layouts.dashboard')

@section('title', 'Domains')

@section('content')
    <div
        class="domain-workspace min-w-0"
        x-data="domainForm()"
        x-cloak
        data-domains='@json($domains)'
        data-meta='@json($meta)'
        data-summary='@json($summary)'
        data-pending-ids='@json($pendingIds)'
        data-imports='@json($imports)'
        data-categories='@json($categories)'
        data-groups='@json($groups)'
        data-login="{{ route('login') }}"
        data-list="{{ route('admin.domains.index') }}"
        data-destroy="{{ url('/admin/domains') }}"
        data-import="{{ route('admin.domains.import') }}"
        data-imports-url="{{ url('/admin/domains/imports') }}"
        data-transfer="{{ route('admin.domains.transfer-category') }}"
        data-transfer-group="{{ route('admin.domains.transfer-group') }}"
        data-transfer-options="{{ route('admin.domains.transfer-options') }}"
        data-bulk-retry="{{ route('admin.domains.bulk-retry') }}"
        data-recheck-matching="{{ route('admin.domains.recheck-matching') }}"
        data-auth-user-id="{{ $authUserId }}"
        data-listen-as-admin="@json($listensAsAdmin)"
    >
        <header class="mb-6 flex flex-wrap items-center justify-between gap-5">
            <div>
                <div class="flex items-center gap-3">
                    <h1 class="text-3xl font-semibold tracking-tight text-ink">Domains</h1>
                    <span class="rounded-md border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-2 py-0.5 text-xs tabular-nums text-ink-soft" x-text="meta.unfiltered_total" aria-label="Total domains"></span>
                </div>
                <p class="mt-2 text-sm text-ink-soft">Add a destination and confirm its API key.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ route('admin.domains.export') }}" class="domain-button"><x-icon name="download" class="size-4" /> Export</a>
                <button type="button" class="domain-button" @click="openImport"><x-icon name="upload" class="size-4" /> Import</button>
                <button type="button" class="domain-button" @click="openTransfer"><x-icon name="distribution" class="size-4" /> Transfer</button>
                <button type="button" class="domain-button domain-button-primary" @click="openCreate"><x-icon name="plus" class="size-4" /> New domain</button>
            </div>
        </header>

        <section class="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4" aria-label="Domain health summary">
            <button
                type="button"
                class="rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-4 py-4 text-left transition hover:border-neutral-300 dark:hover:border-edge"
                :class="{ 'ring-2 ring-green-600/30 border-green-600 dark:border-success-edge': connection === 'connected' }"
                @click="filterBySummary('connected')"
            >
                <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase">Connected</p>
                <p class="mt-2 text-2xl font-semibold tabular-nums text-green-700 dark:text-success" x-text="summaryCounts.connected"></p>
            </button>
            <button
                type="button"
                class="rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-4 py-4 text-left transition hover:border-neutral-300 dark:hover:border-edge"
                :class="{ 'ring-2 ring-neutral-400/40 border-neutral-400 dark:border-edge': connection === 'checking' }"
                @click="filterBySummary('checking')"
            >
                <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase">Checking</p>
                <p class="mt-2 text-2xl font-semibold tabular-nums text-ink" x-text="summaryCounts.checking"></p>
            </button>
            <button
                type="button"
                class="rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-4 py-4 text-left transition hover:border-neutral-300 dark:hover:border-edge"
                :class="{ 'ring-2 ring-red-600/30 border-red-600 dark:border-danger-edge': connection === 'attention' }"
                @click="filterBySummary('attention')"
            >
                <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase">Needs attention</p>
                <p class="mt-2 text-2xl font-semibold tabular-nums text-red-700 dark:text-danger" x-text="summaryCounts.attention"></p>
            </button>
            <button
                type="button"
                class="rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-4 py-4 text-left transition hover:border-neutral-300 dark:hover:border-edge"
                :class="{ 'ring-2 ring-amber-500/40 border-amber-500 dark:border-warning-edge': connection === 'host_pressure' }"
                @click="filterBySummary('host_pressure')"
            >
                <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase">Host pressure</p>
                <p class="mt-2 text-2xl font-semibold tabular-nums text-amber-700 dark:text-warning" x-text="summaryCounts.hostPressure"></p>
                <p class="mt-1 text-xs text-ink-soft">HTTP 503 / 508</p>
            </button>
        </section>

        <x-dashboard.domain-list />
        <x-dashboard.domain-import-list />
        <x-dashboard.domain-drawer />
        <x-dashboard.domain-import-drawer />
        <x-dashboard.domain-transfer-drawer />
        <x-dashboard.domain-delete-dialog />
        <x-dashboard.domain-import-delete-dialog />
        <p class="sr-only" role="status" aria-live="polite" aria-atomic="true" x-text="announcement"></p>
    </div>
@endsection

@extends('layouts.dashboard')

@section('title', 'WP batches')

@section('content')
    <div
        class="batch-workspace domain-workspace min-w-0"
        x-data="wpBatchForm()"
        x-cloak
        data-batches='@json($batches)'
        data-domains='@json($domains)'
        data-categories='@json($categories)'
        data-groups='@json($groups)'
        data-login="{{ route('login') }}"
        data-store="{{ route('admin.wp-batches.store') }}"
        data-show="{{ url('/admin/wp-batches') }}"
        data-analysis="{{ url('/admin/wp-batches') }}"
        data-destroy="{{ url('/admin/wp-batches') }}"
        data-live-state="{{ route('admin.wp-batches.live-state') }}"
        data-auth-user-id="{{ $authUserId }}"
        data-listen-as-admin="@json($listensAsAdmin)"
        data-default-chunksize="{{ $defaultChunksize }}"
    >
        <header class="mb-6 flex flex-wrap items-center justify-between gap-5">
            <div>
                <div class="flex items-center gap-3">
                    <h1 class="text-3xl font-semibold tracking-tight text-ink">WP batches</h1>
                    <span class="rounded-md border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-2 py-0.5 text-xs tabular-nums text-ink-soft" x-text="batches.length" aria-label="Total batches"></span>
                </div>
                <p class="mt-2 text-sm text-ink-soft">Build a WP batch, pick WP sites, then paste matching keywords and URLs.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if ($listensAsAdmin)
                    <form method="post" action="{{ route('admin.wp-batches.auto-retry-partial') }}">
                        @csrf
                        <button type="submit" class="domain-button">
                            <x-icon name="refresh" class="size-4" /> Retry partial batches
                        </button>
                    </form>
                @endif
                <button type="button" class="domain-button domain-button-primary" @click="openCreate">
                    <x-icon name="plus" class="size-4" /> New batch
                </button>
            </div>
        </header>

        @if ($listensAsAdmin && is_array($autoRetryLastRun ?? null))
            <div class="settings-notice mb-6" role="status">
                <span class="settings-notice-icon" aria-hidden="true"><x-icon name="refresh" class="size-4" /></span>
                <p>
                    Last auto-retry:
                    <strong class="font-semibold">{{ $autoRetryLastRun['message'] ?? 'No summary available.' }}</strong>
                    @if (! empty($autoRetryLastRun['ran_at']))
                        <span class="text-ink-soft">{{ $autoRetryLastRun['ran_at'] }}</span>
                    @endif
                </p>
            </div>
        @endif

        <x-dashboard.wp-batch-list />
        <x-dashboard.wp-batch-drawer />
        <x-dashboard.wp-batch-detail-drawer />
        <x-dashboard.wp-batch-delete-dialog />
        <p class="sr-only" role="status" aria-live="polite" aria-atomic="true" x-text="announcement"></p>
    </div>
@endsection

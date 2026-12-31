@extends('layouts.dashboard')

@section('title', 'Dashboard')

@push('vite-preamble')
    @viteReactRefresh
@endpush

@section('content')
    <div
        class="dashboard-overview mx-auto max-w-[1800px] space-y-5"
        x-data="dashboardOverview"
        data-batches='@json($batches)'
        data-end-date="{{ $endDate }}"
        data-batches-url="{{ $batchesUrl }}"
        data-batches-index-url="{{ route('admin.batches.index') }}"
    >
        <x-dashboard.overview.header />
        <noscript>
            <p class="rounded-lg border border-amber-200 dark:border-warning-edge bg-amber-50 dark:bg-warning-soft p-4 text-sm">Enable JavaScript to view live dashboard metrics.</p>
        </noscript>

        <div x-show="!hasWorkspaceBatches" x-cloak class="rounded-lg border border-neutral-200 dark:border-edge bg-white dark:bg-surface p-6 text-center">
            <p class="text-sm font-medium text-ink">No batches in the last 180 days</p>
            <p class="mt-1 text-sm text-neutral-500 dark:text-muted">Create a link batch to see deliveries, outcomes, and activity here.</p>
            <a :href="batchesIndexUrl" class="overview-control mt-4 inline-flex items-center justify-center no-underline">Go to Link batches</a>
        </div>

        <div x-show="hasWorkspaceBatches" x-cloak class="space-y-5">
            <x-dashboard.overview.metrics />

            <div class="grid min-w-0 gap-5 xl:grid-cols-3">
                <x-dashboard.overview.delivery-trend />
                <x-dashboard.overview.delivery-outcomes />
            </div>

            <div class="grid min-w-0 items-start gap-5 2xl:grid-cols-[minmax(0,2fr)_minmax(300px,1fr)]">
                <x-dashboard.overview.recent-batches />
                <x-dashboard.overview.recent-activity />
            </div>
        </div>
    </div>
@endsection

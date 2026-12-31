@extends('layouts.dashboard')

@section('title', 'Campaigns')

@section('content')
    <div
        class="batch-workspace domain-workspace min-w-0"
        x-data="campaignForm()"
        x-cloak
        data-campaigns='@json($campaigns)'
        data-domains='@json($domains)'
        data-categories='@json($categories)'
        data-groups='@json($groups)'
        data-login="{{ route('login') }}"
        data-store="{{ route('admin.campaigns.store') }}"
        data-show="{{ url('/admin/campaigns') }}"
        data-analysis="{{ url('/admin/campaigns') }}"
        data-destroy="{{ url('/admin/campaigns') }}"
        data-live-state="{{ route('admin.campaigns.live-state') }}"
        data-auth-user-id="{{ $authUserId }}"
        data-listen-as-admin="@json($listensAsAdmin)"
        data-default-chunksize="{{ $defaultChunksize }}"
    >
        <header class="mb-6 flex flex-wrap items-center justify-between gap-5">
            <div>
                <div class="flex items-center gap-3">
                    <h1 class="text-3xl font-semibold tracking-tight text-ink">Campaigns</h1>
                    <span class="rounded-md border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-2 py-0.5 text-xs tabular-nums text-ink-soft" x-text="campaigns.length" aria-label="Total campaigns"></span>
                </div>
                <p class="mt-2 text-sm text-ink-soft">Build a campaign, pick campaign domains, then paste matching keywords and URLs.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if ($listensAsAdmin)
                    <form method="post" action="{{ route('admin.campaigns.auto-retry-partial') }}">
                        @csrf
                        <button type="submit" class="domain-button">
                            <x-icon name="refresh" class="size-4" /> Retry partial campaigns
                        </button>
                    </form>
                @endif
                <button type="button" class="domain-button domain-button-primary" @click="openCreate">
                    <x-icon name="plus" class="size-4" /> New campaign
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

        <x-dashboard.campaign-list />
        <x-dashboard.campaign-drawer />
        <x-dashboard.campaign-detail-drawer />
        <x-dashboard.campaign-delete-dialog />
        <p class="sr-only" role="status" aria-live="polite" aria-atomic="true" x-text="announcement"></p>
    </div>
@endsection

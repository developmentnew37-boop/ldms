@extends('layouts.dashboard')

@section('title', 'Campaign categories')

@section('content')
    <div
        class="category-workspace min-w-0"
        x-data="campaignCategoryForm()"
        x-cloak
        data-categories='@json($categories)'
        data-login="{{ route('login') }}"
        data-destroy="{{ url('/admin/campaign-categories') }}"
    >
        <header class="mb-6 flex flex-wrap items-center justify-between gap-5">
            <div>
                <div class="flex items-center gap-3">
                    <h1 class="text-3xl font-semibold tracking-tight text-ink">Campaign categories</h1>
                    <span class="rounded-md border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-2 py-0.5 text-xs tabular-nums text-ink-soft" x-text="categories.length" aria-label="Total categories"></span>
                </div>
                <p class="mt-2 text-sm text-ink-soft">Organize your domains. Keep every destination easy to find.</p>
            </div>
            <button type="button" class="category-button category-button-primary" @click="openCreate"><x-icon name="plus" class="size-4" /> New category</button>
        </header>
        <x-dashboard.category-list />
        <x-dashboard.campaign-category-drawer />
        <x-dashboard.category-delete-dialog />
        <p class="sr-only" role="status" aria-live="polite" aria-atomic="true" x-text="announcement"></p>
    </div>
@endsection

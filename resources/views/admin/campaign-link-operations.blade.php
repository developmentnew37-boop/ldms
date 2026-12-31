@extends('layouts.dashboard')

@section('title', ($campaign['name'] ?? 'Campaign').' — Link operations')

@section('content')
    @php
        $rowsMeta = [
            'current_page' => $rows?->currentPage() ?? 1,
            'last_page' => $rows?->lastPage() ?? 1,
            'per_page' => $filters['per_page'],
            'total' => $rows?->total() ?? 0,
            'from' => $rows?->firstItem(),
            'to' => $rows?->lastItem(),
            'status' => $filters['status'],
            'prev_page_url' => $rows?->previousPageUrl(),
            'next_page_url' => $rows?->nextPageUrl(),
        ];
    @endphp

    <div
        class="batch-workspace domain-workspace min-w-0"
        x-data="campaignLinkOperations({
            campaignId: @js((int) $campaign['id']),
            wave: @js($wave),
            rows: @js($rows?->items() ?? []),
            meta: @js($rowsMeta),
            rowsUrl: @js(route('admin.campaigns.link-operations.rows', $campaign['id'])),
            liveStateUrl: @js(route('admin.campaigns.live-state')),
            analysisUrl: @js(route('admin.campaigns.analysis', $campaign['id'])),
            cancelRemoteDeleteUrl: @js(route('admin.campaigns.cancel-remote-delete', $campaign['id'])),
            forceAbandonUrlTemplate: @js(str_replace(
                '/domains/0/',
                '/domains/__DOMAIN__/',
                route('admin.campaigns.domains.force-abandon-link-operation', [$campaign['id'], 0]),
            )),
            summary: @js($summary),
            deletionStatus: @js($campaign['deletion_status'] ?? null),
            hasActiveLinkRemoval: @js((bool) ($campaign['has_active_link_removal'] ?? false)),
            hasActiveLinkUpdate: @js((bool) ($campaign['has_active_link_update'] ?? false)),
            authUserId: @js((int) $authUserId),
            listenAsAdmin: @js((bool) $listensAsAdmin),
        })"
    >
        <header class="mb-6 flex flex-wrap items-start justify-between gap-5">
            <div class="min-w-0">
                <a href="{{ route('admin.campaigns.analysis', $campaign['id']) }}" class="mb-3 inline-flex items-center gap-1 text-sm text-ink-soft hover:text-ink">
                    <x-icon name="chevron" class="size-4 rotate-90" /> Back to analysis
                </a>
                <div class="flex flex-wrap items-center gap-3">
                    <h1 class="text-3xl font-semibold tracking-tight text-ink break-words">{{ $campaign['name'] }}</h1>
                    <span class="batch-status" :data-status="statusSlug(waveTitle())" x-text="waveTitle()"></span>
                </div>
                <p class="mt-2 text-sm text-ink-soft">Per-site status for the active link remove or URL update wave.</p>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <button
                    type="button"
                    class="domain-button"
                    x-show="wave && (hasActiveLinkRemoval || hasActiveLinkUpdate)"
                    x-cloak
                    @click="cancelWave()"
                >
                    Cancel
                </button>
                <form
                    method="POST"
                    action="{{ route('admin.campaigns.retry-link-removals', $campaign['id']) }}"
                    class="inline"
                    x-show="wave === 'removal' && Number((summary?.pending || 0) + (summary?.running || 0) + (summary?.failed || 0)) > 0"
                    x-cloak
                    onsubmit="if (!confirm('Re-queue unfinished site removals (pending, running, and failed)?')) { return false; } this.querySelector('button').disabled = true;"
                >
                    @csrf
                    <input type="hidden" name="return" value="link-operations">
                    <input type="hidden" name="ops_status" :value="statusFilter">
                    <input type="hidden" name="ops_per_page" :value="perPage">
                    <button type="submit" class="domain-button domain-button-primary">Retry</button>
                </form>
                <form
                    method="POST"
                    action="{{ route('admin.campaigns.retry-link-updates', $campaign['id']) }}"
                    class="inline"
                    x-show="wave === 'update' && Number((summary?.pending || 0) + (summary?.running || 0) + (summary?.failed || 0)) > 0"
                    x-cloak
                    onsubmit="if (!confirm('Re-queue unfinished site URL updates (pending, running, and failed)?')) { return false; } this.querySelector('button').disabled = true;"
                >
                    @csrf
                    <input type="hidden" name="return" value="link-operations">
                    <input type="hidden" name="ops_status" :value="statusFilter">
                    <input type="hidden" name="ops_per_page" :value="perPage">
                    <button type="submit" class="domain-button domain-button-primary">Retry</button>
                </form>
                <button type="button" class="domain-button" :disabled="loading" @click="loadRowsPage(rowsApiUrl(meta.current_page || 1))">
                    <x-icon name="refresh" class="size-4" /> Refresh
                </button>
                <p class="w-full text-xs text-amber-700 dark:text-warning sm:w-auto" x-show="!wsLive" x-cloak>
                    Live updates unavailable — use Refresh
                </p>
            </div>
        </header>

        <template x-if="!wave">
            <section class="rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-5 py-10 text-center">
                <p class="text-sm font-medium text-ink">No active link remove or URL update wave</p>
                <p class="mt-2 text-sm text-ink-soft">Site-level details are shown while a wave is running or failed. After a clean success, rows are cleared.</p>
                <a href="{{ route('admin.campaigns.analysis', $campaign['id']) }}" class="domain-button domain-button-primary mt-5 inline-flex">Back to analysis</a>
            </section>
        </template>

        <div x-show="wave" x-cloak>
            <section class="mb-6 rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-4 py-4" aria-label="Wave summary">
                <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase" x-text="waveTitle()"></p>
                <p class="mt-2 text-sm text-ink">
                    <span class="tabular-nums font-semibold" x-text="Number(summary?.link_count || 0).toLocaleString()"></span> link(s) ·
                    <span class="tabular-nums text-green-700 dark:text-success" x-text="Number(summary?.succeeded || 0).toLocaleString()"></span> site ops done ·
                    <span class="tabular-nums" x-text="Number((summary?.pending || 0) + (summary?.running || 0)).toLocaleString()"></span> in flight
                    <template x-if="Number(summary?.failed || 0) > 0">
                        <span> · <span class="tabular-nums text-red-700 dark:text-danger" x-text="Number(summary?.failed || 0).toLocaleString()"></span> failed</span>
                    </template>
                </p>
            </section>

            <section class="overflow-hidden rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface">
                <div class="flex flex-wrap items-end justify-between gap-4 border-b border-neutral-200 dark:border-edge px-5 py-5">
                    <div>
                        <h2 class="text-sm font-semibold text-ink">Site details</h2>
                        <p class="mt-1 text-xs text-ink-soft">Filter by status. Soft failures keep <span class="font-medium">last error</span> while retries continue.</p>
                    </div>
                    <form class="batch-analysis-filters flex w-full flex-wrap items-end gap-3 lg:w-auto" @submit.prevent="applyFilters()">
                        <label class="batch-link-ops-filter-status block">
                            <span class="mb-1 block text-xs font-medium text-ink-soft">Status</span>
                            <select class="domain-select" x-model="statusFilter" :disabled="loading" @change="applyFilters()">
                                <option value="all">All</option>
                                <option value="pending">Pending</option>
                                <option value="running">Running</option>
                                <option value="succeeded">Succeeded</option>
                                <option value="failed">Failed</option>
                            </select>
                        </label>
                        <label class="batch-link-ops-filter-per-page block">
                            <span class="mb-1 block text-xs font-medium text-ink-soft">Per page</span>
                            <select class="domain-select" x-model.number="perPage" :disabled="loading" @change="onPerPageChange()">
                                <option value="25">25</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </select>
                        </label>
                        <button type="submit" class="domain-button domain-button-primary" :disabled="loading">Apply</button>
                    </form>
                </div>

                <p class="px-5 pt-3 text-xs text-ink-soft" x-show="loading" x-cloak>Loading…</p>
                <p class="domain-error mx-5 mt-3" x-show="error !== ''" x-cloak x-text="error"></p>

                <div class="hidden overflow-x-auto sm:block" role="region" aria-label="Link operations table" tabindex="0">
                    <table class="domain-table batch-analysis-table w-full table-fixed text-left text-sm">
                        <thead>
                            <tr>
                                <th class="w-[14%]">Domain</th>
                                <th class="w-[10%]">Keyword</th>
                                <th class="w-[22%]">URL</th>
                                <th class="w-[10%]">Status</th>
                                <th class="w-[7%]">Attempts</th>
                                <th class="w-[14%]">Last error</th>
                                <th class="w-[13%]">Next attempt</th>
                                <th class="w-[10%]">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="row in rows" :key="row.id">
                                <tr>
                                    <td class="break-words font-medium text-ink" x-text="row.domain_name"></td>
                                    <td class="break-words text-ink" x-text="row.keyword || '—'"></td>
                                    <td class="break-all text-ink-soft">
                                        <span x-text="row.url || '—'"></span>
                                        <template x-if="row.to_url">
                                            <span class="mt-1 block text-xs">→ <span x-text="row.to_url"></span></span>
                                        </template>
                                    </td>
                                    <td>
                                        <span class="batch-status" :data-status="statusSlug(row.status)" x-text="statusLabel(row.status)"></span>
                                    </td>
                                    <td class="tabular-nums text-ink" x-text="Number(row.attempts || 0).toLocaleString()"></td>
                                    <td class="break-words text-xs text-red-700 dark:text-danger" x-text="row.last_error || '—'"></td>
                                    <td class="whitespace-nowrap text-xs text-ink-soft" x-text="nextAttemptLabel(row)"></td>
                                    <td>
                                        <form
                                            method="POST"
                                            class="inline"
                                            :action="abandonUrl(row.domain_id)"
                                            x-show="showAbandonForRow(row)"
                                            x-cloak
                                            @submit="if (!confirm('Abandon unfinished work for ' + (row.domain_name || 'this site') + '? Remote changes are not rolled back.')) { $event.preventDefault(); return; } $event.target.querySelector('button').disabled = true;"
                                        >
                                            @csrf
                                            <input type="hidden" name="return" value="link-operations">
                                            <input type="hidden" name="ops_status" :value="statusFilter">
                                            <input type="hidden" name="ops_per_page" :value="perPage">
                                            <button
                                                type="submit"
                                                class="domain-icon-button domain-force-abandon-action"
                                                :title="'Abandon for ' + (row.domain_name || 'site')"
                                                :aria-label="'Abandon unfinished work for ' + (row.domain_name || 'site')"
                                            >
                                                <x-icon name="trash" class="size-4" />
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            </template>
                            <tr x-show="!loading && rows.length === 0">
                                <td colspan="8" class="px-5 py-8 text-center text-sm text-ink-soft">No rows for this filter.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="space-y-3 px-5 py-4 sm:hidden" role="region" aria-label="Link operations cards">
                    <template x-for="row in rows" :key="'m-'+row.id">
                        <article class="rounded-lg border border-neutral-200 dark:border-edge px-4 py-3">
                            <p class="font-medium text-ink break-words" x-text="row.domain_name"></p>
                            <p class="mt-1 text-xs text-ink-soft break-words" x-text="(row.keyword || '—') + ' · ' + (row.url || '—')"></p>
                            <template x-if="row.to_url">
                                <p class="mt-1 text-xs text-ink-soft break-all">→ <span x-text="row.to_url"></span></p>
                            </template>
                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <span class="batch-status" :data-status="statusSlug(row.status)" x-text="statusLabel(row.status)"></span>
                                <span class="text-xs text-ink-soft tabular-nums" x-text="'Attempts ' + Number(row.attempts || 0).toLocaleString()"></span>
                            </div>
                            <p class="mt-2 text-xs text-red-700 dark:text-danger break-words" x-show="row.last_error" x-text="row.last_error"></p>
                            <p class="mt-1 text-xs text-ink-soft" x-text="nextAttemptLabel(row)" x-show="nextAttemptLabel(row) !== '—'"></p>
                            <form
                                method="POST"
                                class="mt-3 inline"
                                :action="abandonUrl(row.domain_id)"
                                x-show="showAbandonForRow(row)"
                                x-cloak
                                @submit="if (!confirm('Abandon unfinished work for ' + (row.domain_name || 'this site') + '? Remote changes are not rolled back.')) { $event.preventDefault(); return; } $event.target.querySelector('button').disabled = true;"
                            >
                                @csrf
                                <input type="hidden" name="return" value="link-operations">
                                <input type="hidden" name="ops_status" :value="statusFilter">
                                <input type="hidden" name="ops_per_page" :value="perPage">
                                <button type="submit" class="domain-button domain-force-abandon-action">Abandon site</button>
                            </form>
                        </article>
                    </template>
                    <p class="py-4 text-center text-sm text-ink-soft" x-show="!loading && rows.length === 0">No rows for this filter.</p>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-neutral-200 dark:border-edge px-5 py-4" x-show="Number(meta.total || 0) > 0">
                    <p class="text-xs text-ink-soft">
                        <span class="tabular-nums" x-text="meta.from ?? 0"></span>–
                        <span class="tabular-nums" x-text="meta.to ?? 0"></span>
                        of
                        <span class="tabular-nums" x-text="Number(meta.total || 0).toLocaleString()"></span>
                    </p>
                    <div class="flex items-center gap-2">
                        <button type="button" class="domain-button" :disabled="loading || meta.current_page <= 1" @click="loadPrevPage()">Previous</button>
                        <button type="button" class="domain-button" :disabled="loading || meta.current_page >= meta.last_page" @click="loadNextPage()">Next</button>
                    </div>
                </div>
            </section>
        </div>
    </div>
@endsection

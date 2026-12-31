@extends('layouts.dashboard')

@section('title', $campaign['name'].' — Analysis')

@section('content')
    @php
        $linksMeta = [
            'current_page' => $linkRows->currentPage(),
            'last_page' => $linkRows->lastPage(),
            'per_page' => $linkRows->perPage(),
            'total' => $linkRows->total(),
            'from' => $linkRows->firstItem(),
            'to' => $linkRows->lastItem(),
            'q' => $linksFilters['q'],
            'prev_page_url' => $linkRows->previousPageUrl(),
            'next_page_url' => $linkRows->nextPageUrl(),
        ];
    @endphp

    <div
        class="batch-workspace domain-workspace min-w-0"
        x-data="campaignAnalysis({
            tab: @js($tab),
            campaignId: @js((int) $campaign['id']),
            campaignStatus: @js($campaign['status']),
            deletionStatus: @js($campaign['deletion_status'] ?? null),
            links: @js($linkRows->items()),
            meta: @js($linksMeta),
            linksUrl: @js(route('admin.campaigns.analysis.links', $campaign['id'])),
            domainsUrl: @js(route('admin.campaigns.analysis.domains', $campaign['id'])),
            liveStateUrl: @js(route('admin.campaigns.live-state')),
            domainFilters: @js([
                'q' => $filters['q'],
                'status' => $filters['status'],
                'per_page' => $filters['per_page'],
                'page' => $domainRows->currentPage(),
            ]),
            deliveryTotal: @js((int) ($campaign['delivery_total'] ?? 0)),
            successCount: @js((int) ($campaign['success_count'] ?? 0)),
            remainingCount: @js((int) ($campaign['remaining_count'] ?? 0)),
            failedCount: @js((int) ($campaign['failed_count'] ?? 0)),
            retryableFailedDomains: @js((int) $retryableFailedDomains),
            indexUrl: @js(route('admin.campaigns.index')),
            pauseUrl: @js(route('admin.campaigns.pause', $campaign['id'])),
            resumeUrl: @js(route('admin.campaigns.resume', $campaign['id'])),
            canPause: @js((bool) ($campaign['can_pause'] ?? false)),
            canResume: @js((bool) ($campaign['can_resume'] ?? false)),
            isPaused: @js((bool) ($campaign['is_paused'] ?? false)),
            canRemoveDomains: @js((bool) ($campaign['can_remove_domains'] ?? false)),
            canRemoveLinks: @js((bool) ($campaign['can_remove_links'] ?? false)),
            canUpdateLinks: @js((bool) ($campaign['can_update_links'] ?? false)),
            cancelRemoteDeleteUrl: @js(route('admin.campaigns.cancel-remote-delete', $campaign['id'])),
            hasActiveRemoteDelete: @js((bool) ($campaign['has_active_remote_delete'] ?? false)),
            hasActiveDomainRemoval: @js((bool) ($campaign['has_active_domain_removal'] ?? false)),
            hasActiveLinkRemoval: @js((bool) ($campaign['has_active_link_removal'] ?? false)),
            hasActiveLinkUpdate: @js((bool) ($campaign['has_active_link_update'] ?? false)),
            hasActiveDeletionWork: @js((bool) ($campaign['has_active_deletion_work'] ?? false)),
            remoteDelete: @js($campaign['remote_delete'] ?? null),
            deletionProgress: @js($campaign['deletion_progress'] ?? null),
            linkRemoval: @js($campaign['link_removal'] ?? null),
            linkUpdate: @js($campaign['link_update'] ?? null),
            domains: @js($domainRows->items()),
            totalDomainsInCampaign: @js((int) ($campaign['total_domains'] ?? 0)),
            totalLinksInCampaign: @js((int) ($campaign['total_links'] ?? 0)),
            pageDomainIds: @js($domainRows->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->values()->all()),
            authUserId: @js((int) $authUserId),
            listenAsAdmin: @js((bool) $listensAsAdmin),
        })"
    >
        <header class="mb-6 flex flex-wrap items-start justify-between gap-5">
            <div class="min-w-0">
                <a href="{{ route('admin.campaigns.index') }}" class="mb-3 inline-flex items-center gap-1 text-sm text-ink-soft hover:text-ink">
                    <x-icon name="chevron" class="size-4 rotate-90" /> Back to campaigns
                </a>
                <div class="flex flex-wrap items-center gap-3">
                    <h1 class="text-3xl font-semibold tracking-tight text-ink break-words">{{ $campaign['name'] }}</h1>
                    <span
                        class="batch-status"
                        :data-status="statusSlug(displayCampaignStatus())"
                        x-text="displayCampaignStatus()"
                    ></span>
                </div>
                <p class="mt-2 text-sm text-ink-soft">{{ $campaign['slug'] }}@if(!empty($campaign['owner'])) · {{ $campaign['owner'] }}@endif</p>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <button
                    type="button"
                    class="domain-button"
                    x-show="canPause"
                    x-cloak
                    :disabled="pauseBusy"
                    @click="pauseCampaign()"
                >
                    <x-icon name="pause" class="size-4" /> Pause
                </button>
                <button
                    type="button"
                    class="domain-button domain-button-primary"
                    x-show="canResume"
                    x-cloak
                    :disabled="pauseBusy"
                    @click="resumeCampaign()"
                >
                    <x-icon name="play" class="size-4" /> Resume
                </button>
                <button
                    type="button"
                    class="domain-button"
                    x-show="hasActiveDomainRemoval"
                    x-cloak
                    @click="cancelDomainRemoval()"
                >
                    Cancel domain removal
                </button>
                <button
                    type="button"
                    class="domain-button"
                    x-show="hasActiveLinkRemoval"
                    x-cloak
                    @click="cancelLinkRemoval()"
                >
                    Cancel link removal
                </button>
                <button
                    type="button"
                    class="domain-button"
                    x-show="hasActiveLinkUpdate"
                    x-cloak
                    @click="cancelLinkUpdate()"
                >
                    Cancel link update
                </button>
                <form
                    method="POST"
                    action="{{ route('admin.campaigns.retry-link-removals', $campaign['id']) }}"
                    class="inline"
                    x-show="hasActiveLinkRemoval && Number((linkRemoval?.pending || 0) + (linkRemoval?.running || 0) + (linkRemoval?.failed || 0)) > 0"
                    x-cloak
                    onsubmit="if (!confirm('Re-queue unfinished site removals (pending, running, and failed)?')) { return false; } this.querySelector('button').disabled = true;"
                >
                    @csrf
                    <input type="hidden" name="q" value="{{ $filters['q'] }}">
                    <input type="hidden" name="status" value="{{ $filters['status'] }}">
                    <input type="hidden" name="per_page" value="{{ $filters['per_page'] }}">
                    <input type="hidden" name="links_q" value="{{ $linksFilters['q'] }}">
                    <input type="hidden" name="links_per_page" value="{{ $linksFilters['per_page'] }}">
                    <input type="hidden" name="tab" value="links">
                    <button type="submit" class="domain-button domain-button-primary">Retry link removals</button>
                </form>
                <form
                    method="POST"
                    action="{{ route('admin.campaigns.retry-link-updates', $campaign['id']) }}"
                    class="inline"
                    x-show="hasActiveLinkUpdate && Number((linkUpdate?.pending || 0) + (linkUpdate?.running || 0) + (linkUpdate?.failed || 0)) > 0"
                    x-cloak
                    onsubmit="if (!confirm('Re-queue unfinished site URL updates (pending, running, and failed)?')) { return false; } this.querySelector('button').disabled = true;"
                >
                    @csrf
                    <input type="hidden" name="q" value="{{ $filters['q'] }}">
                    <input type="hidden" name="status" value="{{ $filters['status'] }}">
                    <input type="hidden" name="per_page" value="{{ $filters['per_page'] }}">
                    <input type="hidden" name="links_q" value="{{ $linksFilters['q'] }}">
                    <input type="hidden" name="links_per_page" value="{{ $linksFilters['per_page'] }}">
                    <input type="hidden" name="tab" value="links">
                    <button type="submit" class="domain-button domain-button-primary">Retry link updates</button>
                </form>
                <form
                    method="POST"
                    action="{{ route('admin.campaigns.retry-failed', $campaign['id']) }}"
                    class="inline"
                    x-show="!hasActiveDeletionWork && !isPaused"
                    x-cloak
                    onsubmit="if (!confirm('Retry all failed domains for this campaign?')) { return false; } this.querySelector('[data-retry-submit]').disabled = true;"
                >
                    @csrf
                    <input type="hidden" name="q" value="{{ $filters['q'] }}">
                    <input type="hidden" name="status" value="{{ $filters['status'] }}">
                    <input type="hidden" name="per_page" value="{{ $filters['per_page'] }}">
                    <input type="hidden" name="links_q" value="{{ $linksFilters['q'] }}">
                    <input type="hidden" name="links_per_page" value="{{ $linksFilters['per_page'] }}">
                    <input type="hidden" name="tab" value="{{ $tab }}">
                    <button
                        type="submit"
                        data-retry-submit
                        class="domain-button domain-button-primary"
                        :disabled="retryableFailedDomains < 1"
                    >
                        <x-icon name="refresh" class="size-4" /> Retry failed domains
                        <span class="tabular-nums" x-show="retryableFailedDomains > 0" x-cloak x-text="'(' + retryableFailedDomains + ')'"></span>
                    </button>
                </form>
                <a
                    href="{{ route('admin.campaigns.analysis', [
                        'campaign' => $campaign['id'],
                        'q' => $filters['q'],
                        'status' => $filters['status'],
                        'per_page' => $filters['per_page'],
                        'links_q' => $linksFilters['q'],
                        'links_per_page' => $linksFilters['per_page'],
                        'tab' => $tab,
                    ]) }}"
                    class="domain-button"
                >
                    <x-icon name="refresh" class="size-4" /> Refresh
                </a>
                <p
                    class="w-full text-xs text-amber-700 dark:text-warning sm:w-auto"
                    x-show="!wsLive"
                    x-cloak
                >
                    Live updates unavailable — use Refresh
                </p>
            </div>
        </header>

        <section class="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4" aria-label="Campaign summary">
            <div class="rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-4 py-4">
                <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase">Deliveries</p>
                <p class="mt-2 text-2xl font-semibold tabular-nums text-ink" x-text="Number(deliveryTotal).toLocaleString()">{{ number_format($campaign['delivery_total']) }}</p>
                <p class="mt-1 text-xs text-ink-soft">{{ number_format($campaign['total_links']) }} client links · {{ number_format($campaign['links_per_site']) }} per site · {{ number_format($campaign['total_domains']) }} domains</p>
            </div>
            <div class="rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-4 py-4">
                <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase">Distributed</p>
                <p class="mt-2 text-2xl font-semibold tabular-nums text-green-700 dark:text-success" x-text="Number(successCount).toLocaleString()">{{ number_format($campaign['success_count']) }}</p>
            </div>
            <div class="rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-4 py-4">
                <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase">Queued</p>
                <p class="mt-2 text-2xl font-semibold tabular-nums text-ink" x-text="Number(remainingCount).toLocaleString()">{{ number_format($campaign['remaining_count']) }}</p>
            </div>
            <div class="rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-4 py-4">
                <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase">Failed</p>
                <p class="mt-2 text-2xl font-semibold tabular-nums text-red-700 dark:text-danger" x-text="Number(failedCount).toLocaleString()">{{ number_format($campaign['failed_count']) }}</p>
            </div>
        </section>

        <section
            class="mb-6 rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-4 py-4"
            aria-label="Remote delete summary"
            x-show="remoteDelete"
            x-cloak
        >
            <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase" x-text="hasActiveDomainRemoval ? 'Removing domains' : 'Remote wipe'">{{ ! empty($campaign['has_active_domain_removal']) ? 'Removing domains' : 'Remote wipe' }}</p>
            <p class="mt-2 text-xs text-ink-soft">
                Deletion started:
                <span x-text="formatDeletionDate(deletionProgress?.started_at)">{{ $campaign['deletion_progress']['started_at'] ?? '—' }}</span>
                · Last site finished:
                <span x-text="formatDeletionDate(deletionProgress?.last_site_finished_at)">{{ $campaign['deletion_progress']['last_site_finished_at'] ?? '—' }}</span>
            </p>
            <p class="mt-1 text-sm text-ink" x-show="deletionProgress?.summary" x-cloak x-text="deletionProgress?.summary || ''">{{ $campaign['deletion_progress']['summary'] ?? '' }}</p>
            <p class="mt-2 text-sm text-ink" :class="{ 'batch-wipe-pulse': remoteDeletePulse }">
                <span class="font-semibold tabular-nums" x-text="Number(remoteDelete?.deleted_sum || 0).toLocaleString()"></span>
                of
                <span class="tabular-nums" x-text="Number(remoteDelete?.expected_sum || 0).toLocaleString()"></span>
                links wiped ·
                <span class="tabular-nums" x-text="Number(remoteDelete?.domains_done || 0).toLocaleString() + '/' + Number(remoteDelete?.domains_total || 0).toLocaleString()"></span>
                sites done
                <template x-if="Number(remoteDelete?.remaining_sum || 0) > 0">
                    <span> · <span class="tabular-nums" x-text="Number(remoteDelete?.remaining_sum || 0).toLocaleString()"></span> remaining</span>
                </template>
            </p>
        </section>

        <section
            class="mb-6 rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-4 py-4"
            aria-label="Link removal summary"
            x-show="linkRemoval"
            x-cloak
        >
            <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase">Removing links</p>
            <p class="mt-2 text-xs text-ink-soft">
                Deletion started:
                <span x-text="formatDeletionDate(deletionProgress?.started_at)">{{ $campaign['deletion_progress']['started_at'] ?? '—' }}</span>
                · Last site finished:
                <span x-text="formatDeletionDate(deletionProgress?.last_site_finished_at)">{{ $campaign['deletion_progress']['last_site_finished_at'] ?? '—' }}</span>
            </p>
            <p class="mt-1 text-sm text-ink" x-show="deletionProgress?.summary" x-cloak x-text="deletionProgress?.summary || ''">{{ $campaign['deletion_progress']['summary'] ?? '' }}</p>
            <p class="mt-2 text-sm text-ink">
                <span class="tabular-nums font-semibold" x-text="Number(linkRemoval?.link_count || 0).toLocaleString()"></span> link(s) ·
                <span class="tabular-nums text-green-700 dark:text-success" x-text="Number(linkRemoval?.succeeded || 0).toLocaleString()"></span> site ops done ·
                <span class="tabular-nums" x-text="Number((linkRemoval?.pending || 0) + (linkRemoval?.running || 0)).toLocaleString()"></span> in flight
                <template x-if="Number(linkRemoval?.failed || 0) > 0">
                    <span> · <span class="tabular-nums text-red-700 dark:text-danger" x-text="Number(linkRemoval?.failed || 0).toLocaleString()"></span> failed</span>
                </template>
            </p>
            <p class="mt-1 text-xs text-ink-soft" x-show="waveNextAttemptLabel(linkRemoval)" x-cloak x-text="waveNextAttemptLabel(linkRemoval)"></p>
            <p class="mt-1 text-xs text-ink-soft">Cancel stops remaining work; sites already wiped are not restored.</p>
            <a
                href="{{ route('admin.campaigns.link-operations', $campaign['id']) }}"
                class="mt-3 inline-flex text-sm font-medium text-ink underline-offset-2 hover:underline"
            >View site details</a>
        </section>

        <section
            class="mb-6 rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-4 py-4"
            aria-label="Link update summary"
            x-show="linkUpdate"
            x-cloak
        >
            <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase">Updating link URLs</p>
            <p class="mt-2 text-xs text-ink-soft">
                Deletion started:
                <span x-text="formatDeletionDate(deletionProgress?.started_at)">{{ $campaign['deletion_progress']['started_at'] ?? '—' }}</span>
                · Last site finished:
                <span x-text="formatDeletionDate(deletionProgress?.last_site_finished_at)">{{ $campaign['deletion_progress']['last_site_finished_at'] ?? '—' }}</span>
            </p>
            <p class="mt-1 text-sm text-ink" x-show="deletionProgress?.summary" x-cloak x-text="deletionProgress?.summary || ''">{{ $campaign['deletion_progress']['summary'] ?? '' }}</p>
            <p class="mt-2 text-sm text-ink">
                <span class="tabular-nums font-semibold" x-text="Number(linkUpdate?.link_count || 0).toLocaleString()"></span> link(s) ·
                <span class="tabular-nums text-green-700 dark:text-success" x-text="Number(linkUpdate?.succeeded || 0).toLocaleString()"></span> site ops done ·
                <span class="tabular-nums" x-text="Number((linkUpdate?.pending || 0) + (linkUpdate?.running || 0)).toLocaleString()"></span> in flight
                <template x-if="Number(linkUpdate?.failed || 0) > 0">
                    <span> · <span class="tabular-nums text-red-700 dark:text-danger" x-text="Number(linkUpdate?.failed || 0).toLocaleString()"></span> failed</span>
                </template>
            </p>
            <p class="mt-1 text-xs text-ink-soft" x-show="waveNextAttemptLabel(linkUpdate)" x-cloak x-text="waveNextAttemptLabel(linkUpdate)"></p>
            <p class="mt-1 text-xs text-ink-soft">Cancel stops remaining work; remotes already updated are not rolled back.</p>
            <a
                href="{{ route('admin.campaigns.link-operations', $campaign['id']) }}"
                class="mt-3 inline-flex text-sm font-medium text-ink underline-offset-2 hover:underline"
            >View site details</a>
        </section>

        <section class="overflow-hidden rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface">
            <div class="batch-analysis-tabs" role="tablist" aria-label="Analysis sections">
                <button
                    type="button"
                    role="tab"
                    class="batch-analysis-tab"
                    :class="tab === 'domains' && 'is-active'"
                    :aria-selected="tab === 'domains'"
                    @click="setTab('domains')"
                >
                    Domains
                    <span class="batch-analysis-tab-count tabular-nums">{{ number_format($campaign['total_domains']) }}</span>
                </button>
                <button
                    type="button"
                    role="tab"
                    class="batch-analysis-tab"
                    :class="tab === 'links' && 'is-active'"
                    :aria-selected="tab === 'links'"
                    @click="setTab('links')"
                >
                    Links
                    <span class="batch-analysis-tab-count tabular-nums">{{ number_format($campaign['total_links']) }}</span>
                </button>
            </div>

            <div x-show="tab === 'links'" x-cloak role="tabpanel">
                <div class="flex flex-wrap items-end justify-between gap-4 border-b border-neutral-200 dark:border-edge px-5 py-5">
                    <div>
                        <h2 class="text-sm font-semibold text-ink">Links in this campaign</h2>
                        <p class="mt-1 text-xs text-ink-soft">Keyword and URL pairs. Search, per page, and paging update without refreshing the whole page.</p>
                    </div>
                    <form
                        class="batch-analysis-filters flex w-full flex-wrap items-end gap-3 lg:w-auto"
                        @submit.prevent="applyLinksFilters()"
                    >
                        <label class="batch-analysis-filter-search block min-w-48 flex-1">
                            <span class="mb-1 block text-xs font-medium text-ink-soft">Search links</span>
                            <input
                                type="search"
                                x-model="linksQ"
                                placeholder="Keyword or URL"
                                class="domain-search"
                                :disabled="loading"
                            >
                        </label>
                        <label class="batch-analysis-filter-per-page block">
                            <span class="mb-1 block text-xs font-medium text-ink-soft">Per page</span>
                            <select
                                class="domain-select"
                                x-model.number="linksPerPage"
                                :disabled="loading"
                                @change="onLinksPerPageChange()"
                            >
                                <option value="10">10</option>
                                <option value="25">25</option>
                                <option value="50">50</option>
                            </select>
                        </label>
                        <button type="submit" class="domain-button domain-button-primary" :disabled="loading">Apply</button>
                        <button
                            type="button"
                            class="domain-button"
                            x-show="hasActiveLinksFilters"
                            x-cloak
                            :disabled="loading"
                            @click="clearLinksFilters()"
                        >Clear</button>
                    </form>
                </div>

                <p class="px-5 pt-3 text-xs text-ink-soft" x-show="loading" x-cloak>Loading links…</p>
                <p class="domain-error mx-5 mt-3" x-show="error !== ''" x-cloak x-text="error"></p>

                <form
                    id="batch-update-link-form"
                    method="POST"
                    action="{{ route('admin.campaigns.update-link', $campaign['id']) }}"
                    class="hidden"
                >
                    @csrf
                    <input type="hidden" name="q" value="{{ $filters['q'] }}">
                    <input type="hidden" name="status" value="{{ $filters['status'] }}">
                    <input type="hidden" name="per_page" value="{{ $filters['per_page'] }}">
                    <input type="hidden" name="links_q" value="{{ $linksFilters['q'] }}">
                    <input type="hidden" name="links_per_page" value="{{ $linksFilters['per_page'] }}">
                    <input type="hidden" name="tab" value="links">
                    <input type="hidden" name="link_id" :value="updatingLinkId ?? ''">
                    <input type="hidden" name="updated_url" :value="updatingUrlDraft">
                </form>

                <template x-if="canRemoveLinks || canUpdateLinks">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-neutral-200 dark:border-edge px-5 py-3">
                        <p class="text-xs text-ink-soft">Select links for bulk remove, or use edit/trash. URL edits update remotes first.</p>
                        <button
                            type="submit"
                            form="batch-remove-links-form"
                            class="domain-button domain-button-primary"
                            x-show="canRemoveLinks"
                            :disabled="selectedLinkIds.length < 1 || removingLinkId !== null || updatingLinkId !== null || loading"
                            @click="confirmRemoveLinks($event)"
                        >
                            Remove from campaign
                            <span class="tabular-nums" x-text="selectedLinkIds.length > 0 ? '(' + selectedLinkIds.length + ')' : ''"></span>
                        </button>
                    </div>
                </template>

                <form
                    id="batch-remove-links-form"
                    method="POST"
                    action="{{ route('admin.campaigns.remove-links', $campaign['id']) }}"
                    class="hidden"
                >
                    @csrf
                    <input type="hidden" name="q" value="{{ $filters['q'] }}">
                    <input type="hidden" name="status" value="{{ $filters['status'] }}">
                    <input type="hidden" name="per_page" value="{{ $filters['per_page'] }}">
                    <input type="hidden" name="links_q" value="{{ $linksFilters['q'] }}">
                    <input type="hidden" name="links_per_page" value="{{ $linksFilters['per_page'] }}">
                    <input type="hidden" name="tab" value="links">
                    <template x-for="id in selectedLinkIds" :key="'rm-'+id">
                        <input type="hidden" name="link_ids[]" :value="id">
                    </template>
                </form>

                <div class="hidden overflow-x-auto sm:block" role="region" aria-label="Campaign links table" tabindex="0">
                    <table class="domain-table batch-analysis-table batch-analysis-links-table w-full table-fixed text-left text-sm">
                        <thead>
                            <tr>
                                <th scope="col" class="w-10" x-show="canRemoveLinks">
                                    <input
                                        type="checkbox"
                                        class="rounded border-neutral-300"
                                        aria-label="Select all links on this page"
                                        @change="toggleAllLinksOnPage($event)"
                                        :checked="pageLinkIds.length > 0 && pageLinkIds.every((id) => selectedLinkIds.includes(id))"
                                        :disabled="removingLinkId !== null || loading"
                                    >
                                </th>
                                <th scope="col" class="batch-col-serial">#</th>
                                <th scope="col" class="batch-col-keyword">Keyword</th>
                                <th scope="col" class="batch-col-url">URL</th>
                                <th scope="col" class="batch-col-metric text-right">Chunk</th>
                                <th scope="col" class="batch-col-nofollow text-right">Nofollow</th>
                                <th scope="col" class="batch-col-actions whitespace-nowrap text-right" x-show="canRemoveLinks || canUpdateLinks">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="link in links" :key="link.id">
                                <tr>
                                    <td class="w-10" x-show="canRemoveLinks">
                                        <input
                                            type="checkbox"
                                            class="rounded border-neutral-300"
                                            :value="link.id"
                                            x-model.number="selectedLinkIds"
                                            :disabled="removingLinkId !== null || updatingLinkId !== null || loading"
                                            :aria-label="'Select ' + link.url"
                                        >
                                    </td>
                                    <td class="batch-col-serial tabular-nums text-ink-soft" x-text="link.serial"></td>
                                    <th scope="row" class="batch-col-keyword font-normal">
                                        <span class="block break-words text-ink" x-text="link.keyword" :title="link.keyword"></span>
                                    </th>
                                    <td class="batch-col-url">
                                        <a
                                            :href="link.url"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="block break-all text-ink underline-offset-2 hover:underline"
                                            x-text="link.url"
                                            :title="link.url"
                                        ></a>
                                    </td>
                                    <td class="batch-col-metric text-right tabular-nums text-ink-soft" x-text="link.chunk_id"></td>
                                    <td class="batch-col-nofollow text-right tabular-nums text-ink-soft" x-text="link.nofollow ? 'Yes' : 'No'"></td>
                                    <td class="batch-col-actions text-right" x-show="canRemoveLinks || canUpdateLinks">
                                        <div class="inline-flex items-center justify-end gap-1">
                                            <button
                                                type="button"
                                                class="domain-icon-button"
                                                x-show="canUpdateLinks"
                                                :title="'Update URL for ' + link.url"
                                                :aria-label="'Update URL for ' + link.url"
                                                :disabled="removingLinkId !== null || updatingLinkId !== null || loading || hasActiveDeletionWork"
                                                @click="openUpdateLinkModal(link.id, link.url, link.keyword)"
                                            >
                                                <x-icon name="pencil" class="size-4" />
                                            </button>
                                            <button
                                                type="button"
                                                class="domain-icon-button domain-delete-action"
                                                x-show="canRemoveLinks"
                                                :title="'Remove ' + link.url + ' from campaign'"
                                                :aria-label="'Remove ' + link.url + ' from campaign'"
                                                :disabled="removingLinkId !== null || updatingLinkId !== null || loading"
                                                @click="removeSingleLink(link.id, link.url)"
                                            >
                                                <x-icon name="trash" class="size-4" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <p class="px-5 py-16 text-center text-sm text-ink-soft" x-show="links.length === 0" x-cloak>No links match these filters.</p>
                </div>

                <div class="space-y-3 px-4 py-4 sm:hidden">
                    <template x-for="link in links" :key="'m-'+link.id">
                        <article class="rounded-lg border border-neutral-200 dark:border-edge bg-white dark:bg-surface p-4">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <label class="mb-2 inline-flex items-center gap-2 text-xs text-ink-soft" x-show="canRemoveLinks">
                                        <input
                                            type="checkbox"
                                            class="rounded border-neutral-300"
                                            :value="link.id"
                                            x-model.number="selectedLinkIds"
                                            :disabled="removingLinkId !== null || updatingLinkId !== null || loading"
                                        >
                                        Select
                                    </label>
                                    <p class="text-[10px] tabular-nums text-ink-soft" x-text="'#' + link.serial"></p>
                                    <h3 class="mt-1 break-words text-sm font-semibold text-ink" x-text="link.keyword" :title="link.keyword"></h3>
                                    <a
                                        :href="link.url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="mt-2 block break-all text-xs text-ink-soft underline-offset-2 hover:underline"
                                        x-text="link.url"
                                        :title="link.url"
                                    ></a>
                                </div>
                                <div class="inline-flex shrink-0 items-center gap-1">
                                    <button
                                        type="button"
                                        class="domain-icon-button"
                                        x-show="canUpdateLinks"
                                        :title="'Update URL for ' + link.url"
                                        :aria-label="'Update URL for ' + link.url"
                                        :disabled="removingLinkId !== null || updatingLinkId !== null || loading || hasActiveDeletionWork"
                                        @click="openUpdateLinkModal(link.id, link.url, link.keyword)"
                                    >
                                        <x-icon name="pencil" class="size-4" />
                                    </button>
                                    <button
                                        type="button"
                                        class="domain-icon-button domain-delete-action"
                                        x-show="canRemoveLinks"
                                        :title="'Remove ' + link.url + ' from campaign'"
                                        :aria-label="'Remove ' + link.url + ' from campaign'"
                                        :disabled="removingLinkId !== null || updatingLinkId !== null || loading"
                                        @click="removeSingleLink(link.id, link.url)"
                                    >
                                        <x-icon name="trash" class="size-4" />
                                    </button>
                                </div>
                            </div>
                            <dl class="mt-3 grid grid-cols-2 gap-2 text-center text-xs">
                                <div>
                                    <dt class="text-ink-soft">Chunk</dt>
                                    <dd class="mt-1 font-semibold tabular-nums text-ink" x-text="link.chunk_id"></dd>
                                </div>
                                <div>
                                    <dt class="text-ink-soft">Nofollow</dt>
                                    <dd class="mt-1 font-semibold text-ink" x-text="link.nofollow ? 'Yes' : 'No'"></dd>
                                </div>
                            </dl>
                        </article>
                    </template>
                    <p class="rounded-lg border border-dashed border-neutral-200 dark:border-edge px-4 py-10 text-center text-sm text-ink-soft" x-show="links.length === 0" x-cloak>No links match these filters.</p>
                </div>

                <footer class="flex flex-wrap items-center justify-between gap-4 border-t border-neutral-200 dark:border-edge px-5 py-4 text-xs text-ink-soft" x-show="meta.total > 0" x-cloak>
                    <p>
                        <span class="font-medium tabular-nums text-ink" x-text="(meta.from ?? 0) + '–' + (meta.to ?? 0)"></span>
                        of <span class="tabular-nums" x-text="meta.total"></span> links
                    </p>
                    <nav class="flex items-center gap-2" aria-label="Links pagination">
                        <button
                            type="button"
                            class="domain-icon-button"
                            :class="meta.current_page <= 1 && 'pointer-events-none opacity-40'"
                            :disabled="meta.current_page <= 1 || loading"
                            aria-label="Previous links page"
                            @click="loadPrevLinksPage()"
                        >
                            <x-icon name="chevron" class="size-4 rotate-90" />
                        </button>
                        <span class="min-w-16 text-center tabular-nums" x-text="meta.current_page + ' / ' + meta.last_page"></span>
                        <button
                            type="button"
                            class="domain-icon-button"
                            :class="meta.current_page >= meta.last_page && 'pointer-events-none opacity-40'"
                            :disabled="meta.current_page >= meta.last_page || loading"
                            aria-label="Next links page"
                            @click="loadNextLinksPage()"
                        >
                            <x-icon name="chevron" class="size-4 -rotate-90" />
                        </button>
                    </nav>
                </footer>
            </div>

            <div x-show="tab === 'domains'" role="tabpanel">
                <div class="flex flex-wrap items-end justify-between gap-4 border-b border-neutral-200 dark:border-edge px-5 py-5">
                    <div>
                        <h2 id="analysis-domains-heading" class="text-sm font-semibold text-ink">Domain results</h2>
                        <p class="mt-1 text-xs text-ink-soft">Paginated view for large campaigns. Filter by name or status.</p>
                    </div>
                    <form method="GET" action="{{ route('admin.campaigns.analysis', $campaign['id']) }}" class="batch-analysis-filters flex w-full flex-wrap items-end gap-3 lg:w-auto">
                        <input type="hidden" name="tab" value="domains">
                        <input type="hidden" name="links_q" value="{{ $linksFilters['q'] }}">
                        <input type="hidden" name="links_per_page" value="{{ $linksFilters['per_page'] }}">
                        <label class="batch-analysis-filter-search block min-w-48 flex-1">
                            <span class="mb-1 block text-xs font-medium text-ink-soft">Search domains</span>
                            <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Domain name or id" class="domain-search">
                        </label>
                        <label class="batch-analysis-filter-status block">
                            <span class="mb-1 block text-xs font-medium text-ink-soft">Status</span>
                            <select name="status" class="domain-select">
                                <option value="all" @selected($filters['status'] === 'all')>All</option>
                                <option value="queued" @selected($filters['status'] === 'queued')>Queued</option>
                                <option value="processing" @selected($filters['status'] === 'processing')>Processing</option>
                                <option value="completed" @selected($filters['status'] === 'completed')>Completed</option>
                                <option value="failed" @selected($filters['status'] === 'failed')>Failed</option>
                                <option value="completed_with_failures" @selected($filters['status'] === 'completed_with_failures')>Completed with failures</option>
                                <option value="links_deleted" @selected($filters['status'] === 'links_deleted')>Remote links deleted</option>
                                <option value="deleting_links" @selected($filters['status'] === 'deleting_links')>Remote deleting</option>
                                <option value="delete_failed" @selected($filters['status'] === 'delete_failed')>Remote delete failed</option>
                            </select>
                        </label>
                        <label class="batch-analysis-filter-per-page block">
                            <span class="mb-1 block text-xs font-medium text-ink-soft">Per page</span>
                            <select name="per_page" class="domain-select">
                                <option value="10" @selected($filters['per_page'] === 10)>10</option>
                                <option value="25" @selected($filters['per_page'] === 25)>25</option>
                                <option value="50" @selected($filters['per_page'] === 50)>50</option>
                            </select>
                        </label>
                        <button type="submit" class="domain-button domain-button-primary">Apply</button>
                        @if($filters['q'] !== '' || $filters['status'] !== 'all' || $filters['per_page'] !== 25)
                            <a
                                href="{{ route('admin.campaigns.analysis', [
                                    'campaign' => $campaign['id'],
                                    'tab' => 'domains',
                                    'links_q' => $linksFilters['q'],
                                    'links_per_page' => $linksFilters['per_page'],
                                ]) }}"
                                class="domain-button"
                            >Clear</a>
                        @endif
                    </form>
                </div>

                @if($campaign['can_remove_domains'] ?? false)
                    <div
                        class="flex flex-wrap items-end justify-between gap-3 border-b border-neutral-200 dark:border-edge px-4 py-3"
                        x-show="selectedDomainIds.length > 0"
                        x-cloak
                    >
                        <div class="min-w-0 space-y-2">
                            <p class="text-xs text-ink-soft">Select domains on this page for bulk remove, or use the trash icon. Works while distribution is still running.</p>
                            <fieldset class="batch-choice-group" :disabled="removingDomainId !== null">
                                <legend class="sr-only">Domain removal mode</legend>
                                <label
                                    class="batch-choice"
                                    :class="{ 'is-selected': domainRemovalMode === 'wipe' }"
                                >
                                    <span class="batch-choice-radio" aria-hidden="true">
                                        <span class="batch-choice-radio-dot"></span>
                                    </span>
                                    <input
                                        type="radio"
                                        class="batch-choice-input"
                                        name="domain-removal-mode"
                                        value="wipe"
                                        x-model="domainRemovalMode"
                                    >
                                    <span class="batch-choice-copy">
                                        <span class="batch-choice-title">Wipe remotes then remove</span>
                                        <span class="batch-choice-hint">For reachable sites with published links.</span>
                                    </span>
                                </label>
                                <label
                                    class="batch-choice"
                                    :class="{ 'is-selected': domainRemovalMode === 'local' }"
                                >
                                    <span class="batch-choice-radio" aria-hidden="true">
                                        <span class="batch-choice-radio-dot"></span>
                                    </span>
                                    <input
                                        type="radio"
                                        class="batch-choice-input"
                                        name="domain-removal-mode"
                                        value="local"
                                        x-model="domainRemovalMode"
                                    >
                                    <span class="batch-choice-copy">
                                        <span class="batch-choice-title">Detach only (site dead)</span>
                                        <span class="batch-choice-hint">No remote wipe — use for suspended/terminated sites.</span>
                                    </span>
                                </label>
                            </fieldset>
                        </div>
                        <button
                            type="submit"
                            form="batch-remove-domains-form"
                            class="domain-button domain-button-primary"
                            :disabled="selectedDomainIds.length < 1 || removingDomainId !== null"
                            @click="confirmRemoveDomains($event)"
                        >
                            Remove from campaign
                            <span class="tabular-nums" x-text="selectedDomainIds.length > 0 ? '(' + selectedDomainIds.length + ')' : ''"></span>
                        </button>
                    </div>

                    <form
                        id="batch-remove-domains-form"
                        method="POST"
                        action="{{ route('admin.campaigns.remove-domains', $campaign['id']) }}"
                        class="hidden"
                    >
                        @csrf
                        <input type="hidden" name="q" value="{{ $filters['q'] }}">
                        <input type="hidden" name="status" value="{{ $filters['status'] }}">
                        <input type="hidden" name="per_page" value="{{ $filters['per_page'] }}">
                        <input type="hidden" name="links_q" value="{{ $linksFilters['q'] }}">
                        <input type="hidden" name="links_per_page" value="{{ $linksFilters['per_page'] }}">
                        <input type="hidden" name="tab" value="domains">
                        <input type="hidden" name="removal_mode" :value="domainRemovalMode">
                        <template x-for="id in selectedDomainIds" :key="id">
                            <input type="hidden" name="domain_ids[]" :value="id">
                        </template>
                    </form>
                @endif

                <div class="hidden overflow-x-auto sm:block" role="region" aria-label="Domain results table" tabindex="0">
                    <table class="domain-table batch-analysis-table w-full table-fixed text-left text-sm">
                        <thead>
                            <tr>
                                @if($campaign['can_remove_domains'] ?? false)
                                    <th scope="col" class="w-10">
                                        <input
                                            type="checkbox"
                                            class="rounded border-neutral-300"
                                            aria-label="Select all domains on this page"
                                            @change="toggleAllDomainsOnPage($event)"
                                            :checked="pageDomainIds.length > 0 && pageDomainIds.every((id) => selectedDomainIds.includes(id))"
                                            :disabled="removingDomainId !== null"
                                        >
                                    </th>
                                @endif
                                <th scope="col" class="batch-col-serial">#</th>
                                <th scope="col" class="batch-col-name">Domain</th>
                                <th scope="col" class="batch-col-status">Status</th>
                                <th scope="col" class="batch-col-metric text-right">Distributed</th>
                                <th scope="col" class="batch-col-metric text-right">Failed</th>
                                <th scope="col" class="batch-col-metric text-right">Total</th>
                                <th scope="col" class="batch-col-metric text-right">Chunks</th>
                                <th scope="col" class="batch-col-metric text-right">Attempts</th>
                                <th scope="col" class="batch-col-actions whitespace-nowrap text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($domainRows as $domain)
                                <tr>
                                    @if($campaign['can_remove_domains'] ?? false)
                                        <td class="w-10">
                                            <input
                                                type="checkbox"
                                                value="{{ $domain['id'] }}"
                                                class="rounded border-neutral-300"
                                                aria-label="Select {{ $domain['name'] }}"
                                                x-model.number="selectedDomainIds"
                                                :disabled="removingDomainId !== null"
                                            >
                                        </td>
                                    @endif
                                    <td class="batch-col-serial tabular-nums text-ink-soft">{{ $domainRows->firstItem() + $loop->index }}</td>
                                    <th scope="row" class="batch-col-name font-normal">
                                        <span class="block font-medium break-words text-ink">{{ $domain['name'] }}</span>
                                        <span class="mt-1 block text-xs text-ink-soft">#{{ $domain['id'] }}</span>
                                        <span
                                            class="mt-1 block text-xs text-ink-soft"
                                            x-show="showsRemoteWipe({{ (int) $domain['id'] }})"
                                            x-cloak
                                            x-text="'Remote wiped: ' + Number(domainRow({{ (int) $domain['id'] }})?.remote_deleted_count || 0).toLocaleString()"
                                        >Remote wiped: {{ number_format((int) ($domain['remote_deleted_count'] ?? 0)) }}</span>
                                        <span
                                            class="mt-1 block line-clamp-2 text-xs text-red-700 dark:text-danger"
                                            x-show="Boolean(domainRow({{ (int) $domain['id'] }})?.error)"
                                            x-cloak
                                            :title="domainRow({{ (int) $domain['id'] }})?.error || ''"
                                            x-text="domainRow({{ (int) $domain['id'] }})?.error || ''"
                                        >{{ $domain['error'] ?? '' }}</span>
                                        <span
                                            class="mt-1 block text-xs text-ink-soft"
                                            x-show="Boolean(nextAttemptLabel({{ (int) $domain['id'] }}))"
                                            x-cloak
                                            x-text="nextAttemptLabel({{ (int) $domain['id'] }})"
                                        >@php($nextAttemptLabel = (string) ($domain['next_attempt_label'] ?? '')){{ str_starts_with($nextAttemptLabel, 'in ') ? 'Next attempt '.$nextAttemptLabel : $nextAttemptLabel }}</span>
                                    </th>
                                    <td class="batch-col-status">
                                        <span
                                            class="batch-status"
                                            :data-status="statusSlug(domainRow({{ (int) $domain['id'] }})?.status)"
                                            x-text="domainRow({{ (int) $domain['id'] }})?.status || @js($domain['status'])"
                                        >{{ $domain['status'] }}</span>
                                    </td>
                                    <td class="batch-col-metric text-right tabular-nums text-green-700 dark:text-success" x-text="Number(domainRow({{ (int) $domain['id'] }})?.completed_links || 0).toLocaleString()">{{ number_format($domain['completed_links']) }}</td>
                                    <td class="batch-col-metric text-right tabular-nums text-red-700 dark:text-danger" x-text="Number(domainRow({{ (int) $domain['id'] }})?.failed_links || 0).toLocaleString()">{{ number_format($domain['failed_links']) }}</td>
                                    <td class="batch-col-metric text-right tabular-nums text-ink-soft">{{ number_format($domain['total_links']) }}</td>
                                    <td class="batch-col-metric text-right tabular-nums text-ink-soft" x-text="(Number(domainRow({{ (int) $domain['id'] }})?.completed_chunks || 0) + Number(domainRow({{ (int) $domain['id'] }})?.failed_chunks || 0)) + '/' + Number(domainRow({{ (int) $domain['id'] }})?.total_chunks || 0)">{{ $domain['completed_chunks'] + $domain['failed_chunks'] }}/{{ $domain['total_chunks'] }}</td>
                                    <td class="batch-col-metric text-right tabular-nums text-ink-soft">
                                        <span x-text="Number(domainRow({{ (int) $domain['id'] }})?.attempts || 0)">{{ $domain['attempts'] }}</span>
                                        <span
                                            class="block text-[10px] text-ink-soft"
                                            x-show="Number(domainRow({{ (int) $domain['id'] }})?.remote_delete_attempts || 0) > 0"
                                            x-cloak
                                            x-text="'del ' + Number(domainRow({{ (int) $domain['id'] }})?.remote_delete_attempts || 0)"
                                        ></span>
                                    </td>
                                    <td class="batch-col-actions text-right">
                                        <div class="inline-flex items-center justify-end gap-1">
                                            @if($campaign['can_remove_domains'] ?? false)
                                                <button
                                                    type="button"
                                                    class="domain-icon-button domain-delete-action"
                                                    title="Remove {{ $domain['name'] }} from campaign"
                                                    aria-label="Remove {{ $domain['name'] }} from campaign"
                                                    :disabled="removingDomainId !== null"
                                                    @click="removeSingleDomain({{ (int) $domain['id'] }}, @js($domain['name']))"
                                                >
                                                    <x-icon name="trash" class="size-4" />
                                                </button>
                                            @endif
                                            <form
                                                method="POST"
                                                action="{{ route('admin.campaigns.domains.force-abandon-remote-delete', [$campaign['id'], $domain['id']]) }}"
                                                class="inline"
                                                x-show="Boolean(domainRow({{ (int) $domain['id'] }})?.can_force_abandon_remote_delete)"
                                                x-cloak
                                                onsubmit="if (!confirm('Abandon wipe for {{ addslashes($domain['name']) }}? Remote links on that site are not wiped.')) { return false; } this.querySelector('button').disabled = true;"
                                            >
                                                @csrf
                                                <input type="hidden" name="q" value="{{ $filters['q'] }}">
                                                <input type="hidden" name="status" value="{{ $filters['status'] }}">
                                                <input type="hidden" name="per_page" value="{{ $filters['per_page'] }}">
                                                <input type="hidden" name="links_q" value="{{ $linksFilters['q'] }}">
                                                <input type="hidden" name="links_per_page" value="{{ $linksFilters['per_page'] }}">
                                                <input type="hidden" name="tab" value="domains">
                                                <button
                                                    type="submit"
                                                    class="domain-icon-button domain-force-abandon-action"
                                                    title="Abandon wipe for {{ $domain['name'] }} (remote links may remain)"
                                                    aria-label="Abandon wipe for {{ $domain['name'] }} (remote links may remain)"
                                                >
                                                    <x-icon name="trash" class="size-4" />
                                                </button>
                                            </form>
                                            <form
                                                method="POST"
                                                action="{{ route('admin.campaigns.domains.retry-remote-delete', [$campaign['id'], $domain['id']]) }}"
                                                class="inline"
                                                x-show="hasActiveDeletionWork && Boolean(domainRow({{ (int) $domain['id'] }})?.can_retry_remote_delete)"
                                                x-cloak
                                                onsubmit="if (!confirm('Retry remote delete for {{ addslashes($domain['name']) }}?')) { return false; } this.querySelector('button').disabled = true;"
                                            >
                                                @csrf
                                                <input type="hidden" name="q" value="{{ $filters['q'] }}">
                                                <input type="hidden" name="status" value="{{ $filters['status'] }}">
                                                <input type="hidden" name="per_page" value="{{ $filters['per_page'] }}">
                                                <input type="hidden" name="links_q" value="{{ $linksFilters['q'] }}">
                                                <input type="hidden" name="links_per_page" value="{{ $linksFilters['per_page'] }}">
                                                <input type="hidden" name="tab" value="domains">
                                                <button
                                                    type="submit"
                                                    class="domain-icon-button"
                                                    title="Retry remote delete for {{ $domain['name'] }}"
                                                    aria-label="Retry remote delete for {{ $domain['name'] }}"
                                                >
                                                    <x-icon name="refresh" class="size-4" />
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ ($campaign['can_remove_domains'] ?? false) ? 10 : 9 }}" class="px-5 py-16 text-center text-sm text-ink-soft">No domains match these filters.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="space-y-3 px-4 py-4 sm:hidden">
                    @forelse ($domainRows as $domain)
                        <article class="rounded-lg border border-neutral-200 dark:border-edge bg-white dark:bg-surface p-4">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    @if($campaign['can_remove_domains'] ?? false)
                                        <label class="mb-2 inline-flex items-center gap-2 text-xs text-ink-soft">
                                            <input
                                                type="checkbox"
                                                value="{{ $domain['id'] }}"
                                                class="rounded border-neutral-300"
                                                x-model.number="selectedDomainIds"
                                                :disabled="removingDomainId !== null"
                                            >
                                            Select
                                        </label>
                                    @endif
                                    <p class="text-[10px] tabular-nums text-ink-soft">#{{ $domainRows->firstItem() + $loop->index }}</p>
                                    <h3 class="mt-1 truncate text-sm font-semibold text-ink">{{ $domain['name'] }}</h3>
                                    <p class="mt-1 text-xs text-ink-soft">#{{ $domain['id'] }}</p>
                                    <p
                                        class="mt-1 text-xs text-ink-soft"
                                        x-show="showsRemoteWipe({{ (int) $domain['id'] }})"
                                        x-cloak
                                        x-text="'Remote wiped: ' + Number(domainRow({{ (int) $domain['id'] }})?.remote_deleted_count || 0).toLocaleString()"
                                    >Remote wiped: {{ number_format((int) ($domain['remote_deleted_count'] ?? 0)) }}</p>
                                    <p
                                        class="mt-1 line-clamp-2 text-xs text-red-700 dark:text-danger"
                                        x-show="Boolean(domainRow({{ (int) $domain['id'] }})?.error)"
                                        x-cloak
                                        :title="domainRow({{ (int) $domain['id'] }})?.error || ''"
                                        x-text="domainRow({{ (int) $domain['id'] }})?.error || ''"
                                    >{{ $domain['error'] ?? '' }}</p>
                                    <p
                                        class="mt-1 text-xs text-ink-soft"
                                        x-show="Boolean(nextAttemptLabel({{ (int) $domain['id'] }}))"
                                        x-cloak
                                        x-text="nextAttemptLabel({{ (int) $domain['id'] }})"
                                    >@php($nextAttemptLabel = (string) ($domain['next_attempt_label'] ?? '')){{ str_starts_with($nextAttemptLabel, 'in ') ? 'Next attempt '.$nextAttemptLabel : $nextAttemptLabel }}</p>
                                </div>
                                <div class="flex shrink-0 flex-col items-end gap-2">
                                    <span
                                        class="batch-status"
                                        :data-status="statusSlug(domainRow({{ (int) $domain['id'] }})?.status)"
                                        x-text="domainRow({{ (int) $domain['id'] }})?.status || @js($domain['status'])"
                                    >{{ $domain['status'] }}</span>
                                    <div class="flex items-center gap-1">
                                        @if($campaign['can_remove_domains'] ?? false)
                                            <button
                                                type="button"
                                                class="domain-icon-button domain-delete-action"
                                                title="Remove {{ $domain['name'] }} from campaign"
                                                aria-label="Remove {{ $domain['name'] }} from campaign"
                                                :disabled="removingDomainId !== null"
                                                @click="removeSingleDomain({{ (int) $domain['id'] }}, @js($domain['name']))"
                                            >
                                                <x-icon name="trash" class="size-4" />
                                            </button>
                                        @endif
                                        <form
                                            method="POST"
                                            action="{{ route('admin.campaigns.domains.force-abandon-remote-delete', [$campaign['id'], $domain['id']]) }}"
                                            x-show="Boolean(domainRow({{ (int) $domain['id'] }})?.can_force_abandon_remote_delete)"
                                            x-cloak
                                            onsubmit="if (!confirm('Abandon wipe for {{ addslashes($domain['name']) }}? Remote links on that site are not wiped.')) { return false; } this.querySelector('button').disabled = true;"
                                        >
                                            @csrf
                                            <input type="hidden" name="q" value="{{ $filters['q'] }}">
                                            <input type="hidden" name="status" value="{{ $filters['status'] }}">
                                            <input type="hidden" name="per_page" value="{{ $filters['per_page'] }}">
                                            <input type="hidden" name="links_q" value="{{ $linksFilters['q'] }}">
                                            <input type="hidden" name="links_per_page" value="{{ $linksFilters['per_page'] }}">
                                            <input type="hidden" name="tab" value="domains">
                                            <button
                                                type="submit"
                                                class="domain-icon-button domain-force-abandon-action"
                                                title="Abandon wipe for {{ $domain['name'] }} (remote links may remain)"
                                                aria-label="Abandon wipe for {{ $domain['name'] }} (remote links may remain)"
                                            >
                                                <x-icon name="trash" class="size-4" />
                                            </button>
                                        </form>
                                        <form
                                            method="POST"
                                            action="{{ route('admin.campaigns.domains.retry-remote-delete', [$campaign['id'], $domain['id']]) }}"
                                            x-show="hasActiveDeletionWork && Boolean(domainRow({{ (int) $domain['id'] }})?.can_retry_remote_delete)"
                                            x-cloak
                                            onsubmit="if (!confirm('Retry remote delete for {{ addslashes($domain['name']) }}?')) { return false; } this.querySelector('button').disabled = true;"
                                        >
                                            @csrf
                                            <input type="hidden" name="q" value="{{ $filters['q'] }}">
                                            <input type="hidden" name="status" value="{{ $filters['status'] }}">
                                            <input type="hidden" name="per_page" value="{{ $filters['per_page'] }}">
                                            <input type="hidden" name="links_q" value="{{ $linksFilters['q'] }}">
                                            <input type="hidden" name="links_per_page" value="{{ $linksFilters['per_page'] }}">
                                            <input type="hidden" name="tab" value="domains">
                                            <button
                                                type="submit"
                                                class="domain-icon-button"
                                                title="Retry remote delete for {{ $domain['name'] }}"
                                                aria-label="Retry remote delete for {{ $domain['name'] }}"
                                            >
                                                <x-icon name="refresh" class="size-4" />
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                            <dl class="mt-3 grid grid-cols-3 gap-2 text-center text-xs">
                                <div>
                                    <dt class="text-ink-soft">Distributed</dt>
                                    <dd class="mt-1 font-semibold tabular-nums text-green-700 dark:text-success" x-text="Number(domainRow({{ (int) $domain['id'] }})?.completed_links || 0)">{{ $domain['completed_links'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-ink-soft">Failed</dt>
                                    <dd class="mt-1 font-semibold tabular-nums text-red-700 dark:text-danger" x-text="Number(domainRow({{ (int) $domain['id'] }})?.failed_links || 0)">{{ $domain['failed_links'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-ink-soft">Total</dt>
                                    <dd class="mt-1 font-semibold tabular-nums text-ink">{{ $domain['total_links'] }}</dd>
                                </div>
                            </dl>
                        </article>
                    @empty
                        <p class="rounded-lg border border-dashed border-neutral-200 dark:border-edge px-4 py-10 text-center text-sm text-ink-soft">No domains match these filters.</p>
                    @endforelse
                </div>

                @if ($domainRows->total() > 0)
                    <footer class="flex flex-wrap items-center justify-between gap-4 border-t border-neutral-200 dark:border-edge px-5 py-4 text-xs text-ink-soft">
                        <p>
                            <span class="font-medium tabular-nums text-ink">{{ $domainRows->firstItem() }}–{{ $domainRows->lastItem() }}</span>
                            of <span class="tabular-nums">{{ number_format($domainRows->total()) }}</span> domains
                        </p>
                        <nav class="flex items-center gap-2" aria-label="Domain pagination">
                            @if ($domainRows->onFirstPage())
                                <span class="domain-icon-button pointer-events-none opacity-40" aria-disabled="true">
                                    <x-icon name="chevron" class="size-4 rotate-90" />
                                </span>
                            @else
                                <a href="{{ $domainRows->previousPageUrl() }}" class="domain-icon-button" aria-label="Previous page">
                                    <x-icon name="chevron" class="size-4 rotate-90" />
                                </a>
                            @endif
                            <span class="min-w-16 text-center tabular-nums">{{ $domainRows->currentPage() }} / {{ $domainRows->lastPage() }}</span>
                            @if ($domainRows->hasMorePages())
                                <a href="{{ $domainRows->nextPageUrl() }}" class="domain-icon-button" aria-label="Next page">
                                    <x-icon name="chevron" class="size-4 -rotate-90" />
                                </a>
                            @else
                                <span class="domain-icon-button pointer-events-none opacity-40" aria-disabled="true">
                                    <x-icon name="chevron" class="size-4 -rotate-90" />
                                </span>
                            @endif
                        </nav>
                    </footer>
                @endif
            </div>
        </section>

        <dialog
            x-ref="updateLinkDialog"
            class="domain-dialog domain-confirmation"
            aria-labelledby="batch-update-link-heading"
            aria-describedby="batch-update-link-description"
            @cancel.prevent="closeUpdateLinkModal"
        >
            <div class="p-6">
                <div class="mb-4 flex size-10 items-center justify-center rounded-full bg-neutral-100 dark:bg-surface text-ink">
                    <x-icon name="pencil" class="size-5" />
                </div>
                <h2 id="batch-update-link-heading" class="text-lg font-semibold text-ink">Update link URL</h2>
                <p id="batch-update-link-description" class="mt-2 text-sm leading-6 text-ink-soft">
                    This updates the URL on every site that already received this link, then saves it in this campaign.
                </p>

                <p class="mt-4 text-xs font-medium tracking-wide text-ink-soft uppercase">Keyword</p>
                <p class="mt-1 break-words text-sm text-ink" x-text="updatingUrlKeyword !== '' ? updatingUrlKeyword : '—'"></p>

                <p class="mt-4 text-xs font-medium tracking-wide text-ink-soft uppercase">Current URL</p>
                <p class="mt-1 break-all text-sm text-ink-soft" x-text="updatingUrlCurrent"></p>

                <label class="mt-4 block" for="batch-update-link-url">
                    <span class="text-sm font-medium text-ink">New URL</span>
                    <input
                        id="batch-update-link-url"
                        x-ref="updateUrlInput"
                        type="url"
                        maxlength="1000"
                        class="domain-search mt-2 w-full"
                        x-model="updatingUrlDraft"
                        :disabled="hasActiveDeletionWork"
                        @keydown.enter.prevent="submitUpdateLink()"
                        placeholder="https://example.com/new-path"
                        autocomplete="off"
                    >
                </label>

                <p class="domain-error mt-3" role="alert" x-show="updateLinkError !== ''" x-cloak x-text="updateLinkError"></p>

                <div class="mt-6 flex justify-end gap-3">
                    <button
                        type="button"
                        class="domain-button"
                        @click="closeUpdateLinkModal"
                    >Cancel</button>
                    <button
                        type="button"
                        class="domain-button domain-button-primary"
                        :disabled="hasActiveDeletionWork || updatingLinkId === null"
                        @click="submitUpdateLink"
                    >Update on all sites</button>
                </div>
            </div>
        </dialog>
    </div>
@endsection

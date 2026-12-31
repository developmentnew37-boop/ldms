<section class="overflow-hidden rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface" aria-labelledby="domain-table-heading">
    <x-dashboard.domain-toolbar />
    <div
        class="flex flex-wrap items-center justify-between gap-3 border-b border-neutral-200 dark:border-edge bg-neutral-50/80 dark:bg-raised/50 px-5 py-3"
        x-show="selectedDomainIds.length > 0"
        x-cloak
        role="status"
        aria-live="polite"
    >
        <p class="text-sm text-ink">
            <span class="font-medium tabular-nums" x-text="selectedDomainIds.length"></span>
            <span x-text="selectedDomainIds.length === 1 ? ' domain selected' : ' domains selected'"></span>
        </p>
        <div class="flex flex-wrap items-center gap-2">
            <button type="button" class="domain-button" :disabled="bulkRetrying || listLoading" @click="clearSelection">Clear</button>
            <button type="button" class="domain-button domain-button-primary" :disabled="bulkRetrying || listLoading || selectedDomainIds.length === 0" @click="bulkRetry">
                <span x-show="!bulkRetrying">Recheck selected</span>
                <span x-show="bulkRetrying" x-cloak>Queuing…</span>
            </button>
            <button type="button" class="domain-button" :disabled="inspectBusy || listLoading || selectedDomainIds.length === 0" @click="setSelectedInspect(true)">Block inspect selected</button>
            <button type="button" class="domain-button" :disabled="inspectBusy || listLoading || selectedDomainIds.length === 0" @click="setSelectedInspect(false)">Allow inspect selected</button>
            <button type="button" class="domain-button" :disabled="botsOnlyBusy || listLoading || selectedDomainIds.length === 0" @click="setSelectedBotsOnly(true)">Bots only selected</button>
            <button type="button" class="domain-button" :disabled="botsOnlyBusy || listLoading || selectedDomainIds.length === 0" @click="setSelectedBotsOnly(false)">Allow visitors selected</button>
        </div>
    </div>
    <div class="relative" :aria-busy="listLoading">
        <div
            x-show="listLoading"
            x-cloak
            class="absolute inset-0 z-10 bg-white/80 dark:bg-surface/80"
            role="status"
            aria-live="polite"
        >
            <div class="sticky top-0 flex min-h-48 items-center justify-center py-16">
                <span class="size-5 animate-spin rounded-full border-2 border-neutral-300 dark:border-edge border-t-ink motion-reduce:animate-none" aria-hidden="true"></span>
                <span class="sr-only">Loading domains…</span>
            </div>
        </div>
        <div class="overflow-x-auto" role="region" aria-label="Domains table" tabindex="0" @scroll.passive="hideRowTooltip()">
            <table class="domain-table wp-domain-table w-full min-w-[1680px] table-fixed text-left text-sm">
                <caption class="sr-only">Domain directory. Sort by name, category, group, or owner using the column heading buttons.</caption>
                <thead>
                    <tr>
                        <th scope="col" class="w-10">
                            <span class="sr-only">Select</span>
                            <input
                                type="checkbox"
                                class="size-4 rounded border-neutral-300 text-ink"
                                :checked="pageDomainIds.length > 0 && pageDomainIds.every((id) => selectedDomainIds.includes(id))"
                                :disabled="listLoading || bulkRetrying || pageDomainIds.length === 0"
                                @change="toggleAllOnPage($event.target.checked)"
                                aria-label="Select all domains on this page"
                            >
                        </th>
                        @foreach (['name' => 'Name', 'category' => 'Category', 'group' => 'Group', 'owner' => 'Owner'] as $key => $label)
                            <th scope="col" class="{{ $key === 'name' ? 'w-[16%]' : 'w-[12%]' }}" :aria-sort="sortState('{{ $key }}')">
                                <button type="button" class="domain-sort" @click="sortBy('{{ $key }}')" :aria-label="'Sort {{ strtolower($label) }} ' + (sortKey === '{{ $key }}' && sortDirection === 'asc' ? 'descending' : 'ascending')">
                                    {{ $label }}
                                    <x-icon name="sort" class="size-3.5" x-show="sortKey !== '{{ $key }}'" />
                                    <span x-show="sortKey === '{{ $key }}'" x-text="sortDirection === 'asc' ? '↑' : '↓'" aria-hidden="true" class="text-logo dark:text-accent"></span>
                                </button>
                            </th>
                        @endforeach
                        <th scope="col" class="w-[14%]">Connection</th>
                        <th scope="col" class="w-[7.5rem] whitespace-nowrap">Last error</th>
                        <th scope="col" class="w-[6rem] whitespace-nowrap">Attempts</th>
                        <th scope="col" class="w-[8.5rem] whitespace-nowrap">Next attempt</th>
                        <th scope="col" class="wp-domain-actions w-[22rem] text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="domain in visibleDomains" :key="domain.id">
                        <tr :data-domain-row="domain.id" tabindex="-1" :class="{ 'is-highlighted': highlightedId === domain.id }">
                            <td>
                                <input
                                    type="checkbox"
                                    class="size-4 rounded border-neutral-300 text-ink"
                                    :checked="selectedDomainIds.includes(domain.id)"
                                    :disabled="listLoading || bulkRetrying"
                                    @change="toggleDomain(domain.id, $event.target.checked)"
                                    :aria-label="'Select ' + domain.name"
                                >
                            </td>
                            <th scope="row" class="font-normal">
                                <span class="block font-medium break-words text-ink" x-text="domain.name"></span>
                            </th>
                            <td class="break-words text-ink-soft" x-text="domain.category || 'No category'"></td>
                            <td class="break-words text-ink-soft" x-text="domain.group || 'No group'"></td>
                            <td class="break-words text-ink-soft" x-text="owner(domain)"></td>
                            <td>
                                <span
                                    class="inline-block max-w-full rounded-md px-2 py-0.5 text-left font-sans text-xs font-medium leading-5"
                                    :class="{
                                        'bg-green-100 dark:bg-success-soft text-green-800 dark:text-success': domain.connection === 'connected',
                                        'bg-red-50 dark:bg-danger-soft text-red-800 dark:text-danger': ['invalid', 'unconfirmed', 'unreachable'].includes(domain.connection),
                                        'bg-neutral-100 dark:bg-raised text-ink-soft': domain.connection === 'checking',
                                    }"
                                    x-text="domain.connection_label"
                                ></span>
                                <p class="mt-1 text-xs text-ink-soft">
                                    <span x-text="inspectLabel(domain)"></span>
                                    <span class="block text-red-700 dark:text-danger" x-show="domain.inspect_error" x-text="domain.inspect_error"></span>
                                </p>
                                <p class="mt-1 text-xs text-ink-soft">
                                    <span x-text="botsOnlyLabel(domain)"></span>
                                    <span class="block text-red-700 dark:text-danger" x-show="domain.bots_only_error" x-text="domain.bots_only_error"></span>
                                </p>
                            </td>
                            <td class="font-sans text-xs text-ink" x-text="lastErrorText(domain)"></td>
                            <td class="font-sans text-xs tabular-nums text-ink-soft" x-text="attemptLabel(domain)"></td>
                            <td class="font-sans text-xs text-ink-soft" x-text="nextAttemptText(domain)"></td>
                            <td class="wp-domain-actions text-right whitespace-nowrap">
                                <div class="flex flex-nowrap items-center justify-end gap-2">
                                    <span class="domain-row-tip" @mouseenter="showRowTooltip($event, 'Retry connection')" @mouseleave="hideRowTooltip()" @focusin="showRowTooltip($event, 'Retry connection')" @focusout="hideRowTooltip()">
                                        <button type="button" class="domain-icon-button" @click="retry(domain)" :disabled="retryingId === domain.id || listLoading" :aria-label="'Retry connection for ' + domain.name"><x-icon name="refresh" class="size-4" /></button>
                                    </span>
                                    <span class="domain-row-tip" @mouseenter="showRowTooltip($event, 'Block inspect')" @mouseleave="hideRowTooltip()" @focusin="showRowTooltip($event, 'Block inspect')" @focusout="hideRowTooltip()">
                                        <button type="button" class="domain-icon-button" @click="setDomainInspect(domain, true)" :disabled="inspectBusy || inspectTogglingId === domain.id || listLoading" :aria-label="'Block inspect on ' + domain.name"><x-icon name="lock" class="size-4" /></button>
                                    </span>
                                    <span class="domain-row-tip" @mouseenter="showRowTooltip($event, 'Allow inspect')" @mouseleave="hideRowTooltip()" @focusin="showRowTooltip($event, 'Allow inspect')" @focusout="hideRowTooltip()">
                                        <button type="button" class="domain-icon-button" @click="setDomainInspect(domain, false)" :disabled="inspectBusy || inspectTogglingId === domain.id || listLoading" :aria-label="'Allow inspect on ' + domain.name"><x-icon name="shield" class="size-4" /></button>
                                    </span>
                                    <span class="domain-row-tip" @mouseenter="showRowTooltip($event, 'Turn bots-only on')" @mouseleave="hideRowTooltip()" @focusin="showRowTooltip($event, 'Turn bots-only on')" @focusout="hideRowTooltip()">
                                        <button type="button" class="domain-icon-button" @click="setDomainBotsOnly(domain, true)" :disabled="botsOnlyBusy || botsOnlyTogglingId === domain.id || listLoading" :aria-label="'Enable bots-only on ' + domain.name"><x-icon name="users" class="size-4" /></button>
                                    </span>
                                    <span class="domain-row-tip" @mouseenter="showRowTooltip($event, 'Allow visitors')" @mouseleave="hideRowTooltip()" @focusin="showRowTooltip($event, 'Allow visitors')" @focusout="hideRowTooltip()">
                                        <button type="button" class="domain-icon-button" @click="setDomainBotsOnly(domain, false)" :disabled="botsOnlyBusy || botsOnlyTogglingId === domain.id || listLoading" :aria-label="'Allow visitors on ' + domain.name"><x-icon name="user" class="size-4" /></button>
                                    </span>
                                    <span class="domain-row-tip" @mouseenter="showRowTooltip($event, 'Edit')" @mouseleave="hideRowTooltip()" @focusin="showRowTooltip($event, 'Edit')" @focusout="hideRowTooltip()">
                                        <button type="button" class="domain-edit" :data-edit-domain="domain.id" @click="edit(domain)" :disabled="listLoading" :aria-label="'Edit ' + domain.name"><x-icon name="pencil" class="size-3.5" /> Edit</button>
                                    </span>
                                    <span class="domain-row-tip" @mouseenter="showRowTooltip($event, 'Delete')" @mouseleave="hideRowTooltip()" @focusin="showRowTooltip($event, 'Delete')" @focusout="hideRowTooltip()">
                                        <button type="button" class="domain-icon-button domain-delete-action" @click="remove(domain)" :disabled="listLoading" :aria-label="'Delete ' + domain.name"><x-icon name="trash" class="size-4" /></button>
                                    </span>
                                </div>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div
            id="wp-domain-row-tooltip"
            role="tooltip"
            class="domain-row-tooltip"
            x-show="rowTooltip.open"
            x-cloak
            :style="{ left: rowTooltip.left + 'px', top: rowTooltip.top + 'px' }"
            x-text="rowTooltip.label"
        ></div>
    </div>
    <div class="flex flex-col items-center gap-3 px-6 py-16 text-center" x-show="!listLoading && meta.total === 0">
        <x-icon name="globe" class="mb-1 size-6 text-ink-soft" />
        <h3 class="font-medium text-ink" x-text="meta.unfiltered_total === 0 ? 'A place for every domain' : 'No domains match'"></h3>
        <p class="max-w-sm text-sm text-ink-soft" x-text="meta.unfiltered_total === 0 ? 'Add a domain to check its API key and keep it with the right category and group.' : 'Try a different search or clear your filters to see all domains.'"></p>
        <button type="button" class="domain-button" @click="meta.unfiltered_total === 0 ? openCreate() : clearFilters()" x-text="meta.unfiltered_total === 0 ? 'Add a domain' : 'Clear filters'"></button>
    </div>
    <footer class="flex flex-wrap items-center justify-between gap-4 border-t border-neutral-200 dark:border-edge px-5 py-4 text-xs text-ink-soft">
        <p role="status" aria-live="polite"><span class="font-medium tabular-nums text-ink" x-text="resultStart + '–' + resultEnd"></span> of <span x-text="meta.total"></span> domains<span x-show="meta.total !== meta.unfiltered_total" x-text="' (' + meta.unfiltered_total + ' total)'"></span></p>
        <div class="flex flex-wrap items-center gap-4">
            <label class="flex items-center gap-2">Rows per page
                <select class="domain-select py-1.5" :value="pageSize" :disabled="listLoading" @change="changePageSize($event.target.value)"><option value="50">50</option><option value="100">100</option><option value="150">150</option></select>
            </label>
            <nav class="flex items-center gap-2" aria-label="Domain pagination">
                <button type="button" class="domain-icon-button" :disabled="page <= 1 || listLoading" @click="changePage(page - 1)" aria-label="Previous page"><x-icon name="chevron" class="size-4 rotate-90" /></button>
                <span class="min-w-16 text-center tabular-nums" x-text="page + ' / ' + pageCount" aria-label="Current page"></span>
                <button type="button" class="domain-icon-button" :disabled="page >= pageCount || listLoading" @click="changePage(page + 1)" aria-label="Next page"><x-icon name="chevron" class="size-4 -rotate-90" /></button>
            </nav>
        </div>
    </footer>
</section>

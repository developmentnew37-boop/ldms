<x-dashboard.panel title="Recent batches" caption="Follow the progress of batches created in this period." class="min-w-0">
    <div class="mb-4 flex flex-col gap-2 sm:flex-row sm:items-center">
        <label class="relative block min-w-0 flex-1 sm:max-w-64">
            <span class="sr-only">Search batches</span>
            <x-icon name="search" class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-neutral-400 dark:text-muted" />
            <input type="search" class="overview-control w-full pl-9" placeholder="Search batches…" x-model.debounce.200ms="search">
        </label>
        <label class="overview-select-wrap sm:ml-auto">
            <span class="sr-only">Filter batches by status</span>
            <select class="overview-control w-full appearance-none pr-9" x-model="status">
                <option>All statuses</option>
                <option>Processing</option>
                <option>Paused</option>
                <option>Queued</option>
                <option>Completed</option>
                <option>Completed with failures</option>
                <option>Failed</option>
                <option>Removing domains</option>
                <option>Domain removal failed</option>
                <option>Remote wipe</option>
                <option>Remote wipe failed</option>
                <option>Removing links</option>
                <option>Link removal failed</option>
            </select>
            <x-icon name="chevron" class="pointer-events-none absolute top-1/2 right-3 size-3.5 -translate-y-1/2 text-neutral-500 dark:text-muted" />
        </label>
    </div>
    <div class="overflow-x-auto">
        <table class="overview-table w-full text-left text-xs">
            <caption class="sr-only">Distribution batches created in the selected reporting period</caption>
            <thead>
                <tr class="border-y border-neutral-100 dark:border-edge bg-neutral-50/70 dark:bg-raised/70 text-neutral-500 dark:text-muted">
                    <th scope="col" class="py-3 pr-4 pl-2 font-medium">Batch name</th>
                    <th scope="col" class="px-3 py-3 text-right font-medium">Domains</th>
                    <th scope="col" class="px-3 py-3 text-right font-medium">Links</th>
                    <th scope="col" class="px-3 py-3 font-medium">Progress</th>
                    <th scope="col" class="px-3 py-3 font-medium">Status</th>
                    <th scope="col" class="py-3 pr-2 pl-3 font-medium" :aria-sort="sortDirection === 'desc' ? 'descending' : 'ascending'">
                        <button type="button" class="overview-sort inline-flex items-center gap-1.5 whitespace-nowrap" @click="sortDirection = sortDirection === 'desc' ? 'asc' : 'desc'" :aria-label="sortDirection === 'desc' ? 'Sort last updated oldest first' : 'Sort last updated newest first'">
                            Updated <span aria-hidden="true" x-text="sortDirection === 'desc' ? '↓' : '↑'">↓</span>
                        </button>
                    </th>
                </tr>
            </thead>
            <tbody>
                <template x-for="batch in visibleBatches" :key="batch.id">
                    <tr class="border-b border-neutral-100 dark:border-edge transition-colors last:border-0 hover:bg-neutral-50/60 dark:hover:bg-raised/60">
                        <td class="py-4 pr-4 pl-2">
                            <div class="max-w-56 truncate font-medium text-ink" x-text="batch.name" :title="batch.name"></div>
                            <div class="mt-1 text-[10px] text-neutral-400 dark:text-muted" x-text="batchMeta(batch)"></div>
                        </td>
                        <td class="px-3 py-4 text-right text-neutral-600 dark:text-muted tabular-nums" x-text="batch.domains"></td>
                        <td class="px-3 py-4 text-right text-neutral-600 dark:text-muted tabular-nums" x-text="formatNumber(batch.links)"></td>
                        <td class="min-w-28 px-3 py-4">
                            <div class="mb-1.5 text-[10px] text-neutral-500 dark:text-muted tabular-nums" x-text="progress(batch) + '%'"></div>
                            <div class="h-1 w-20 overflow-hidden rounded-full bg-neutral-100 dark:bg-raised" role="progressbar" :aria-label="batch.name + ' processing progress'" :aria-valuenow="progress(batch)" aria-valuemin="0" aria-valuemax="100">
                                <div class="overview-progress h-full rounded-full" :data-status="batch.status" :style="'width: ' + progress(batch) + '%'"></div>
                            </div>
                        </td>
                        <td class="px-3 py-4"><span class="overview-status" :data-status="batch.status"><span class="size-1.5 rounded-full bg-current"></span><span x-text="batch.status"></span></span></td>
                        <td class="py-4 pr-2 pl-3 whitespace-nowrap text-neutral-500 dark:text-muted" x-text="formatDate(batch.date)"></td>
                    </tr>
                </template>
                <tr x-show="filteredBatches.length === 0" x-cloak>
                    <td colspan="6" class="py-12 text-center">
                        <p class="font-medium text-neutral-700 dark:text-content">No matching batches</p>
                        <p class="mt-1 text-neutral-500 dark:text-muted">Try a different name or status.</p>
                        <button type="button" class="overview-control mt-4" @click="resetFilters()">Clear filters</button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
    <div class="mt-3 flex items-center justify-between gap-3 border-t border-neutral-100 dark:border-edge pt-4">
        <p class="text-[11px] text-neutral-500 dark:text-muted" x-text="paginationLabel" aria-live="polite"></p>
        <nav class="flex items-center gap-2" aria-label="Batch pagination">
            <button type="button" class="overview-control px-2.5 py-1.5 text-xs" @click="page = Math.max(1, page - 1)" :disabled="page === 1" aria-label="Previous batch page">Previous</button>
            <span class="text-[11px] text-neutral-500 dark:text-muted tabular-nums" x-text="page + ' / ' + pageCount"></span>
            <button type="button" class="overview-control px-2.5 py-1.5 text-xs" @click="page = Math.min(pageCount, page + 1)" :disabled="page === pageCount" aria-label="Next batch page">Next</button>
        </nav>
    </div>
</x-dashboard.panel>

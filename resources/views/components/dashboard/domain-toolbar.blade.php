<div class="flex flex-wrap items-center justify-between gap-4 px-5 py-5">
    <div>
        <h2 id="domain-table-heading" x-ref="tableHeading" tabindex="-1" class="text-sm font-semibold text-ink">Domain directory</h2>
        <p class="mt-1 text-xs text-ink-soft">Each domain is checked with its own API key.</p>
    </div>
    <div class="flex w-full flex-wrap items-center gap-2 sm:w-auto">
        <div class="relative min-w-52 flex-1 sm:w-72">
            <x-icon name="search" class="pointer-events-none absolute top-3 left-3 size-4 text-ink-soft" />
            <input type="search" aria-label="Search domains" placeholder="Search domains…" class="domain-search" :value="search" @input.debounce.200ms="onSearchInput($event.target.value)">
        </div>
        <select class="domain-select h-10" aria-label="Category" x-model="categoryFilter" @change="onCategoryFilterChange">
            <option value="all">All categories</option>
            <template x-for="option in categoryOptions" :key="'filter-category-' + option.id">
                <option :value="String(option.id)" x-text="option.name"></option>
            </template>
        </select>
        <select class="domain-select h-10" aria-label="Group" x-model="groupFilter" @change="onGroupFilterChange">
            <option value="all">All groups</option>
            <template x-for="option in groupOptions" :key="'filter-group-' + option.id">
                <option :value="String(option.id)" x-text="option.name"></option>
            </template>
        </select>
        <select class="domain-select h-10" aria-label="Connection" x-model="connection" @change="onConnectionChange">
            <option value="all">All connections</option>
            <option value="connected">Connected</option>
            <option value="checking">Checking</option>
            <option value="attention">Needs attention</option>
            <option value="host_pressure">Host pressure</option>
        </select>
        <button type="button" class="domain-icon-button" x-show="search || connection !== 'all' || categoryFilter !== 'all' || groupFilter !== 'all'" @click="clearFilters" aria-label="Clear search and filters" title="Clear filters"><x-icon name="x" class="size-4" /></button>
        <button
            type="button"
            class="domain-button"
            :disabled="bulkRetrying || listLoading || Number(meta.total || 0) < 1"
            @click="recheckMatching()"
            title="Recheck all domains matching the current filters"
        >
            <x-icon name="refresh" class="size-4" />
            <span x-show="!bulkRetrying">Recheck all</span>
            <span x-show="bulkRetrying" x-cloak>Queuing…</span>
        </button>
    </div>
</div>

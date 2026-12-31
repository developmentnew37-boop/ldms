<div class="flex flex-wrap items-center justify-between gap-4 px-5 py-5">
    <div>
        <h2 id="group-table-heading" x-ref="tableHeading" tabindex="-1" class="text-sm font-semibold text-ink">Group directory</h2>
        <p class="mt-1 text-xs text-ink-soft">A shared structure for your domains.</p>
    </div>
    <div class="flex w-full flex-wrap items-center gap-2 sm:w-auto">
        <div class="relative min-w-52 flex-1 sm:w-72">
            <x-icon name="search" class="pointer-events-none absolute top-3 left-3 size-4 text-ink-soft" />
            <input type="search" aria-label="Search groups" placeholder="Search groups…" class="group-search" :value="search" @input.debounce.200ms="search = $event.target.value; page = 1">
        </div>
        <select class="group-select h-10" aria-label="Group type" x-model="type" @change="page = 1">
            <option value="all">All groups</option><option value="custom">Custom</option><option value="default">System default</option>
        </select>
        <button type="button" class="group-icon-button" x-show="search || type !== 'all'" @click="clearFilters" aria-label="Clear search and filters" title="Clear filters"><x-icon name="x" class="size-4" /></button>
    </div>
</div>

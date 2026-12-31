<div class="flex flex-col justify-between gap-4 pt-1 pb-1 sm:flex-row sm:items-end">
    <div>
        <div class="mb-2.5 flex items-center gap-2.5">
            <span class="text-[10px] font-semibold tracking-[0.18em] text-neutral-500 dark:text-muted uppercase">Workspace overview</span>
        </div>
        <h1 class="text-3xl leading-tight font-semibold tracking-[-0.035em] text-ink">Dashboard</h1>
        <p class="mt-1.5 text-sm text-neutral-500 dark:text-muted">Every delivery, every outcome. Your distribution at a glance.</p>
        <p class="mt-1 text-xs text-neutral-500 dark:text-muted">Batches created in this period.</p>
    </div>
    <div class="flex flex-wrap items-center gap-3">
        <p class="text-xs text-neutral-500 dark:text-muted" x-text="report.rangeLabel" aria-live="polite"></p>
        <label class="overview-select-wrap">
            <span class="sr-only">Reporting period</span>
            <select class="overview-control min-w-32 appearance-none pr-9" x-model.number="days">
                <option value="7">Last 7 days</option>
                <option value="30">Last 30 days</option>
                <option value="90">Last 90 days</option>
            </select>
            <x-icon name="chevron" class="pointer-events-none absolute top-1/2 right-3 size-3.5 -translate-y-1/2 text-neutral-500 dark:text-muted" />
        </label>
    </div>
</div>

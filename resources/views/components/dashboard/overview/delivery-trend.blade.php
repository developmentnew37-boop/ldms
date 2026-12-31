<x-dashboard.panel title="Delivery performance" caption="Successful and failed deliveries over time." class="min-w-0 xl:col-span-2">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-baseline gap-2">
            <span class="text-2xl font-semibold tracking-tight text-ink tabular-nums" x-text="formatNumber(report.totals.successful)">—</span>
            <span class="text-xs text-neutral-500 dark:text-muted">successful deliveries</span>
        </div>
        <div class="flex items-center gap-4 text-xs text-neutral-500 dark:text-muted" aria-label="Chart legend">
            <span class="inline-flex items-center gap-1.5"><span class="size-2 rounded-full bg-teal-600"></span>Successful</span>
            <span class="inline-flex items-center gap-1.5"><span class="size-2 rounded-full bg-red-400"></span>Failed</span>
        </div>
    </div>
    <div class="relative h-[260px] sm:h-[280px]">
        <div class="absolute inset-0 flex items-center justify-center text-sm text-neutral-500 dark:text-muted" x-show="chartsLoading && !chartError">Loading chart…</div>
        <div class="absolute inset-0 flex items-center justify-center text-sm text-neutral-500 dark:text-muted" x-show="chartError || report.totals.total === 0" x-cloak>
            <p x-text="chartError ? 'The chart could not load. Delivery totals are shown above.' : 'No deliveries in this period.'"></p>
        </div>
        <div x-ref="trendChart" x-show="!chartError && report.totals.total > 0" class="h-full w-full">
            <div x-ignore class="h-full w-full" data-dashboard-chart="trend"></div>
        </div>
    </div>
    <p class="mt-4 border-t border-neutral-100 dark:border-edge pt-3 text-xs text-neutral-500 dark:text-muted">
        <span class="font-medium text-neutral-700 dark:text-content" x-text="report.totals.rate === null ? '—' : report.totals.rate.toFixed(1) + '%'"></span>
        of completed deliveries succeeded in this period.
    </p>
    <p class="sr-only" x-text="formatNumber(report.totals.successful) + ' successful and ' + formatNumber(report.totals.failed) + ' failed deliveries. Use the chart arrow keys to explore daily values.'"></p>
</x-dashboard.panel>

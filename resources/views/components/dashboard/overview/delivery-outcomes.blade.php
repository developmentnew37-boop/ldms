<x-dashboard.panel title="Delivery outcomes" caption="Where your deliveries stand." class="min-w-0">
    <div class="relative mx-auto h-[215px] max-w-72">
        <div class="absolute inset-0 flex items-center justify-center text-sm text-neutral-500 dark:text-muted" x-show="chartsLoading && !chartError">Loading chart…</div>
        <div class="absolute inset-0 flex items-center justify-center text-center text-sm text-neutral-500 dark:text-muted" x-show="chartError || report.totals.total === 0" x-cloak>
            <p x-text="chartError ? 'The chart could not load. See the breakdown below.' : 'No deliveries in this period.'"></p>
        </div>
        <div x-ref="outcomesChart" x-show="!chartError && report.totals.total > 0" class="h-full w-full">
            <div x-ignore class="h-full w-full" data-dashboard-chart="outcomes"></div>
        </div>
    </div>
    <dl class="mt-3 space-y-3 border-t border-neutral-100 dark:border-edge pt-4">
        <template x-for="outcome in report.outcomes" :key="outcome.name">
            <div class="flex items-center gap-2 text-xs">
                <dt class="flex flex-1 items-center gap-2 text-neutral-600 dark:text-muted"><span class="size-2 rounded-full" :style="'background-color: ' + outcome.fill"></span><span x-text="outcome.label"></span></dt>
                <dd class="font-medium text-ink tabular-nums" x-text="formatNumber(outcome.value)"></dd>
                <dd class="w-12 text-right text-neutral-500 dark:text-muted tabular-nums" x-text="outcome.percentage + '%'"></dd>
            </div>
        </template>
    </dl>
</x-dashboard.panel>

<x-dashboard.panel title="Recent activity" caption="The latest from batches created in this period." class="min-w-0">
    <ol class="overview-activity mt-1">
        <template x-for="event in report.activity" :key="event.id">
            <li class="relative flex gap-3 pb-6 last:pb-1">
                <span class="overview-activity-marker relative z-10 mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full border-4 border-white" :data-status="event.status">
                    <span class="size-1.5 rounded-full bg-current"></span>
                </span>
                <div class="min-w-0 flex-1 pt-1">
                    <div class="flex flex-wrap items-center justify-between gap-1">
                        <p class="text-xs font-medium text-neutral-800 dark:text-content" x-text="event.title"></p>
                        <time class="text-[10px] text-neutral-400 dark:text-muted" x-text="event.date"></time>
                    </div>
                    <p class="mt-1 truncate text-xs text-neutral-500 dark:text-muted" x-text="event.name"></p>
                    <p class="mt-1 text-[10px] text-neutral-400 dark:text-muted" x-text="event.id"></p>
                </div>
            </li>
        </template>
    </ol>
    <p class="py-8 text-center text-sm text-neutral-500 dark:text-muted" x-show="report.activity.length === 0" x-cloak>No activity in this period.</p>
</x-dashboard.panel>

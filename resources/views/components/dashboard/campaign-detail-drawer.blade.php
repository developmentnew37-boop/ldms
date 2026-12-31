<dialog
    x-ref="detailDrawer"
    class="domain-dialog domain-drawer batch-dialog batch-drawer"
    aria-labelledby="campaign-detail-heading"
    @cancel.prevent="closeView"
>
    <div class="flex min-h-full flex-col" x-show="viewingCampaign">
        <header class="flex items-start justify-between gap-4 border-b border-neutral-200 dark:border-edge px-6 py-6">
            <div>
                <p class="mb-2 text-xs font-medium tracking-widest text-ink-soft uppercase">Campaign details</p>
                <h2 id="campaign-detail-heading" class="text-xl font-semibold tracking-tight" x-text="viewingCampaign?.name"></h2>
                <p class="mt-2 text-sm text-ink-soft" x-text="viewingCampaign?.slug"></p>
            </div>
            <button type="button" class="domain-icon-button" aria-label="Close campaign details" @click="closeView">
                <x-icon name="x" class="size-5" />
            </button>
        </header>

        <div class="flex-1 space-y-6 overflow-y-auto px-6 py-6" x-show="viewingCampaign">
            <div>
                <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Status</p>
                <p class="mt-2 inline-flex rounded-md border border-neutral-200 dark:border-edge bg-neutral-50 dark:bg-raised px-2 py-1 text-sm font-medium text-ink" x-text="viewingCampaign ? displayStatus(viewingCampaign) : ''"></p>
            </div>

            <div>
                <p class="text-xs font-medium tracking-wide text-ink-soft uppercase" x-text="viewingCampaign?.has_active_deletion_work ? 'Deletion progress' : 'Progress'">Progress</p>
                <div class="mt-3">
                    <div class="mb-2 flex items-center justify-between text-sm">
                        <span class="font-medium tabular-nums text-ink" x-text="viewingCampaign ? drawerProgressPercent(viewingCampaign) + '%' : ''"></span>
                        <span class="text-ink-soft" x-text="viewingCampaign ? drawerProgressLabel(viewingCampaign) : ''"></span>
                    </div>
                    <div class="batch-progress batch-progress-lg" x-show="viewingCampaign">
                        <span class="batch-progress-segment is-completed" :style="viewingCampaign ? 'width:' + drawerProgressWidths(viewingCampaign).completed + '%' : 'width:0%'"></span>
                        <span class="batch-progress-segment is-remaining" :style="viewingCampaign ? 'width:' + drawerProgressWidths(viewingCampaign).remaining + '%' : 'width:0%'"></span>
                        <span class="batch-progress-segment is-failed" :style="viewingCampaign ? 'width:' + drawerProgressWidths(viewingCampaign).failed + '%' : 'width:0%'"></span>
                    </div>
                </div>
            </div>

            <div x-show="viewingCampaign?.has_active_deletion_work" x-cloak>
                <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Deletion</p>
                <dl class="mt-3 grid gap-3 sm:grid-cols-2">
                    <div>
                        <dt class="text-xs font-medium tracking-wide text-ink-soft uppercase">Deletion started</dt>
                        <dd class="mt-1 text-sm text-ink" x-text="viewingCampaign?.deletion_progress?.started_at ? formatDate(viewingCampaign.deletion_progress.started_at) : '—'"></dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium tracking-wide text-ink-soft uppercase">Last site finished</dt>
                        <dd class="mt-1 text-sm text-ink" x-text="viewingCampaign?.deletion_progress?.last_site_finished_at ? formatDate(viewingCampaign.deletion_progress.last_site_finished_at) : '—'"></dd>
                    </div>
                </dl>
                <p class="mt-3 text-sm leading-6 text-ink" x-text="viewingCampaign?.deletion_progress?.summary || ''"></p>
            </div>

            <div>
                <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Assigned deliveries</p>
                <dl class="mt-3 grid grid-cols-3 gap-3 text-center">
                    <div class="rounded-md border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-2 py-3">
                        <dt class="text-[10px] tracking-wide text-ink-soft uppercase">Completed</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-green-700 dark:text-success" x-text="viewingCampaign?.success_count ?? 0"></dd>
                    </div>
                    <div class="rounded-md border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-2 py-3">
                        <dt class="text-[10px] tracking-wide text-ink-soft uppercase">Queued</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-ink" x-text="viewingCampaign?.remaining_count ?? 0"></dd>
                    </div>
                    <div class="rounded-md border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-2 py-3">
                        <dt class="text-[10px] tracking-wide text-ink-soft uppercase">Failed</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-red-700 dark:text-danger" x-text="viewingCampaign?.failed_count ?? 0"></dd>
                    </div>
                </dl>
            </div>

            <div>
                <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Sites (distribution)</p>
                <p class="mt-1 text-[11px] text-ink-soft">Finished includes sites that completed with some link failures.</p>
                <p
                    class="mt-1 text-[11px] text-ink-soft"
                    x-show="viewingCampaign?.has_active_remote_delete"
                    x-cloak
                >
                    Site counts are from distribution, not remote wipe.
                </p>
                <dl class="mt-3 grid grid-cols-2 gap-3 text-center sm:grid-cols-4">
                    <div class="rounded-md border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-2 py-3">
                        <dt class="text-[10px] tracking-wide text-ink-soft uppercase">Finished</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-green-700 dark:text-success" x-text="viewingCampaign?.sites?.finished ?? 0"></dd>
                    </div>
                    <div class="rounded-md border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-2 py-3">
                        <dt class="text-[10px] tracking-wide text-ink-soft uppercase">Processing</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-ink" x-text="viewingCampaign?.sites?.processing ?? 0"></dd>
                    </div>
                    <div class="rounded-md border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-2 py-3">
                        <dt class="text-[10px] tracking-wide text-ink-soft uppercase">Queued</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-ink" x-text="viewingCampaign?.sites?.queued ?? 0"></dd>
                    </div>
                    <div class="rounded-md border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-2 py-3">
                        <dt class="text-[10px] tracking-wide text-ink-soft uppercase">Failed</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-red-700 dark:text-danger" x-text="viewingCampaign?.sites?.failed ?? 0"></dd>
                    </div>
                </dl>
                <p class="mt-2 text-center text-[11px] tabular-nums text-ink-soft" x-text="viewingCampaign?.sites ? (viewingCampaign.sites.total + ' sites total') : ''"></p>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Domains</p>
                    <p class="mt-1 text-base font-medium tabular-nums text-ink" x-text="viewingCampaign?.total_domains"></p>
                </div>
                <div>
                    <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Client links</p>
                    <p class="mt-1 text-base font-medium tabular-nums text-ink" x-text="viewingCampaign?.total_links"></p>
                </div>
                <div>
                    <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Assigned deliveries</p>
                    <p class="mt-1 text-base font-medium tabular-nums text-ink" x-text="viewingCampaign?.delivery_total"></p>
                </div>
                <div>
                    <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Chunk size</p>
                    <p class="mt-1 text-base font-medium tabular-nums text-ink" x-text="viewingCampaign?.chunksize"></p>
                </div>
                <div>
                    <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Links per site</p>
                    <p class="mt-1 text-base font-medium tabular-nums text-ink" x-text="viewingCampaign?.links_per_site"></p>
                </div>
                <div>
                    <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Owner</p>
                    <p class="mt-1 text-base font-medium text-ink" x-text="viewingCampaign?.owner || '—'"></p>
                </div>
            </div>

            <div>
                <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Description</p>
                <p class="mt-1 text-sm leading-6 text-ink" x-text="viewingCampaign?.description || 'No description.'"></p>
            </div>

            <p class="mt-2 text-sm text-ink-soft" x-show="viewingLoading" x-cloak>Refreshing campaign…</p>
            <p class="domain-error mt-2" x-show="viewingError !== ''" x-cloak x-text="viewingError"></p>
            <p class="rounded-lg border border-dashed border-neutral-200 dark:border-edge px-4 py-4 text-sm text-ink-soft">
                Domain-level results are on the analysis page.
            </p>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Created</p>
                    <p class="mt-1 text-sm text-ink" x-text="viewingCampaign ? formatDate(viewingCampaign.created_at) : ''"></p>
                </div>
                <div>
                    <p class="text-xs font-medium tracking-wide text-ink-soft uppercase">Updated</p>
                    <p class="mt-1 text-sm text-ink" x-text="viewingCampaign ? formatDate(viewingCampaign.updated_at) : ''"></p>
                </div>
            </div>
        </div>

        <footer class="flex flex-wrap items-center justify-end gap-2 border-t border-neutral-200 dark:border-edge px-6 py-4">
            <a
                class="domain-button"
                x-show="viewingCampaign"
                :href="viewingCampaign ? analysisUrl(viewingCampaign) : '#'"
            >
                <x-icon name="panel" class="size-4" /> Analyze
            </a>
            <button
                type="button"
                class="domain-button"
                x-show="viewingCampaign"
                :disabled="viewingLoading"
                @click="refreshView"
            >
                <x-icon name="refresh" class="size-4" /> Refresh
            </button>
            <button type="button" class="domain-button" @click="closeView">Close</button>
        </footer>
    </div>
</dialog>

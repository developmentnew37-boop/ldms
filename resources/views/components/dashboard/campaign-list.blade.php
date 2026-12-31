<section class="overflow-hidden rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface" aria-labelledby="campaign-table-heading">
    <div class="flex flex-wrap items-center justify-between gap-4 px-5 py-5">
        <div>
            <h2 id="campaign-table-heading" class="text-sm font-semibold text-ink">Campaign directory</h2>
            <p class="mt-1 text-xs text-ink-soft">Created campaigns store campaign domains and split keyword and URL pairs.</p>
        </div>
        <div class="relative min-w-52 flex-1 sm:max-w-72">
            <x-icon name="search" class="pointer-events-none absolute top-3 left-3 size-4 text-ink-soft" />
            <input
                type="search"
                aria-label="Search campaigns"
                placeholder="Search campaigns…"
                class="domain-search"
                :value="search"
                @input.debounce.200ms="search = $event.target.value; page = 1"
            >
        </div>
    </div>

    <div class="batch-table-wrap overflow-x-auto" role="region" aria-label="Campaigns table" tabindex="0">
        <table class="domain-table batch-table w-full min-w-[76rem] table-fixed text-left text-sm">
            <caption class="sr-only">Created campaigns with domain totals, assigned-link progress, and status.</caption>
            <thead>
                <tr>
                    <th scope="col" class="batch-col-index text-right">#</th>
                    <th scope="col" class="batch-col-name">Name</th>
                    <th scope="col" class="batch-col-metric text-right">Domains</th>
                    <th scope="col" class="batch-col-metric text-right">Client links</th>
                    <th scope="col" class="batch-col-metric text-right">Assigned deliveries</th>
                    <th scope="col" class="batch-col-progress">Progress</th>
                    <th scope="col" class="batch-col-status">Status</th>
                    <th scope="col" class="batch-col-created">Created</th>
                    <th scope="col" class="batch-col-actions text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <template x-for="(batch, index) in visibleCampaigns" :key="batch.id">
                    <tr :class="{ 'is-highlighted': highlightedId === batch.id }">
                        <td class="batch-col-index text-right tabular-nums text-ink-soft" x-text="resultStart + index"></td>
                        <th scope="row" class="batch-col-name font-normal">
                            <span class="block font-medium break-words text-ink" x-text="batch.name"></span>
                            <span class="mt-1 block text-xs text-ink-soft" x-text="batch.owner ? batch.slug + ' · ' + batch.owner : batch.slug"></span>
                        </th>
                        <td class="batch-col-metric text-right tabular-nums text-ink-soft" x-text="batch.total_domains"></td>
                        <td class="batch-col-metric text-right tabular-nums text-ink-soft" x-text="batch.total_links"></td>
                        <td class="batch-col-metric text-right tabular-nums text-ink-soft" x-text="batch.delivery_total"></td>
                        <td class="batch-col-progress">
                            <button
                                type="button"
                                class="batch-progress-trigger w-full text-left"
                                @click="toggleProgress(batch.id)"
                                :aria-expanded="expandedProgressId === batch.id"
                                :aria-label="batch.name + ' progress: ' + progressLabel(batch)"
                            >
                                <div class="mb-1.5 text-[10px] tabular-nums text-neutral-500 dark:text-muted" x-text="progressPercent(batch) + '%'"></div>
                                <div class="batch-progress" role="presentation">
                                    <span class="batch-progress-segment is-completed" :style="'width:' + progressWidths(batch).completed + '%'" :title="progressParts(batch).completed + ' completed'"></span>
                                    <span class="batch-progress-segment is-remaining" :style="'width:' + progressWidths(batch).remaining + '%'" :title="progressParts(batch).remaining + ' queued'"></span>
                                    <span class="batch-progress-segment is-failed" :style="'width:' + progressWidths(batch).failed + '%'" :title="progressParts(batch).failed + ' failed'"></span>
                                </div>
                            </button>
                            <p class="mt-1.5 text-[10px] text-ink-soft" x-show="expandedProgressId === batch.id" x-cloak x-text="progressLabel(batch)"></p>
                        </td>
                        <td class="batch-col-status">
                            <span class="batch-status" :data-status="statusKey(displayStatus(batch))" x-text="displayStatus(batch)"></span>
                            <p
                                class="mt-1 text-[10px] text-ink-soft"
                                :class="{ 'batch-wipe-pulse': remoteDeletePulseIds[batch.id] }"
                                x-show="batch.remote_delete"
                                x-cloak
                                x-text="batch.remote_delete ? (batch.remote_delete.domains_done + '/' + batch.remote_delete.domains_total + ' sites · ' + batch.remote_delete.deleted_sum + ' of ' + batch.remote_delete.expected_sum + ' deleted') : ''"
                            ></p>
                            <p class="mt-1 text-[10px] text-amber-700 dark:text-warning" x-show="remoteDeleteStallHint(batch)" x-text="remoteDeleteStallHint(batch)" x-cloak></p>
                        </td>
                        <td class="batch-col-created whitespace-nowrap text-ink-soft" x-text="formatDate(batch.created_at)"></td>
                        <td class="batch-col-actions text-right">
                            <div class="flex items-center justify-end gap-1">
                                <button type="button" class="domain-icon-button" @click="openView(batch)" :aria-label="'View ' + batch.name">
                                    <x-icon name="eye" class="size-4" />
                                </button>
                                <a class="domain-icon-button" :href="analysisUrl(batch)" :aria-label="'Analyze ' + batch.name">
                                    <x-icon name="panel" class="size-4" />
                                </a>
                                <button
                                    type="button"
                                    class="domain-icon-button"
                                    x-show="batch.can_pause"
                                    x-cloak
                                    :disabled="pauseBusyId !== null"
                                    @click="pauseBatch(batch)"
                                    :aria-label="'Pause distribution for ' + batch.name"
                                >
                                    <x-icon name="pause" class="size-4" />
                                </button>
                                <button
                                    type="button"
                                    class="domain-icon-button"
                                    x-show="batch.can_resume"
                                    x-cloak
                                    :disabled="pauseBusyId !== null"
                                    @click="resumeBatch(batch)"
                                    :aria-label="'Resume distribution for ' + batch.name"
                                >
                                    <x-icon name="play" class="size-4" />
                                </button>
                                <button
                                    type="button"
                                    class="domain-icon-button"
                                    x-show="batch.can_retry_failed"
                                    x-cloak
                                    :disabled="retryBusyId !== null"
                                    @click="retryFailedBatch(batch)"
                                    :aria-label="'Retry failed domains for ' + batch.name"
                                >
                                    <x-icon name="refresh" class="size-4" />
                                </button>
                                <button
                                    type="button"
                                    class="domain-icon-button"
                                    x-show="batch.deletion_status === 'remote_failed'"
                                    x-cloak
                                    :disabled="remoteDeleteBusyId !== null"
                                    @click="retryRemoteDelete(batch)"
                                    :aria-label="'Retry remote deletion for ' + batch.name"
                                >
                                    <x-icon name="refresh" class="size-4" />
                                </button>
                                <button
                                    type="button"
                                    class="domain-icon-button"
                                    x-show="batch.deletion_status === 'deleting_remote' || batch.deletion_status === 'remote_failed'"
                                    x-cloak
                                    :disabled="remoteDeleteBusyId !== null"
                                    @click="cancelRemoteDelete(batch)"
                                    :aria-label="'Cancel remote deletion for ' + batch.name"
                                >
                                    <x-icon name="x" class="size-4" />
                                </button>
                                <button type="button" class="domain-icon-button domain-delete-action" @click="remove(batch)" :disabled="batch.deletion_status === 'deleting_remote'" :aria-label="'Delete ' + batch.name">
                                    <x-icon name="trash" class="size-4" />
                                </button>
                            </div>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>

    <div class="batch-card-list space-y-3 px-4 pb-4" x-show="filteredCampaigns.length > 0">
        <template x-for="(batch, index) in visibleCampaigns" :key="'card-' + batch.id">
            <article class="rounded-lg border border-neutral-200 dark:border-edge bg-white dark:bg-surface p-4" :class="{ 'is-highlighted': highlightedId === batch.id }">
                <div class="flex items-center justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-[10px] font-medium tracking-wide text-ink-soft uppercase">
                            #<span class="tabular-nums" x-text="resultStart + index"></span>
                        </p>
                        <h3 class="mt-1 truncate text-sm font-semibold text-ink" x-text="batch.name"></h3>
                        <p class="mt-1 truncate text-xs text-ink-soft" x-text="batch.owner ? batch.slug + ' · ' + batch.owner : batch.slug"></p>
                    </div>
                    <span class="batch-status shrink-0" :data-status="statusKey(displayStatus(batch))" x-text="displayStatus(batch)"></span>
                </div>
                <p
                    class="mt-2 text-[10px] text-ink-soft"
                    :class="{ 'batch-wipe-pulse': remoteDeletePulseIds[batch.id] }"
                    x-show="batch.remote_delete"
                    x-cloak
                    x-text="batch.remote_delete ? (batch.remote_delete.domains_done + '/' + batch.remote_delete.domains_total + ' sites · ' + batch.remote_delete.deleted_sum + ' of ' + batch.remote_delete.expected_sum + ' deleted') : ''"
                ></p>
                <p class="mt-1 text-[10px] text-amber-700 dark:text-warning" x-show="remoteDeleteStallHint(batch)" x-text="remoteDeleteStallHint(batch)" x-cloak></p>

                <button
                    type="button"
                    class="batch-progress-trigger mt-4 w-full text-left"
                    @click="toggleProgress(batch.id)"
                    :aria-expanded="expandedProgressId === batch.id"
                    :aria-label="batch.name + ' progress: ' + progressLabel(batch)"
                >
                    <div class="mb-1.5 text-[10px] tabular-nums text-neutral-500 dark:text-muted" x-text="progressPercent(batch) + '%'"></div>
                    <div class="batch-progress" role="presentation">
                        <span class="batch-progress-segment is-completed" :style="'width:' + progressWidths(batch).completed + '%'"></span>
                        <span class="batch-progress-segment is-remaining" :style="'width:' + progressWidths(batch).remaining + '%'"></span>
                        <span class="batch-progress-segment is-failed" :style="'width:' + progressWidths(batch).failed + '%'"></span>
                    </div>
                </button>
                <p class="mt-1.5 text-[10px] text-ink-soft" x-show="expandedProgressId === batch.id" x-cloak x-text="progressLabel(batch)"></p>

                <div class="mt-4 flex flex-wrap gap-x-4 gap-y-1 text-xs text-ink-soft">
                    <span><span class="font-medium tabular-nums text-ink" x-text="batch.total_domains"></span> domains</span>
                    <span><span class="font-medium tabular-nums text-ink" x-text="batch.total_links"></span> client links</span>
                    <span><span class="font-medium tabular-nums text-ink" x-text="batch.delivery_total"></span> assigned deliveries</span>
                    <span x-text="formatDate(batch.created_at)"></span>
                </div>

                <div class="mt-4 flex items-center justify-end gap-1 border-t border-neutral-100 dark:border-edge pt-3">
                    <button type="button" class="domain-icon-button" @click="openView(batch)" :aria-label="'View ' + batch.name">
                        <x-icon name="eye" class="size-4" />
                    </button>
                    <a class="domain-icon-button" :href="analysisUrl(batch)" :aria-label="'Analyze ' + batch.name">
                        <x-icon name="panel" class="size-4" />
                    </a>
                    <button
                        type="button"
                        class="domain-icon-button"
                        x-show="batch.can_pause"
                        x-cloak
                        :disabled="pauseBusyId !== null"
                        @click="pauseBatch(batch)"
                        :aria-label="'Pause distribution for ' + batch.name"
                    >
                        <x-icon name="pause" class="size-4" />
                    </button>
                    <button
                        type="button"
                        class="domain-icon-button"
                        x-show="batch.can_resume"
                        x-cloak
                        :disabled="pauseBusyId !== null"
                        @click="resumeBatch(batch)"
                        :aria-label="'Resume distribution for ' + batch.name"
                    >
                        <x-icon name="play" class="size-4" />
                    </button>
                    <button
                        type="button"
                        class="domain-icon-button"
                        x-show="batch.can_retry_failed"
                        x-cloak
                        :disabled="retryBusyId !== null"
                        @click="retryFailedBatch(batch)"
                        :aria-label="'Retry failed domains for ' + batch.name"
                    >
                        <x-icon name="refresh" class="size-4" />
                    </button>
                    <button
                        type="button"
                        class="domain-icon-button"
                        x-show="batch.deletion_status === 'remote_failed'"
                        x-cloak
                        :disabled="remoteDeleteBusyId !== null"
                        @click="retryRemoteDelete(batch)"
                        :aria-label="'Retry remote deletion for ' + batch.name"
                    >
                        <x-icon name="refresh" class="size-4" />
                    </button>
                    <button
                        type="button"
                        class="domain-icon-button"
                        x-show="batch.deletion_status === 'deleting_remote' || batch.deletion_status === 'remote_failed'"
                        x-cloak
                        :disabled="remoteDeleteBusyId !== null"
                        @click="cancelRemoteDelete(batch)"
                        :aria-label="'Cancel remote deletion for ' + batch.name"
                    >
                        <x-icon name="x" class="size-4" />
                    </button>
                    <button type="button" class="domain-icon-button domain-delete-action" @click="remove(batch)" :disabled="batch.deletion_status === 'deleting_remote'" :aria-label="'Delete ' + batch.name">
                        <x-icon name="trash" class="size-4" />
                    </button>
                </div>
            </article>
        </template>
    </div>

    <div class="flex flex-col items-center gap-3 px-6 py-16 text-center" x-show="filteredCampaigns.length === 0">
        <x-icon name="link" class="mb-1 size-6 text-ink-soft" />
        <h3 class="font-medium text-ink" x-text="campaigns.length === 0 ? 'No campaigns yet' : 'No campaigns match'">No campaigns yet</h3>
        <p class="max-w-sm text-sm text-ink-soft" x-text="campaigns.length === 0 ? 'Create a campaign to split links across campaign domains.' : 'Try a different search to find an existing campaign.'">Create a campaign to split links across campaign domains.</p>
        <button
            type="button"
            class="domain-button"
            @click="campaigns.length === 0 ? openCreate() : clearFilters()"
            x-text="campaigns.length === 0 ? 'Create a campaign' : 'Clear search'"
        ></button>
    </div>

    <footer class="flex flex-wrap items-center justify-between gap-4 border-t border-neutral-200 dark:border-edge px-5 py-4 text-xs text-ink-soft" x-show="filteredCampaigns.length > 0">
        <p role="status" aria-live="polite">
            <span class="font-medium tabular-nums text-ink" x-text="resultStart + '–' + resultEnd"></span>
            of <span x-text="filteredCampaigns.length"></span> campaigns
            <span x-show="filteredCampaigns.length !== campaigns.length" x-text="' (' + campaigns.length + ' total)'"></span>
        </p>
        <div class="flex flex-wrap items-center gap-4">
            <label class="flex items-center gap-2">Rows per page
                <select class="domain-select py-1.5" x-model.number="pageSize" @change="page = 1">
                    <option value="10">10</option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                </select>
            </label>
            <nav class="flex items-center gap-2" aria-label="Campaign pagination">
                <button type="button" class="domain-icon-button" :disabled="page <= 1" @click="page--" aria-label="Previous page">
                    <x-icon name="chevron" class="size-4 rotate-90" />
                </button>
                <span class="min-w-16 text-center tabular-nums" x-text="page + ' / ' + pageCount" aria-label="Current page"></span>
                <button type="button" class="domain-icon-button" :disabled="page >= pageCount" @click="page++" aria-label="Next page">
                    <x-icon name="chevron" class="size-4 -rotate-90" />
                </button>
            </nav>
        </div>
    </footer>
</section>

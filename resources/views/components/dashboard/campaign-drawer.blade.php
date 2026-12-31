<dialog
    x-ref="drawer"
    class="domain-dialog domain-drawer batch-dialog batch-drawer"
    aria-labelledby="campaign-drawer-heading"
    aria-describedby="campaign-drawer-description"
    @cancel.prevent="requestClose"
>
    <div class="flex min-h-full flex-col">
        <header class="flex items-start justify-between gap-4 border-b border-neutral-200 dark:border-edge px-6 py-6">
            <div>
                <p class="mb-2 text-xs font-medium tracking-widest text-ink-soft uppercase">New campaign</p>
                <h2 id="campaign-drawer-heading" class="text-xl font-semibold tracking-tight">Create campaign</h2>
                <p id="campaign-drawer-description" class="mt-2 text-sm text-ink-soft">Three steps: basics, campaign domains, then keyword and URL pairs.</p>
                <div class="mt-4 flex flex-wrap gap-2" aria-label="Campaign creation steps">
                    <span class="batch-step" :data-active="step === 1" :data-done="step > 1">1 Basics</span>
                    <span class="batch-step" :data-active="step === 2" :data-done="step > 2">2 Domains</span>
                    <span class="batch-step" :data-active="step === 3">3 Keywords &amp; URLs</span>
                </div>
            </div>
            <button type="button" class="domain-icon-button" aria-label="Close campaign panel" :disabled="loading" @click="requestClose">
                <x-icon name="x" class="size-5" />
            </button>
        </header>

        <div class="flex-1 overflow-y-auto px-6 py-6">
            <p class="domain-error mb-4" x-show="formError !== ''" x-cloak x-text="formError"></p>

            <div x-show="step === 1" x-cloak class="space-y-5">
                <label class="block" for="campaign-name">
                    <span class="text-sm font-medium text-ink">Campaign name</span>
                    <input
                        id="campaign-name"
                        x-ref="nameInput"
                        type="text"
                        class="mt-2 block w-full rounded-lg border bg-white dark:bg-surface px-3 py-3 text-base text-ink outline-none"
                        :class="errors.name !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'"
                        x-model="name"
                        :aria-invalid="errors.name !== ''"
                        :disabled="loading"
                        autocomplete="off"
                    >
                    <p class="mt-2 text-sm text-red-600 dark:text-danger" x-show="errors.name !== ''" x-cloak x-text="errors.name"></p>
                </label>

                <div>
                    <span class="text-sm font-medium text-ink">Chunk size</span>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <template x-for="size in [50, 100, 200]" :key="size">
                            <button type="button" class="batch-chip" :data-active="Number(chunksize) === size" :disabled="loading" @click="setChunksize(size)" x-text="size"></button>
                        </template>
                    </div>
                    <input
                        id="campaign-chunksize"
                        type="number"
                        min="1"
                        class="mt-3 block w-full rounded-lg border bg-white dark:bg-surface px-3 py-3 text-base text-ink outline-none"
                        :class="errors.chunksize !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'"
                        x-model.number="chunksize"
                        :aria-invalid="errors.chunksize !== ''"
                        :disabled="loading"
                    >
                    <p class="mt-2 text-sm text-ink-soft">Uses the Settings default (<span class="tabular-nums" x-text="defaultChunksize"></span>). Assigned site links are grouped into chunks of this size.</p>
                    <p class="mt-2 text-sm text-red-600 dark:text-danger" x-show="errors.chunksize !== ''" x-cloak x-text="errors.chunksize"></p>
                </div>

                <label class="block" for="campaign-links-per-site">
                    <span class="text-sm font-medium text-ink">Links per site</span>
                    <input
                        id="campaign-links-per-site"
                        type="number"
                        min="1"
                        class="mt-2 block w-full rounded-lg border bg-white dark:bg-surface px-3 py-3 text-base text-ink outline-none"
                        :class="errors.links_per_site !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'"
                        x-model.number="linksPerSite"
                        :aria-invalid="errors.links_per_site !== ''"
                        :disabled="loading"
                    >
                    <p class="mt-2 text-sm text-ink-soft">Each selected site receives this many links, wrapping the list when needed. Leftover links go to earlier sites on later rounds. Assigned deliveries are not client links times domains.</p>
                    <p class="mt-2 text-sm text-red-600 dark:text-danger" x-show="errors.links_per_site !== ''" x-cloak x-text="errors.links_per_site"></p>
                </label>

                <label class="block" for="campaign-description">
                    <span class="text-sm font-medium text-ink">Description</span>
                    <textarea
                        id="campaign-description"
                        rows="4"
                        class="mt-2 block min-h-28 w-full rounded-lg border bg-white dark:bg-surface px-3 py-3 text-base text-ink outline-none"
                        :class="errors.description !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'"
                        x-model="description"
                        :disabled="loading"
                    ></textarea>
                    <p class="mt-2 text-sm text-red-600 dark:text-danger" x-show="errors.description !== ''" x-cloak x-text="errors.description"></p>
                </label>
            </div>

            <div x-show="step === 2" x-cloak class="space-y-5">
                <div>
                    <p class="text-sm font-medium text-ink">Selection mode</p>
                    <div class="batch-mode mt-2">
                        <button type="button" class="batch-chip" :data-active="domainMode === 'category'" :disabled="loading" @click="setDomainMode('category')">Category</button>
                        <button type="button" class="batch-chip" :data-active="domainMode === 'group'" :disabled="loading" @click="setDomainMode('group')">Group</button>
                        <button type="button" class="batch-chip" :data-active="domainMode === 'count'" :disabled="loading" @click="setDomainMode('count')">Count</button>
                        <button type="button" class="batch-chip" :data-active="domainMode === 'all'" :disabled="loading" @click="setDomainMode('all')">All</button>
                        <button type="button" class="batch-chip" :data-active="domainMode === 'paste'" :disabled="loading" @click="setDomainMode('paste')">Paste</button>
                    </div>
                </div>

                <div x-show="domainMode === 'paste'" class="space-y-3">
                    <label class="block" for="campaign-domain-paste">
                        <span class="text-sm font-medium text-ink">Paste domain names</span>
                        <textarea
                            id="campaign-domain-paste"
                            rows="8"
                            class="mt-2 block min-h-36 w-full rounded-lg border border-rule dark:border-edge bg-white dark:bg-surface px-3 py-3 font-mono text-sm text-ink outline-none"
                            placeholder="one.example.com&#10;two.example.com"
                            x-model="domainPaste"
                            @input="schedulePasteDomains"
                            @blur="flushPasteDomains"
                            :disabled="loading"
                        ></textarea>
                    </label>
                    <p class="text-sm text-ink-soft">
                        One per line (commas or spaces OK). Selection updates as you paste or type. Only domains already in your catalog can match. Disconnected domains are included if present.
                    </p>
                    <div class="space-y-2" x-show="pasteApplied" x-cloak>
                        <p class="text-sm text-ink">
                            <span class="font-medium tabular-nums" x-text="pasteMatchedIds.length"></span> matched
                            <span class="text-ink-soft">·</span>
                            <span class="font-medium tabular-nums" x-text="pasteInvalid.length"></span> invalid
                            <span class="text-ink-soft">·</span>
                            <span class="font-medium tabular-nums" x-text="pasteUnmatched.length"></span> not found
                        </p>
                        <div class="space-y-1" x-show="pasteInvalid.length > 0">
                            <p class="text-xs font-medium text-ink-soft">Invalid</p>
                            <ul class="list-disc space-y-0.5 pl-5 text-xs text-ink-soft">
                                <template x-for="(item, index) in pasteInvalidPreview" :key="'invalid-' + index">
                                    <li class="break-all" x-text="item"></li>
                                </template>
                            </ul>
                            <p class="text-xs text-ink-soft" x-show="pasteInvalidMore > 0" x-text="'and ' + pasteInvalidMore + ' more'"></p>
                        </div>
                        <div class="space-y-1" x-show="pasteUnmatched.length > 0">
                            <p class="text-xs font-medium text-ink-soft">Not found</p>
                            <ul class="list-disc space-y-0.5 pl-5 text-xs text-ink-soft">
                                <template x-for="(item, index) in pasteUnmatchedPreview" :key="'unmatched-' + index">
                                    <li class="break-all" x-text="item"></li>
                                </template>
                            </ul>
                            <p class="text-xs text-ink-soft" x-show="pasteUnmatchedMore > 0" x-text="'and ' + pasteUnmatchedMore + ' more'"></p>
                        </div>
                    </div>
                </div>

                <div x-show="domainMode === 'category'" class="space-y-2">
                    <p class="text-sm text-ink-soft">Choose one or more categories.</p>
                    <template x-for="category in categoryOptions" :key="category.id">
                        <button
                            type="button"
                            class="batch-option"
                            :data-selected="isCategorySelected(category.id)"
                            :disabled="loading"
                            @click="toggleCategory(category.id)"
                        >
                            <span class="mt-0.5 size-4 shrink-0 rounded border border-neutral-300 dark:border-edge" :class="isCategorySelected(category.id) ? 'bg-logo border-logo' : 'bg-white dark:bg-surface'"></span>
                            <span>
                                <span class="block text-sm font-medium text-ink" x-text="category.name"></span>
                                <span class="block text-xs text-ink-soft" x-show="category.is_default">Default</span>
                            </span>
                        </button>
                    </template>
                    <p class="text-sm text-ink-soft" x-show="categoryOptions.length === 0">No categories available.</p>
                </div>

                <div x-show="domainMode === 'group'" class="space-y-2">
                    <p class="text-sm text-ink-soft">Choose one or more groups.</p>
                    <template x-for="group in groupOptions" :key="group.id">
                        <button
                            type="button"
                            class="batch-option"
                            :data-selected="isGroupSelected(group.id)"
                            :disabled="loading"
                            @click="toggleGroup(group.id)"
                        >
                            <span class="mt-0.5 size-4 shrink-0 rounded border border-neutral-300 dark:border-edge" :class="isGroupSelected(group.id) ? 'bg-logo border-logo' : 'bg-white dark:bg-surface'"></span>
                            <span>
                                <span class="block text-sm font-medium text-ink" x-text="group.name"></span>
                                <span class="block text-xs text-ink-soft" x-show="group.is_default">Default</span>
                            </span>
                        </button>
                    </template>
                    <p class="text-sm text-ink-soft" x-show="groupOptions.length === 0">No groups available.</p>
                </div>

                <div x-show="domainMode === 'count'" class="space-y-3">
                    <label class="block" for="campaign-domain-count">
                        <span class="text-sm font-medium text-ink">How many domains?</span>
                        <input
                            id="campaign-domain-count"
                            type="number"
                            min="1"
                            class="mt-2 block w-full rounded-lg border border-rule dark:border-edge bg-white dark:bg-surface px-3 py-3 text-base text-ink outline-none"
                            x-model.number="domainCount"
                            @input="applyDomainMode()"
                            :disabled="loading"
                        >
                    </label>
                    <p class="text-sm text-ink-soft">Connected domains are preferred, then newest first.</p>
                </div>

                <p class="text-sm text-ink-soft" x-show="domainMode === 'all'">Every domain in the catalog is selected. Uncheck any you want to leave out.</p>

                <div class="space-y-3 border-t border-neutral-200 dark:border-edge pt-5">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <p class="text-sm font-medium text-ink">Domains</p>
                            <p class="mt-1 text-xs text-ink-soft">
                                <span class="font-medium tabular-nums text-ink" x-text="selectedDomainIds.length"></span>
                                selected of
                                <span class="tabular-nums" x-text="domains.length"></span>
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                class="domain-button"
                                :disabled="loading || (domainMode === 'paste' ? pasteMatchedIds.length === 0 : domains.length === 0)"
                                @click="selectAllDomains"
                            >Select all</button>
                            <button type="button" class="domain-button" :disabled="loading || selectedDomainIds.length === 0" @click="clearDomains">Clear</button>
                        </div>
                    </div>

                    <div class="relative">
                        <x-icon name="search" class="pointer-events-none absolute top-3 left-3 size-4 text-ink-soft" />
                        <input
                            type="search"
                            aria-label="Search domains"
                            placeholder="Search domains…"
                            class="domain-search"
                            x-model="domainSearch"
                            :disabled="loading"
                        >
                    </div>

                    <p class="text-sm text-red-600 dark:text-danger" x-show="errors.domain_ids !== ''" x-cloak x-text="errors.domain_ids"></p>

                    <div class="max-h-72 space-y-2 overflow-y-auto pr-1">
                        <template x-for="domain in visibleDomains" :key="domain.id">
                            <button
                                type="button"
                                class="batch-option"
                                :data-selected="isDomainSelected(domain.id)"
                                :disabled="loading"
                                @click="toggleDomain(domain.id)"
                            >
                                <span
                                    class="batch-check mt-0.5 inline-flex size-4 shrink-0 items-center justify-center rounded border"
                                    :class="isDomainSelected(domain.id) ? 'border-logo bg-logo text-white' : 'border-neutral-300 dark:border-edge bg-white dark:bg-surface text-transparent'"
                                >
                                    <x-icon name="check" class="size-3" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm font-medium text-ink" x-text="domain.name"></span>
                                    <span class="mt-1 flex flex-wrap items-center gap-2">
                                        <span class="text-xs text-ink-soft" x-text="domain.category + ' · ' + domain.group"></span>
                                        <span class="rounded-md px-2 py-0.5 text-xs font-medium" :class="connectionClass(domain)" x-text="domain.connection_label"></span>
                                    </span>
                                </span>
                            </button>
                        </template>
                        <p class="rounded-lg border border-dashed border-neutral-200 dark:border-edge px-4 py-8 text-center text-sm text-ink-soft" x-show="filteredDomains.length === 0">
                            <span x-text="domains.length === 0 ? 'No domains available yet.' : 'No domains match this search.'"></span>
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-3" x-show="filteredDomains.length > 0">
                        <p class="text-xs text-ink-soft" x-text="domainListCaption"></p>
                        <button
                            type="button"
                            class="domain-button"
                            x-show="canLoadMoreDomains"
                            :disabled="loading"
                            @click="loadMoreDomains"
                        >Load more</button>
                    </div>
                </div>
            </div>

            <div x-show="step === 3" x-cloak class="space-y-5">
                <div class="batch-summary">
                    <span><strong x-text="keywordLines.length"></strong> keywords</span>
                    <span><strong x-text="urlLines.length"></strong> URLs</span>
                    <span>
                        <strong x-text="linesMatch ? 'Matched' : 'Mismatch'"></strong>
                        line counts
                    </span>
                    <span><strong x-text="keywordLines.length"></strong> client links</span>
                    <span><strong x-text="linksPerSite"></strong> links per site</span>
                    <span><strong x-text="assignedDeliveries"></strong> assigned deliveries</span>
                    <span><strong x-text="estimatedChunks"></strong> estimated chunks</span>
                    <span><strong x-text="selectedDomainIds.length"></strong> domains</span>
                </div>

                <div class="batch-pair-grid">
                    <label class="block" for="campaign-keywords">
                        <span class="text-sm font-medium text-ink">Keywords</span>
                        <textarea
                            id="campaign-keywords"
                            class="batch-textarea mt-2 block w-full rounded-lg border bg-white dark:bg-surface px-3 py-3 text-ink outline-none"
                            :class="errors.keywords !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'"
                            x-model="keywords"
                            :aria-invalid="errors.keywords !== ''"
                            :disabled="loading"
                            placeholder="one keyword per line"
                        ></textarea>
                        <p class="mt-2 text-sm text-red-600 dark:text-danger" x-show="errors.keywords !== ''" x-cloak x-text="errors.keywords"></p>
                    </label>

                    <label class="block" for="campaign-urls">
                        <span class="text-sm font-medium text-ink">URLs</span>
                        <textarea
                            id="campaign-urls"
                            class="batch-textarea mt-2 block w-full rounded-lg border bg-white dark:bg-surface px-3 py-3 text-ink outline-none"
                            :class="errors.urls !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'"
                            x-model="urls"
                            :aria-invalid="errors.urls !== ''"
                            :disabled="loading"
                            placeholder="one URL per line"
                        ></textarea>
                        <p class="mt-2 text-sm text-red-600 dark:text-danger" x-show="errors.urls !== ''" x-cloak x-text="errors.urls"></p>
                    </label>
                </div>

                <p class="text-sm text-ink-soft">Line 1 keyword pairs with line 1 URL. Counts must match exactly.</p>
            </div>
        </div>

        <footer class="flex flex-wrap items-center justify-between gap-3 border-t border-neutral-200 dark:border-edge px-6 py-4">
            <button type="button" class="domain-button" :disabled="loading || step === 1" @click="previousStep">Back</button>
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" class="domain-button" :disabled="loading" @click="requestClose">Cancel</button>
                <button type="button" class="domain-button domain-button-primary" x-show="step < 3" :disabled="loading || ! canGoNext" @click="nextStep">Next</button>
                <button type="button" class="domain-button domain-button-primary" x-show="step === 3" :disabled="loading" @click="submit" x-text="createLabel"></button>
            </div>
        </footer>
    </div>
</dialog>

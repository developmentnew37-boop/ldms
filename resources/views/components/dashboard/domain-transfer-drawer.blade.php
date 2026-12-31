<dialog x-ref="transferDrawer" class="domain-dialog domain-drawer" aria-labelledby="domain-transfer-heading" aria-describedby="domain-transfer-description" @cancel.prevent="closeTransfer">
    <div class="flex min-h-full flex-col">
        <header class="flex items-start justify-between gap-4 border-b border-neutral-200 dark:border-edge px-6 py-6">
            <div>
                <p class="mb-2 text-xs font-medium tracking-widest text-ink-soft uppercase" x-text="transferTargetType === 'group' ? 'Group move' : 'Category move'"></p>
                <h2 id="domain-transfer-heading" class="text-xl font-semibold tracking-tight">Transfer domains</h2>
                <p id="domain-transfer-description" class="mt-2 text-sm text-ink-soft" x-text="transferTargetType === 'group' ? 'Move domains into another group. Categories stay the same.' : 'Move domains into another category. Groups stay the same.'"></p>
            </div>
            <button type="button" class="domain-icon-button" aria-label="Close transfer panel" :disabled="transferring" @click="closeTransfer"><x-icon name="x" class="size-5" /></button>
        </header>
        <form class="flex flex-1 flex-col" @submit.prevent="submitTransfer">
            <div class="flex-1 space-y-6 overflow-y-auto px-6 py-7">
                <div>
                    <p class="mb-2 block text-sm font-medium text-ink">Transfer to</p>
                    <div class="flex rounded-lg border border-neutral-200 dark:border-edge p-1" role="group" aria-label="Transfer target type">
                        <button
                            type="button"
                            class="flex-1 rounded-md px-3 py-2 text-sm font-medium"
                            :class="transferTargetType === 'category' ? 'bg-neutral-900 text-white dark:bg-ink dark:text-surface' : 'text-ink-soft hover:text-ink'"
                            :disabled="transferring"
                            @click="setTransferTargetType('category')"
                        >Category</button>
                        <button
                            type="button"
                            class="flex-1 rounded-md px-3 py-2 text-sm font-medium"
                            :class="transferTargetType === 'group' ? 'bg-neutral-900 text-white dark:bg-ink dark:text-surface' : 'text-ink-soft hover:text-ink'"
                            :disabled="transferring"
                            @click="setTransferTargetType('group')"
                        >Group</button>
                    </div>
                </div>

                <div x-show="transferTargetType === 'category'">
                    <label for="domain-transfer-category" class="block text-sm font-medium text-ink">Target category</label>
                    <select
                        id="domain-transfer-category"
                        x-ref="transferCategoryInput"
                        class="domain-select mt-2 block h-12 w-full bg-white dark:bg-surface px-3 text-base text-ink"
                        x-model="transferCategoryId"
                        :disabled="transferring"
                    >
                        <option value="">Choose a category…</option>
                        <template x-for="option in categoryOptions" :key="option.id">
                            <option :value="String(option.id)" x-text="option.name"></option>
                        </template>
                    </select>
                    <p class="domain-error mt-3" role="alert" x-show="transferErrors.categoryId" x-text="transferErrors.categoryId"></p>
                </div>

                <div x-show="transferTargetType === 'group'" x-cloak>
                    <label for="domain-transfer-group" class="block text-sm font-medium text-ink">Target group</label>
                    <select
                        id="domain-transfer-group"
                        x-ref="transferGroupInput"
                        class="domain-select mt-2 block h-12 w-full bg-white dark:bg-surface px-3 text-base text-ink"
                        x-model="transferGroupId"
                        :disabled="transferring"
                    >
                        <option value="">Choose a group…</option>
                        <template x-for="option in groupOptions" :key="option.id">
                            <option :value="String(option.id)" x-text="option.name"></option>
                        </template>
                    </select>
                    <p class="domain-error mt-3" role="alert" x-show="transferErrors.groupId" x-text="transferErrors.groupId"></p>
                </div>

                <div>
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                        <div class="flex rounded-lg border border-neutral-200 dark:border-edge p-1" role="tablist" aria-label="Transfer method">
                            <button
                                type="button"
                                id="transfer-tab-select"
                                role="tab"
                                class="rounded-md px-3 py-2 text-sm font-medium"
                                :class="transferMethod === 'select' ? 'bg-neutral-900 text-white dark:bg-ink dark:text-surface' : 'text-ink-soft hover:text-ink'"
                                :aria-selected="transferMethod === 'select'"
                                aria-controls="transfer-panel-select"
                                :disabled="transferring"
                                @click="transferMethod = 'select'"
                            >Select</button>
                            <button
                                type="button"
                                id="transfer-tab-paste"
                                role="tab"
                                class="rounded-md px-3 py-2 text-sm font-medium"
                                :class="transferMethod === 'paste' ? 'bg-neutral-900 text-white dark:bg-ink dark:text-surface' : 'text-ink-soft hover:text-ink'"
                                :aria-selected="transferMethod === 'paste'"
                                aria-controls="transfer-panel-paste"
                                :disabled="transferring"
                                @click="transferMethod = 'paste'"
                            >Paste</button>
                        </div>
                        <p class="text-xs tabular-nums text-ink-soft" x-text="transferSelectedCountLabel"></p>
                    </div>

                    <div
                        id="transfer-panel-select"
                        role="tabpanel"
                        aria-labelledby="transfer-tab-select"
                        x-show="transferMethod === 'select'"
                        x-cloak
                    >
                        <div class="relative mb-3">
                            <x-icon name="search" class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-ink-soft" />
                            <input
                                id="domain-transfer-search"
                                type="search"
                                class="domain-search h-12 w-full text-base"
                                placeholder="Search by domain name…"
                                :value="transferSearch"
                                :disabled="transferring"
                                @input.debounce.200ms="onTransferSearchInput($event.target.value)"
                            >
                        </div>
                        <div class="mb-3 flex flex-wrap items-center gap-2">
                            <button type="button" class="domain-button" :disabled="transferring || transferOptions.length === 0" @click="selectAllTransferPage">Select page</button>
                            <button type="button" class="domain-button" :disabled="transferring || transferSelectedIds.length === 0" @click="resetTransferSelection">Deselect all</button>
                        </div>
                        <div class="max-h-72 overflow-y-auto rounded-lg border border-neutral-200 dark:border-edge">
                            <template x-if="transferOptionsLoading && transferOptions.length === 0">
                                <p class="px-4 py-6 text-sm text-ink-soft">Loading domains…</p>
                            </template>
                            <template x-if="!transferOptionsLoading && transferOptions.length === 0">
                                <p class="px-4 py-6 text-sm text-ink-soft">No domains match this search.</p>
                            </template>
                            <ul class="divide-y divide-neutral-200 dark:divide-edge" x-show="transferOptions.length > 0">
                                <template x-for="option in transferOptions" :key="option.id">
                                    <li>
                                        <label class="flex cursor-pointer items-center gap-3 px-4 py-3 text-sm text-ink hover:bg-neutral-50 dark:hover:bg-raised">
                                            <input
                                                type="checkbox"
                                                class="size-4 rounded border-neutral-300 text-ink"
                                                :checked="isTransferSelected(option.id)"
                                                :disabled="transferring"
                                                @change="toggleTransferSelection(option)"
                                            >
                                            <span class="min-w-0 truncate font-medium" x-text="option.name"></span>
                                        </label>
                                    </li>
                                </template>
                            </ul>
                        </div>
                        <div class="mt-3 flex items-center justify-between gap-3" x-show="transferOptionsMeta.last_page > 1">
                            <button type="button" class="domain-button" :disabled="transferring || transferOptionsMeta.current_page <= 1" @click="changeTransferOptionsPage(transferOptionsMeta.current_page - 1)">Previous</button>
                            <p class="text-xs tabular-nums text-ink-soft" x-text="`Page ${transferOptionsMeta.current_page} of ${transferOptionsMeta.last_page}`"></p>
                            <button type="button" class="domain-button" :disabled="transferring || transferOptionsMeta.current_page >= transferOptionsMeta.last_page" @click="changeTransferOptionsPage(transferOptionsMeta.current_page + 1)">Next</button>
                        </div>
                        <p class="domain-error mt-3" role="alert" x-show="transferErrors.domainIds" x-text="transferErrors.domainIds"></p>
                    </div>

                    <div
                        id="transfer-panel-paste"
                        role="tabpanel"
                        aria-labelledby="transfer-tab-paste"
                        x-show="transferMethod === 'paste'"
                        x-cloak
                    >
                        <div class="mb-3 flex justify-end">
                            <button type="button" class="domain-button" :disabled="transferring || transferNamesText.trim() === ''" @click="clearTransferPaste">Clear</button>
                        </div>
                        <textarea
                            id="domain-transfer-names"
                            x-ref="transferNamesInput"
                            rows="10"
                            class="block min-h-48 w-full rounded-lg border border-rule dark:border-edge bg-white dark:bg-surface px-3 py-3 text-base text-ink outline-none focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-logo dark:focus-visible:outline-accent"
                            placeholder="one.example&#10;two.example"
                            x-model="transferNamesText"
                            :disabled="transferring"
                        ></textarea>
                        <p class="mt-2 text-xs text-ink-soft">One domain per line. Invalid or unknown names are reported after transfer.</p>
                        <p class="domain-error mt-3" role="alert" x-show="transferErrors.names" x-text="transferErrors.names"></p>
                    </div>
                </div>

                <p class="domain-error" role="alert" x-show="transferFormError" x-text="transferFormError"></p>
                <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" x-show="transferNotFound.length > 0">
                    <p class="font-medium">Not found</p>
                    <p class="mt-1 break-words" x-text="transferNotFound.join(', ')"></p>
                </div>
            </div>
            <footer class="flex items-center justify-end gap-3 border-t border-neutral-200 dark:border-edge px-6 py-5">
                <button type="button" class="domain-button" :disabled="transferring" @click="closeTransfer">Cancel</button>
                <button type="submit" class="domain-button domain-button-primary" :disabled="transferring" x-text="transferring ? 'Transferring…' : 'Transfer'">Transfer</button>
            </footer>
        </form>
    </div>
</dialog>

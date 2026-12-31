<form id="domain-form" method="POST" action="{{ route('admin.campaign-domains.store') }}" class="flex flex-1 flex-col" autocomplete="off" novalidate @submit.prevent="submit" :aria-busy="loading">
    @csrf
    <div class="flex-1 space-y-6 px-6 py-7">
        <p class="domain-error" role="alert" x-show="formError" x-text="formError"></p>
        <fieldset class="space-y-6 disabled:opacity-70" :disabled="loading">
            <label class="block" for="name">
                <span class="text-sm font-medium text-ink">Domain</span>
                <input id="name" name="name" type="text" x-ref="nameInput" x-model="name" placeholder="e.g. aangankrafts.shop" autocomplete="off" :aria-invalid="errors.name !== ''" :aria-describedby="errors.name !== '' ? 'name-error' : null" :class="errors.name !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'" class="mt-2 block w-full rounded-lg border bg-white dark:bg-surface px-3 py-3 text-base text-ink outline-none focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-logo dark:focus-visible:outline-accent">
                <p id="name-error" class="mt-2 text-sm text-red-600 dark:text-danger" x-show="errors.name !== ''" x-cloak x-text="errors.name"></p>
            </label>
            <div>
                <label class="block" for="api_key">
                    <span class="text-sm font-medium text-ink">API key</span>
                    <div class="relative mt-2">
                        <input id="api_key" name="api_key" x-ref="apiKeyInput" x-model="apiKey" placeholder="Bearer token for this domain" autocomplete="new-password" :type="showKey ? 'text' : 'password'" :aria-invalid="errors.apiKey !== ''" :aria-describedby="errors.apiKey !== '' ? 'api-key-error' : 'api-key-hint'" :class="errors.apiKey !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'" class="block w-full rounded-lg border bg-white dark:bg-surface px-3 py-3 pr-12 text-base text-ink outline-none focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-logo dark:focus-visible:outline-accent">
                        <button type="button" class="absolute inset-y-0 right-0 flex w-11 items-center justify-center text-ink-soft" :aria-label="showKey ? 'Hide API key' : 'Show API key'" :aria-pressed="showKey" @click="showKey = ! showKey">
                            <x-icon name="eye" class="size-5" x-show="! showKey" />
                            <x-icon name="eye-off" class="size-5" x-cloak x-show="showKey" />
                        </button>
                    </div>
                </label>
                <p id="api-key-hint" class="mt-2 text-xs text-ink-soft" x-text="editingId === null ? 'Sent as a Bearer token. It is stored encrypted and is not shown again.' : 'Leave this blank to keep the current key.'"></p>
                <p id="api-key-error" class="mt-2 text-sm text-red-600 dark:text-danger" x-show="errors.apiKey !== ''" x-cloak x-text="errors.apiKey"></p>
            </div>
            <label class="block" for="category_id">
                <span class="text-sm font-medium text-ink">Category</span>
                <select id="category_id" name="category_id" x-ref="categoryInput" x-model="categoryId" :aria-invalid="errors.categoryId !== ''" :class="errors.categoryId !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'" class="domain-select mt-2 block h-12 w-full bg-white dark:bg-surface px-3 text-base text-ink">
                    <template x-for="category in categoryOptions" :key="category.id">
                        <option :value="String(category.id)" x-text="category.name"></option>
                    </template>
                </select>
                <p class="mt-2 text-sm text-red-600 dark:text-danger" x-show="errors.categoryId !== ''" x-cloak x-text="errors.categoryId"></p>
            </label>
            <label class="block" for="group_id">
                <span class="text-sm font-medium text-ink">Group</span>
                <select id="group_id" name="group_id" x-ref="groupInput" x-model="groupId" :aria-invalid="errors.groupId !== ''" :class="errors.groupId !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'" class="domain-select mt-2 block h-12 w-full bg-white dark:bg-surface px-3 text-base text-ink">
                    <template x-for="group in groupOptions" :key="group.id">
                        <option :value="String(group.id)" x-text="group.name"></option>
                    </template>
                </select>
                <p class="mt-2 text-sm text-red-600 dark:text-danger" x-show="errors.groupId !== ''" x-cloak x-text="errors.groupId"></p>
            </label>
            <div>
                <label class="block" for="notes">
                    <span class="text-sm font-medium text-ink">Notes</span>
                    <textarea id="notes" name="notes" rows="4" x-ref="notesInput" x-model="notes" placeholder="Optional context for this domain" :aria-invalid="errors.notes !== ''" :class="errors.notes !== '' ? 'border-red-600 dark:border-danger-edge' : 'border-rule dark:border-edge'" class="mt-2 block min-h-28 w-full rounded-lg border bg-white dark:bg-surface px-3 py-3 text-base text-ink outline-none focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-logo dark:focus-visible:outline-accent"></textarea>
                </label>
                <div class="mt-2 flex justify-between gap-3 text-xs text-ink-soft"><span>Optional.</span><span class="shrink-0 tabular-nums" x-text="Array.from(notes).length + ' / 500'"></span></div>
                <p class="mt-2 text-sm text-red-600 dark:text-danger" x-show="errors.notes !== ''" x-cloak x-text="errors.notes"></p>
            </div>
        </fieldset>
    </div>
    <footer class="sticky bottom-0 border-t border-neutral-200 dark:border-edge bg-white dark:bg-surface px-6 py-5">
        <div class="mb-4 rounded-lg border border-orange-200 dark:border-accent-edge bg-orange-50 dark:bg-accent-soft p-4" x-show="discardChanges" role="alert">
            <p class="text-sm font-medium text-ink">Discard changes?</p>
            <p class="mt-1 text-xs text-ink-soft">Your unsaved changes will be lost.</p>
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" class="domain-button" x-ref="keepEditing" @click="keepEditing">Keep editing</button>
                <button type="button" class="domain-button domain-button-danger" @click="closeEditor" :disabled="loading">Discard changes</button>
            </div>
        </div>
        <div class="flex justify-end gap-3">
            <button type="button" class="domain-button" :disabled="loading" @click="requestClose">Cancel</button>
            <button type="submit" class="domain-button domain-button-primary" :disabled="loading || discardChanges">
                <span x-show="loading" class="size-3.5 animate-spin rounded-full border-2 border-white/40 border-t-white motion-reduce:animate-none" aria-hidden="true"></span>
                <span x-text="label">Create domain</span>
            </button>
        </div>
    </footer>
</form>

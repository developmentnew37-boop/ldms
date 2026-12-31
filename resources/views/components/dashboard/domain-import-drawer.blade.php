<dialog x-ref="importDrawer" class="domain-dialog domain-drawer" aria-labelledby="domain-import-heading" aria-describedby="domain-import-description" @cancel.prevent="closeImport">
    <div class="flex min-h-full flex-col">
        <header class="flex items-start justify-between gap-4 border-b border-neutral-200 dark:border-edge px-6 py-6">
            <div>
                <p class="mb-2 text-xs font-medium tracking-widest text-ink-soft uppercase">Bulk import</p>
                <h2 id="domain-import-heading" class="text-xl font-semibold tracking-tight">Import domains</h2>
                <p id="domain-import-description" class="mt-2 text-sm text-ink-soft">Upload an .xlsx file with one domain per row. Existing names are updated.</p>
            </div>
            <button type="button" class="domain-icon-button" aria-label="Close import panel" :disabled="importing" @click="closeImport"><x-icon name="x" class="size-5" /></button>
        </header>
        <form class="flex flex-1 flex-col" @submit.prevent="submitImport">
            <div class="flex-1 space-y-5 px-6 py-6">
                <div>
                    <label for="domain-import-file" class="mb-2 block text-sm font-medium text-ink">Excel file</label>
                    <input
                        id="domain-import-file"
                        x-ref="importFileInput"
                        type="file"
                        accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        class="domain-file"
                        :disabled="importing"
                        @change="onImportFileChange"
                    >
                    <p class="mt-2 text-xs text-ink-soft" x-show="importFileName" x-text="importFileName"></p>
                    <p class="domain-error mt-3" role="alert" x-show="importErrors.file" x-text="importErrors.file"></p>
                </div>
                <div class="rounded-lg border border-neutral-200 dark:border-edge bg-neutral-50 dark:bg-raised px-4 py-3 text-sm leading-6 text-ink-soft">
                    <p class="font-medium text-ink">Required columns</p>
                    <p class="mt-1"><code class="text-ink">domain</code>, <code class="text-ink">api_url</code>, <code class="text-ink">api_key</code></p>
                    <p class="mt-3 font-medium text-ink">Optional columns</p>
                    <p class="mt-1"><code class="text-ink">category</code> and <code class="text-ink">group</code> slugs. Blank or unknown values use Default.</p>
                </div>
                <p class="domain-error" role="alert" x-show="importFormError" x-text="importFormError"></p>
            </div>
            <footer class="flex items-center justify-end gap-3 border-t border-neutral-200 dark:border-edge px-6 py-5">
                <button type="button" class="domain-button" :disabled="importing" @click="closeImport">Cancel</button>
                <button type="submit" class="domain-button domain-button-primary" :disabled="importing || !importFileName" x-text="importing ? 'Queuing…' : 'Start import'">Start import</button>
            </footer>
        </form>
    </div>
</dialog>

<section class="mt-6 overflow-hidden rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface" aria-labelledby="domain-imports-heading">
    <div class="flex flex-wrap items-center justify-between gap-4 px-5 py-5">
        <div>
            <h2 id="domain-imports-heading" class="text-sm font-semibold text-ink">Imports</h2>
            <p class="mt-1 text-xs text-ink-soft">Uploaded spreadsheets stay until you delete them. Domains are not removed with the file.</p>
        </div>
        <span class="rounded-md border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-2 py-0.5 text-xs tabular-nums text-ink-soft" x-text="imports.length" aria-label="Total imports"></span>
    </div>
    <div class="overflow-x-auto">
        <table class="domain-table w-full min-w-[720px] table-fixed text-left text-sm">
            <thead>
                <tr>
                    <th scope="col" class="w-[28%]">File</th>
                    <th scope="col" class="w-[14%]">Status</th>
                    <th scope="col" class="w-[22%]">Rows</th>
                    <th scope="col" class="w-[16%]" x-show="imports.some((item) => item.owner)">Owner</th>
                    <th scope="col" class="w-[14%]">Created</th>
                    <th scope="col" class="w-[6%]"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <template x-if="imports.length === 0">
                    <tr>
                        <td colspan="6" class="px-5 py-10 text-center text-sm text-ink-soft">No imports yet. Use Import to upload an Excel file.</td>
                    </tr>
                </template>
                <template x-for="item in imports" :key="item.id">
                    <tr>
                        <td>
                            <p class="font-medium break-all text-ink" x-text="item.filename"></p>
                        </td>
                        <td>
                            <span class="domain-import-status" :data-status="item.status" x-text="importStatusLabel(item.status)"></span>
                        </td>
                        <td class="tabular-nums text-ink-soft">
                            <span x-text="item.total_rows"></span>
                            <span aria-hidden="true"> · </span>
                            <span x-text="item.rows_imported + ' imported'"></span>
                            <span aria-hidden="true"> · </span>
                            <span x-text="item.rows_skipped + ' skipped'"></span>
                        </td>
                        <td x-show="imports.some((row) => row.owner)" x-text="item.owner || '—'"></td>
                        <td class="text-ink-soft" x-text="importCreatedLabel(item.created_at)"></td>
                        <td>
                            <button type="button" class="domain-icon-button domain-delete-action" :aria-label="'Delete import ' + item.filename" title="Delete import" :disabled="deletingImportId !== null" @click="removeImport(item)">
                                <x-icon name="trash" class="size-4" />
                            </button>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>
</section>

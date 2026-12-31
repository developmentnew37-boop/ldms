<dialog x-ref="importDeleteDialog" class="domain-dialog domain-confirmation" aria-labelledby="domain-import-delete-heading" aria-describedby="domain-import-delete-description" @cancel.prevent="closeImportDelete">
    <div class="p-6" :aria-busy="deletingImportId !== null">
        <div class="mb-4 flex size-10 items-center justify-center rounded-full bg-red-50 dark:bg-danger-soft text-red-700 dark:text-danger"><x-icon name="trash" class="size-5" /></div>
        <h2 id="domain-import-delete-heading" class="text-lg font-semibold">Delete import?</h2>
        <p id="domain-import-delete-description" class="mt-2 text-sm leading-6 break-words text-ink-soft">You’re about to delete <strong class="font-medium text-ink" x-text="importDeleteTarget?.filename"></strong> and its stored file. Domains created or updated by this import stay in the directory.</p>
        <p class="domain-error mt-4" role="alert" x-show="importDeleteError" x-text="importDeleteError"></p>
        <div class="mt-6 flex justify-end gap-3">
            <button type="button" class="domain-button" x-ref="cancelImportDelete" autofocus :disabled="deletingImportId !== null" @click="closeImportDelete">Cancel</button>
            <button type="button" class="domain-button domain-button-danger" :disabled="deletingImportId !== null" @click="confirmImportDelete" x-text="deletingImportId !== null ? 'Deleting…' : 'Delete import'">Delete import</button>
        </div>
    </div>
</dialog>

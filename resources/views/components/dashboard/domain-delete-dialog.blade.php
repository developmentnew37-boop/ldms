@props(['inUseMessage' => 'Domains used by a batch cannot be deleted.'])

<dialog x-ref="deleteDialog" class="domain-dialog domain-confirmation" aria-labelledby="domain-delete-heading" aria-describedby="domain-delete-description" @cancel.prevent="closeDelete">
    <div class="p-6" :aria-busy="deletingId !== null">
        <div class="mb-4 flex size-10 items-center justify-center rounded-full bg-red-50 dark:bg-danger-soft text-red-700 dark:text-danger"><x-icon name="trash" class="size-5" /></div>
        <h2 id="domain-delete-heading" class="text-lg font-semibold">Delete domain?</h2>
        <p id="domain-delete-description" class="mt-2 text-sm leading-6 break-words text-ink-soft">You’re about to delete <strong class="font-medium text-ink" x-text="deleteTarget?.name"></strong>. This cannot be undone. {{ $inUseMessage }}</p>
        <p class="domain-error mt-4" role="alert" x-show="deleteError" x-text="deleteError"></p>
        <div class="mt-6 flex justify-end gap-3">
            <button type="button" class="domain-button" x-ref="cancelDelete" autofocus :disabled="deletingId !== null" @click="closeDelete">Cancel</button>
            <button type="button" class="domain-button domain-button-danger" :disabled="deletingId !== null" @click="confirmDelete" x-text="deletingId !== null ? 'Deleting…' : 'Delete domain'">Delete domain</button>
        </div>
    </div>
</dialog>

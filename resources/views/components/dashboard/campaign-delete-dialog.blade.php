<dialog
    x-ref="deleteDialog"
    class="domain-dialog domain-confirmation"
    aria-labelledby="batch-delete-heading"
    aria-describedby="batch-delete-description"
    @cancel.prevent="closeDelete"
>
    <div class="p-6" :aria-busy="deletingId !== null">
        <div class="mb-4 flex size-10 items-center justify-center rounded-full bg-red-50 dark:bg-danger-soft text-red-700 dark:text-danger">
            <x-icon name="trash" class="size-5" />
        </div>
        <h2 id="batch-delete-heading" class="text-lg font-semibold">Delete campaign?</h2>
        <p id="batch-delete-description" class="mt-2 text-sm leading-6 break-words text-ink-soft">
            You’re about to delete
            <strong class="font-medium text-ink" x-text="deleteTarget?.name"></strong>
            and its stored links and domain assignments. This cannot be undone.
        </p>

        <fieldset class="mt-4 space-y-3" :disabled="deletingId !== null">
            <legend class="sr-only">Delete mode</legend>
            <label class="flex items-start gap-3 text-sm leading-6 text-ink">
                <input
                    type="radio"
                    class="mt-1 size-4 shrink-0 border-neutral-300 text-red-700 focus:ring-red-600 dark:border-edge dark:bg-surface"
                    name="batch-delete-mode"
                    value="local"
                    x-model="deleteMode"
                >
                <span>
                    <span class="font-medium">This system only</span>
                    <span class="mt-0.5 block text-ink-soft">Remotes may keep the distributed links.</span>
                </span>
            </label>
            <label class="flex items-start gap-3 text-sm leading-6 text-ink">
                <input
                    type="radio"
                    class="mt-1 size-4 shrink-0 border-neutral-300 text-red-700 focus:ring-red-600 dark:border-edge dark:bg-surface"
                    name="batch-delete-mode"
                    value="remote"
                    x-model="deleteMode"
                    :disabled="!deleteTarget?.completed_at"
                >
                <span>
                    <span class="font-medium">This system and remote sites</span>
                    <span class="mt-0.5 block text-ink-soft">Delete remote links first; remove this campaign only after every site succeeds.</span>
                    <span class="mt-0.5 block text-ink-soft" x-show="deleteTarget && !deleteTarget.completed_at">Available after distribution finishes.</span>
                </span>
            </label>
        </fieldset>

        <p class="domain-error mt-4" role="alert" x-show="deleteError" x-text="deleteError"></p>
        <div class="mt-6 flex justify-end gap-3">
            <button
                type="button"
                class="domain-button"
                x-ref="cancelDelete"
                autofocus
                :disabled="deletingId !== null"
                @click="closeDelete"
            >Cancel</button>
            <button
                type="button"
                class="domain-button domain-button-danger"
                :disabled="deletingId !== null || (deleteMode === 'remote' && !deleteTarget?.completed_at)"
                @click="confirmDelete"
                x-text="deletingId !== null ? 'Deleting…' : (deleteMode === 'remote' ? 'Start remote delete' : 'Delete campaign')"
            >Delete campaign</button>
        </div>
    </div>
</dialog>

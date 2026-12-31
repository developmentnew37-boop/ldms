<dialog x-ref="deleteDialog" class="category-dialog category-confirmation" aria-labelledby="category-delete-heading" aria-describedby="category-delete-description" @cancel.prevent="closeDelete">
    <div class="p-6" :aria-busy="deletingId !== null">
        <div class="mb-4 flex size-10 items-center justify-center rounded-full bg-red-50 dark:bg-danger-soft text-red-700 dark:text-danger"><x-icon name="trash" class="size-5" /></div>
        <h2 id="category-delete-heading" class="text-lg font-semibold">Delete category?</h2>
        <p id="category-delete-description" class="mt-2 text-sm leading-6 break-words text-ink-soft">
            You’re about to delete <strong class="font-medium text-ink" x-text="deleteTarget?.name"></strong>. This cannot be undone.
        </p>
        <template x-if="deleteNeedsReassign">
            <div class="mt-4 space-y-3">
                <p class="text-sm leading-6 text-ink-soft">
                    This will move
                    <strong class="font-medium text-ink" x-text="Number(deleteTarget?.domains_count ?? 0).toLocaleString()"></strong>
                    <span x-text="(deleteTarget?.domains_count ?? 0) === 1 ? 'domain' : 'domains'"></span>
                    to Default.
                </p>
                <label class="flex items-start gap-3 text-sm leading-6 text-ink">
                    <input
                        type="checkbox"
                        class="mt-1 size-4 shrink-0 rounded border-neutral-300 text-red-700 focus:ring-red-600 dark:border-edge dark:bg-surface"
                        x-model="reassignConfirmed"
                        :disabled="deletingId !== null"
                    >
                    <span>Move domains to Default and delete this category.</span>
                </label>
            </div>
        </template>
        <p class="category-error mt-4" role="alert" x-show="deleteError" x-text="deleteError"></p>
        <div class="mt-6 flex justify-end gap-3">
            <button type="button" class="category-button" x-ref="cancelDelete" autofocus :disabled="deletingId !== null" @click="closeDelete">Cancel</button>
            <button
                type="button"
                class="category-button category-button-danger"
                :disabled="deletingId !== null || (deleteNeedsReassign && !reassignConfirmed)"
                @click="confirmDelete"
                x-text="deletingId !== null ? 'Deleting…' : 'Delete category'"
            >Delete category</button>
        </div>
    </div>
</dialog>

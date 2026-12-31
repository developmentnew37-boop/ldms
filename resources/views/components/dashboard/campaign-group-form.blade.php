<form id="group-form" method="POST" action="{{ route('admin.campaign-groups.store') }}" class="flex flex-1 flex-col" autocomplete="off" novalidate @submit.prevent="submit" :aria-busy="loading">
    <div class="flex-1 space-y-6 px-6 py-7">
        <p class="group-error" role="alert" x-show="formError" x-text="formError"></p>
        <fieldset class="space-y-6 disabled:opacity-70" :disabled="loading">
            <x-dashboard.field label="Name" name="name" x-ref="nameInput" autofocus placeholder="e.g. City desks" />
            <div>
                <x-dashboard.field label="Description" name="description" type="textarea" x-ref="descriptionInput" placeholder="What belongs in this group?" />
                <div class="mt-2 flex justify-between gap-3 text-xs text-ink-soft"><span>Optional. A little context goes a long way.</span><span class="shrink-0 tabular-nums" x-text="Array.from(description).length + ' / 500'"></span></div>
            </div>
        </fieldset>
        <p class="border-t border-neutral-100 dark:border-edge pt-5 text-xs leading-5 text-ink-soft">The slug is generated from the group name. Changing the name also updates its slug.</p>
    </div>
    <footer class="sticky bottom-0 border-t border-neutral-200 dark:border-edge bg-white dark:bg-surface px-6 py-5">
        <div class="mb-4 rounded-lg border border-orange-200 dark:border-accent-edge bg-orange-50 dark:bg-accent-soft p-4" x-show="discardChanges" role="alert">
            <p class="text-sm font-medium text-ink">Discard changes?</p>
            <p class="mt-1 text-xs text-ink-soft">Your unsaved changes will be lost.</p>
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" class="group-button" x-ref="keepEditing" @click="keepEditing">Keep editing</button>
                <button type="button" class="group-button group-button-danger" @click="closeEditor" :disabled="loading">Discard changes</button>
            </div>
        </div>
        <div class="flex justify-end gap-3">
            <button type="button" class="group-button" :disabled="loading" @click="requestClose">Cancel</button>
            <button type="submit" class="group-button group-button-primary" :disabled="loading || discardChanges">
                <span x-show="loading" class="size-3.5 animate-spin rounded-full border-2 border-white/40 border-t-white motion-reduce:animate-none" aria-hidden="true"></span>
                <span x-text="label">Create group</span>
            </button>
        </div>
    </footer>
</form>

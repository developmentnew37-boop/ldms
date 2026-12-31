<dialog x-ref="drawer" class="group-dialog group-drawer" aria-labelledby="group-drawer-heading" aria-describedby="group-drawer-description" @cancel.prevent="requestClose">
    <div class="flex min-h-full flex-col">
        <header class="flex items-start justify-between gap-4 border-b border-neutral-200 dark:border-edge px-6 py-6">
            <div>
                <p class="mb-2 text-xs font-medium tracking-widest text-ink-soft uppercase">Group details</p>
                <h2 id="group-drawer-heading" class="text-xl font-semibold tracking-tight" x-text="heading">New group</h2>
                <p id="group-drawer-description" class="mt-2 text-sm text-ink-soft">Give related domains a meaningful home.</p>
            </div>
            <button type="button" class="group-icon-button" aria-label="Close group panel" :disabled="loading" @click="requestClose"><x-icon name="x" class="size-5" /></button>
        </header>
        <x-dashboard.campaign-group-form />
    </div>
</dialog>

<dialog x-ref="drawer" class="category-dialog category-drawer" aria-labelledby="category-drawer-heading" aria-describedby="category-drawer-description" @cancel.prevent="requestClose">
    <div class="flex min-h-full flex-col">
        <header class="flex items-start justify-between gap-4 border-b border-neutral-200 dark:border-edge px-6 py-6">
            <div>
                <p class="mb-2 text-xs font-medium tracking-widest text-ink-soft uppercase">Category details</p>
                <h2 id="category-drawer-heading" class="text-xl font-semibold tracking-tight" x-text="heading">New category</h2>
                <p id="category-drawer-description" class="mt-2 text-sm text-ink-soft">Give related domains a meaningful home.</p>
            </div>
            <button type="button" class="category-icon-button" aria-label="Close category panel" :disabled="loading" @click="requestClose"><x-icon name="x" class="size-5" /></button>
        </header>
        <x-dashboard.campaign-category-form />
    </div>
</dialog>

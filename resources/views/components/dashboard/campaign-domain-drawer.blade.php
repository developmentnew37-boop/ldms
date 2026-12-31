<dialog x-ref="drawer" class="domain-dialog domain-drawer" aria-labelledby="domain-drawer-heading" aria-describedby="domain-drawer-description" @cancel.prevent="requestClose">
    <div class="flex min-h-full flex-col">
        <header class="flex items-start justify-between gap-4 border-b border-neutral-200 dark:border-edge px-6 py-6">
            <div>
                <p class="mb-2 text-xs font-medium tracking-widest text-ink-soft uppercase">Domain details</p>
                <h2 id="domain-drawer-heading" class="text-xl font-semibold tracking-tight" x-text="heading">New domain</h2>
                <p id="domain-drawer-description" class="mt-2 text-sm text-ink-soft">The API key is checked against this domain after you save.</p>
            </div>
            <button type="button" class="domain-icon-button" aria-label="Close domain panel" :disabled="loading" @click="requestClose"><x-icon name="x" class="size-5" /></button>
        </header>
        <x-dashboard.campaign-domain-form />
    </div>
</dialog>

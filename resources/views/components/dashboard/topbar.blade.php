<div class="flex min-w-0 items-center gap-3">
    <button
        type="button"
        class="sidebar-header-toggle inline-flex size-11 shrink-0 items-center justify-center rounded-lg"
        data-sidebar-toggle
        aria-controls="dashboard-sidebar"
        @click="$store.shell.toggleNav()"
        :aria-expanded="$store.shell.desktop ? ! $store.shell.collapsed : $store.shell.mobileOpen"
        :aria-label="$store.shell.desktop ? ($store.shell.collapsed ? 'Expand sidebar' : 'Collapse sidebar') : ($store.shell.mobileOpen ? 'Close menu' : 'Open menu')"
    >
        <x-icon name="menu" class="size-5" />
    </button>
</div>

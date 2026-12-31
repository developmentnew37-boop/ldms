<aside
    id="dashboard-sidebar"
    class="shell-sidebar fixed z-40 flex flex-col"
    :class="$store.shell.mobileOpen && 'is-drawer-open'"
    :inert="!$store.shell.desktop && !$store.shell.mobileOpen"
    :role="!$store.shell.desktop && $store.shell.mobileOpen ? 'dialog' : null"
    :aria-modal="!$store.shell.desktop && $store.shell.mobileOpen ? 'true' : null"
    aria-label="Workspace navigation"
>
    <div class="sidebar-brand-area">
        <x-dashboard.brand />
        <button type="button" class="sidebar-close" data-sidebar-close aria-label="Close navigation" @click="$store.shell.closeMobile()">
            <x-icon name="x" class="size-5" />
        </button>
    </div>

    <nav class="sidebar-navigation" aria-label="Primary" @scroll="$store.shell.hideTooltip()" @click="if ($event.target.closest('a[href]')) $store.shell.closeMobile(false)">
        <div class="sidebar-section">
            <p class="sidebar-section-heading">Workspace</p>
            <x-dashboard.nav-link icon="dashboard" label="Dashboard" :href="route('admin.dashboard')" :current="request()->routeIs('admin.dashboard')" tooltip />
        </div>

        <div class="sidebar-section" data-sidebar-section="distribution">
            <button type="button" class="sidebar-section-heading sidebar-section-toggle" aria-controls="sidebar-distribution" :aria-expanded="$store.shell.sectionVisible('distribution')" @click="$store.shell.toggleSection('distribution')">
                <span>Distribution</span>
                <x-icon name="chevron" class="sidebar-section-chevron size-3.5" ::class="$store.shell.sections.distribution && 'is-open'" />
            </button>
            <div id="sidebar-distribution" class="sidebar-section-content" :class="$store.shell.sectionVisible('distribution') && 'is-open'" :inert="!$store.shell.sectionVisible('distribution')">
                <div class="sidebar-section-inner">
                    <div class="sidebar-section-links">
                        <x-dashboard.nav-link icon="link" label="Link batches" :href="route('admin.batches.index')" :current="request()->routeIs('admin.batches.*')" tooltip />
                        <x-dashboard.nav-link icon="globe" label="Domains" :href="route('admin.domains.index')" :current="request()->routeIs('admin.domains.*')" tooltip />
                        <x-dashboard.nav-link icon="tags" label="Categories" :href="route('admin.categories.index')" :current="request()->routeIs('admin.categories.*')" tooltip />
                        <x-dashboard.nav-link icon="folder" label="Groups" :href="route('admin.groups.index')" :current="request()->routeIs('admin.groups.*')" tooltip />
                    </div>
                </div>
            </div>
        </div>

        <div class="sidebar-section" data-sidebar-section="campaigns">
            <button type="button" class="sidebar-section-heading sidebar-section-toggle" aria-controls="sidebar-campaigns" :aria-expanded="$store.shell.sectionVisible('campaigns')" @click="$store.shell.toggleSection('campaigns')">
                <span>Campaigns</span>
                <x-icon name="chevron" class="sidebar-section-chevron size-3.5" ::class="$store.shell.sections.campaigns && 'is-open'" />
            </button>
            <div id="sidebar-campaigns" class="sidebar-section-content" :class="$store.shell.sectionVisible('campaigns') && 'is-open'" :inert="!$store.shell.sectionVisible('campaigns')">
                <div class="sidebar-section-inner">
                    <div class="sidebar-section-links">
                        <x-dashboard.nav-link icon="link" label="Campaigns" :href="route('admin.campaigns.index')" :current="request()->routeIs('admin.campaigns.*')" tooltip />
                        <x-dashboard.nav-link icon="globe" label="Campaign domains" :href="route('admin.campaign-domains.index')" :current="request()->routeIs('admin.campaign-domains.*')" tooltip />
                        <x-dashboard.nav-link icon="tags" label="Campaign categories" :href="route('admin.campaign-categories.index')" :current="request()->routeIs('admin.campaign-categories.*')" tooltip />
                        <x-dashboard.nav-link icon="folder" label="Campaign groups" :href="route('admin.campaign-groups.index')" :current="request()->routeIs('admin.campaign-groups.*')" tooltip />
                    </div>
                </div>
            </div>
        </div>

        <div class="sidebar-section" data-sidebar-section="wpBatches">
            <button type="button" class="sidebar-section-heading sidebar-section-toggle" aria-controls="sidebar-wp-batches" :aria-expanded="$store.shell.sectionVisible('wpBatches')" @click="$store.shell.toggleSection('wpBatches')">
                <span>WP batches</span>
                <x-icon name="chevron" class="sidebar-section-chevron size-3.5" ::class="$store.shell.sections.wpBatches && 'is-open'" />
            </button>
            <div id="sidebar-wp-batches" class="sidebar-section-content" :class="$store.shell.sectionVisible('wpBatches') && 'is-open'" :inert="!$store.shell.sectionVisible('wpBatches')">
                <div class="sidebar-section-inner">
                    <div class="sidebar-section-links">
                        <x-dashboard.nav-link icon="link" label="WP batches" :href="route('admin.wp-batches.index')" :current="request()->routeIs('admin.wp-batches.*')" tooltip />
                        <x-dashboard.nav-link icon="globe" label="WP domains" :href="route('admin.wp-domains.index')" :current="request()->routeIs('admin.wp-domains.*')" tooltip />
                        <x-dashboard.nav-link icon="tags" label="WP categories" :href="route('admin.wp-categories.index')" :current="request()->routeIs('admin.wp-categories.*')" tooltip />
                        <x-dashboard.nav-link icon="folder" label="WP groups" :href="route('admin.wp-groups.index')" :current="request()->routeIs('admin.wp-groups.*')" tooltip />
                    </div>
                </div>
            </div>
        </div>

        <div class="sidebar-section sidebar-section-settings">
            <x-dashboard.nav-link icon="lock" label="Webhook" :href="route('admin.webhook.show')" :current="request()->routeIs('admin.webhook.*')" tooltip />
            @if (auth()->user() && in_array(auth()->user()->role, ['super_admin', 'admin'], true))
                <x-dashboard.nav-link icon="users" label="Team accounts" :href="route('admin.accounts.index')" :current="request()->routeIs('admin.accounts.*')" tooltip />
                <x-dashboard.nav-link icon="settings" label="Settings" :href="route('admin.settings.edit')" :current="request()->routeIs('admin.settings.*')" tooltip />
                <x-dashboard.nav-link icon="queue" label="Horizon" :href="route('horizon.index')" :current="request()->routeIs('horizon.*')" tooltip />
            @endif
        </div>
    </nav>

    <div class="sidebar-footer">
        <x-dashboard.tooltip label="Expand sidebar" class="w-full">
            <button type="button" class="sidebar-collapse nav-row" data-sidebar-collapse aria-controls="dashboard-sidebar" :aria-expanded="!$store.shell.collapsed" :aria-label="$store.shell.collapsed ? 'Expand sidebar' : 'Collapse sidebar'" @click="$store.shell.toggleNav()">
                <x-icon name="panel-left-close" class="nav-icon sidebar-collapse-icon size-5 shrink-0" />
                <span class="nav-label">Collapse sidebar</span>
            </button>
        </x-dashboard.tooltip>
    </div>
</aside>

<div
    class="sidebar-backdrop fixed inset-0 z-30 lg:hidden"
    x-show="$store.shell.mobileOpen"
    x-cloak
    aria-hidden="true"
    x-transition.opacity.duration.200ms
    @click="$store.shell.closeMobile()"
></div>

<template x-teleport="body">
    <div
        id="sidebar-tooltip"
        role="tooltip"
        class="sidebar-tooltip"
        x-show="$store.shell.tooltip.open"
        x-cloak
        :style="{ left: $store.shell.tooltip.left + 'px', top: $store.shell.tooltip.top + 'px' }"
        @mouseenter="$store.shell.keepTooltip()"
        @mouseleave="$store.shell.leaveTooltip()"
        x-text="$store.shell.tooltip.label"
    ></div>
</template>

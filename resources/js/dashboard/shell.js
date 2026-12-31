const sidebarStorageKey = 'ldms-sidebar';
const sectionsStorageKey = 'ldms-sidebar-sections';

export default function dashboardShell() {
    let sidebar;
    let opener;
    let dropdownTrigger;
    let tooltipTrigger;
    let tooltipTimer;
    let tooltipHideTimer;
    let backgroundState = [];

    return {
        collapsed: document.documentElement.classList.contains('sidebar-collapsed'),
        desktop: window.matchMedia('(min-width: 1024px)').matches,
        mobileOpen: false,
        sections: { distribution: true, campaigns: true, wpBatches: true },
        openGroup: null,
        openDropdown: null,
        brandTip: false,
        tooltip: { open: false, label: '', left: 0, top: 0 },

        init() {
            sidebar = document.getElementById('dashboard-sidebar');

            try {
                const saved = JSON.parse(sessionStorage.getItem(sectionsStorageKey) || '{}');
                for (const key of Object.keys(this.sections)) {
                    if (typeof saved?.[key] === 'boolean') {
                        this.sections[key] = saved[key];
                    }
                }
            } catch {
                // Navigation remains usable when storage is unavailable or malformed.
            }

            const activeSection = sidebar?.querySelector('[aria-current="page"]')?.closest('[data-sidebar-section]')?.dataset.sidebarSection;
            if (activeSection) {
                this.sections[activeSection] = true;
            }

            window.matchMedia('(min-width: 1024px)').addEventListener('change', (event) => {
                const focusedInside = sidebar?.contains(document.activeElement);
                this.closeMobile(false);
                this.desktop = event.matches;
                this.hideTooltip();
                if (focusedInside) {
                    document.querySelector(event.matches ? '[data-sidebar-collapse]' : '[data-sidebar-toggle]')?.focus();
                }
            });

            document.addEventListener('keydown', (event) => this.trapMobileFocus(event));
            window.addEventListener('resize', () => this.hideTooltip());
            requestAnimationFrame(() => document.documentElement.classList.add('motion-ready'));
        },

        sectionVisible(id) {
            return (this.desktop && this.collapsed) || this.sections[id];
        },

        toggleSection(id) {
            this.sections[id] = !this.sections[id];
            try {
                sessionStorage.setItem(sectionsStorageKey, JSON.stringify(this.sections));
            } catch {
                // Session preferences are optional.
            }
        },

        toggleNav() {
            if (this.desktop) {
                this.setCollapsed(!this.collapsed);
            } else if (this.mobileOpen) {
                this.closeMobile();
            } else {
                this.openMobile();
            }
        },

        setCollapsed(collapsed) {
            this.hideTooltip();
            this.collapsed = collapsed;
            document.documentElement.classList.toggle('sidebar-collapsed', collapsed);
            if (collapsed) {
                this.openGroup = null;
            }
            try {
                localStorage.setItem(sidebarStorageKey, collapsed ? '1' : '0');
            } catch {
                // The in-memory preference still works without storage.
            }
        },

        openMobile() {
            if (this.desktop || !sidebar) {
                return;
            }
            opener = document.activeElement;
            this.openDropdown = null;
            this.mobileOpen = true;
            document.documentElement.classList.add('sidebar-mobile-open');
            backgroundState = [...document.querySelectorAll('[data-sidebar-background]')].map((element) => [element, element.inert]);
            for (const [element] of backgroundState) {
                element.inert = true;
            }
            requestAnimationFrame(() => {
                if (this.mobileOpen) {
                    sidebar.querySelector('[data-sidebar-close]')?.focus();
                }
            });
        },

        closeMobile(restoreFocus = true) {
            const wasOpen = this.mobileOpen;
            this.mobileOpen = false;
            document.documentElement.classList.remove('sidebar-mobile-open');
            for (const [element, inert] of backgroundState) {
                element.inert = inert;
            }
            backgroundState = [];
            if (wasOpen && restoreFocus && opener?.isConnected) {
                opener.focus();
            }
            opener = null;
        },

        trapMobileFocus(event) {
            if (!this.mobileOpen || this.desktop || event.key !== 'Tab') {
                return;
            }
            const controls = [...sidebar.querySelectorAll('a[href], button:not([disabled]), [tabindex="0"]')]
                .filter((element) => !element.closest('[inert]') && element.getClientRects().length > 0);
            const first = controls[0];
            const last = controls.at(-1);
            if (!first) {
                return;
            }
            if (event.shiftKey && (document.activeElement === first || !sidebar.contains(document.activeElement))) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && (document.activeElement === last || !sidebar.contains(document.activeElement))) {
                event.preventDefault();
                first.focus();
            }
        },

        showTooltip(trigger, label, immediate = false) {
            if (!this.desktop || !this.collapsed) {
                return;
            }
            this.hideTooltip();
            tooltipTrigger = trigger;
            const show = () => {
                const rect = trigger.getBoundingClientRect();
                this.tooltip = { open: true, label, left: rect.right + 10, top: rect.top + rect.height / 2 };
                trigger.setAttribute('aria-describedby', 'sidebar-tooltip');
                requestAnimationFrame(() => {
                    const bubble = document.getElementById('sidebar-tooltip');
                    if (!this.tooltip.open || !bubble) {
                        return;
                    }
                    const bounds = bubble.getBoundingClientRect();
                    this.tooltip.left = Math.max(8, Math.min(this.tooltip.left, window.innerWidth - bounds.width - 8));
                    this.tooltip.top = Math.max(bounds.height / 2 + 8, Math.min(this.tooltip.top, window.innerHeight - bounds.height / 2 - 8));
                });
            };
            if (immediate) {
                show();
            } else {
                tooltipTimer = window.setTimeout(show, 150);
            }
        },

        keepTooltip() {
            window.clearTimeout(tooltipHideTimer);
        },

        leaveTooltip() {
            window.clearTimeout(tooltipTimer);
            if (tooltipTrigger === document.activeElement) {
                return;
            }
            tooltipHideTimer = window.setTimeout(() => this.hideTooltip(), 150);
        },

        hideTooltip() {
            window.clearTimeout(tooltipTimer);
            window.clearTimeout(tooltipHideTimer);
            tooltipTrigger?.removeAttribute('aria-describedby');
            tooltipTrigger = null;
            this.tooltip.open = false;
        },

        toggleGroup(id) {
            if (this.desktop && this.collapsed) {
                this.setCollapsed(false);
                this.openGroup = id;
                return;
            }
            this.openGroup = this.openGroup === id ? null : id;
        },

        toggleDropdown(id, trigger = null) {
            this.openDropdown = this.openDropdown === id ? null : id;
            dropdownTrigger = this.openDropdown ? trigger : null;
            this.hideTooltip();
        },

        closeDropdown(id) {
            if (this.openDropdown === id) {
                this.openDropdown = null;
                dropdownTrigger = null;
            }
        },

        closeOverlays() {
            const hadTooltip = this.tooltip.open;
            this.hideTooltip();
            if (hadTooltip) {
                return;
            }
            if (this.openDropdown && dropdownTrigger?.isConnected) {
                dropdownTrigger.focus();
            }
            this.openDropdown = null;
            dropdownTrigger = null;
            this.brandTip = false;
            this.closeMobile();
        },
    };
}

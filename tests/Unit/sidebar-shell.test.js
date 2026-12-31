import assert from 'node:assert/strict';
import test from 'node:test';
import dashboardShell from '../../resources/js/dashboard/shell.js';

function setup(t, { desktop = true, collapsed = false, saved = null, activeSection = null, blockedStorage = false } = {}) {
    const classes = new Set(collapsed ? ['sidebar-collapsed'] : []);
    const storage = new Map(saved ? [['ldms-sidebar-sections', saved]] : []);
    const handlers = {};
    const timers = new Map();
    let timerId = 0;
    const element = (name) => ({
        name,
        isConnected: true,
        attributes: new Map(),
        focus() { document.activeElement = this; },
        setAttribute(key, value) { this.attributes.set(key, value); },
        removeAttribute(key) { this.attributes.delete(key); },
        getBoundingClientRect: () => ({ right: 72, top: 110, height: 44 }),
        getClientRects: () => [1],
        closest: () => null,
    });
    const trigger = element('header toggle');
    const close = element('close');
    const brand = element('brand');
    const link = element('link');
    const footer = element('footer toggle');
    const background = { inert: false };
    const alreadyInert = { inert: true };
    const sidebar = {
        contains: (item) => [brand, close, link, footer].includes(item),
        querySelector: (selector) => selector === '[data-sidebar-close]' ? close : activeSection ? {
            closest: () => ({ dataset: { sidebarSection: activeSection } }),
        } : null,
        querySelectorAll: () => [brand, close, link],
    };
    const fakeDocument = {
        activeElement: trigger,
        documentElement: { classList: {
            contains: (name) => classes.has(name),
            add: (name) => classes.add(name),
            remove: (name) => classes.delete(name),
            toggle: (name, enabled) => enabled ? classes.add(name) : classes.delete(name),
        } },
        getElementById: (id) => id === 'dashboard-sidebar' ? sidebar : { getBoundingClientRect: () => ({ width: 140, height: 32 }) },
        querySelector: (selector) => selector === '[data-sidebar-collapse]' ? footer : trigger,
        querySelectorAll: () => [background, alreadyInert],
        addEventListener: (name, handler) => { handlers[name] = handler; },
    };
    const fakeStorage = {
        getItem: (key) => {
            if (blockedStorage) { throw new Error('Blocked'); }
            return storage.get(key) ?? null;
        },
        setItem: (key, value) => {
            if (blockedStorage) { throw new Error('Blocked'); }
            storage.set(key, value);
        },
    };
    const fakeWindow = {
        innerWidth: 1440,
        innerHeight: 900,
        matchMedia: () => ({ matches: desktop, addEventListener: (name, handler) => { handlers.breakpoint = handler; } }),
        addEventListener: (name, handler) => { handlers[name] = handler; },
        setTimeout: (callback, delay) => { timers.set(++timerId, { callback, delay }); return timerId; },
        clearTimeout: (id) => timers.delete(id),
    };
    for (const [key, value] of Object.entries({ document: fakeDocument, window: fakeWindow, sessionStorage: fakeStorage, localStorage: fakeStorage, requestAnimationFrame: (callback) => callback() })) {
        const descriptor = Object.getOwnPropertyDescriptor(globalThis, key);
        Object.defineProperty(globalThis, key, { configurable: true, writable: true, value });
        t.after(() => descriptor ? Object.defineProperty(globalThis, key, descriptor) : delete globalThis[key]);
    }
    const shell = dashboardShell();
    shell.init();
    const runTimers = () => {
        const pending = [...timers.values()];
        timers.clear();
        pending.forEach(({ callback }) => callback());
    };
    return { shell, classes, storage, handlers, timers, trigger, close, brand, link, footer, background, alreadyInert, runTimers };
}

test('section preferences restore while the current destination stays discoverable', (t) => {
    const { shell, storage } = setup(t, { saved: '{"distribution":false,"organization":false}', activeSection: 'distribution' });
    assert.equal(shell.sectionVisible('distribution'), true);
    assert.equal(shell.sectionVisible('organization'), false);
    shell.toggleSection('organization');
    assert.deepEqual(JSON.parse(storage.get('ldms-sidebar-sections')), { distribution: true, organization: true });
});

test('collapsed navigation exposes every section and preserves expanded preferences', (t) => {
    const { shell, classes, storage } = setup(t, { saved: '{"organization":false}' });
    shell.toggleNav();
    assert.equal(shell.sectionVisible('organization'), true);
    assert.equal(classes.has('sidebar-collapsed'), true);
    assert.equal(storage.get('ldms-sidebar'), '1');
    shell.toggleNav();
    assert.equal(shell.sectionVisible('organization'), false);
    assert.equal(storage.get('ldms-sidebar'), '0');
});

test('unavailable storage does not prevent navigation', (t) => {
    const { shell } = setup(t, { blockedStorage: true });
    assert.deepEqual(shell.sections, { distribution: true, organization: true });
    shell.toggleSection('distribution');
    shell.toggleNav();
    assert.equal(shell.collapsed, true);
    assert.equal(shell.sections.distribution, false);
});

test('malformed session preferences fall back to expanded sections', (t) => {
    const { shell } = setup(t, { saved: '{broken' });
    assert.deepEqual(shell.sections, { distribution: true, organization: true });
});

test('mobile open locks the background and dismissal restores focus and prior inert state', (t) => {
    const { shell, background, alreadyInert, classes, trigger, close } = setup(t, { desktop: false });
    shell.toggleNav();
    assert.equal(shell.mobileOpen, true);
    assert.equal(background.inert, true);
    assert.equal(classes.has('sidebar-mobile-open'), true);
    assert.equal(document.activeElement, close);
    shell.closeOverlays();
    assert.equal(shell.mobileOpen, false);
    assert.equal(background.inert, false);
    assert.equal(alreadyInert.inert, true);
    assert.equal(classes.has('sidebar-mobile-open'), false);
    assert.equal(document.activeElement, trigger);
});

test('mobile Tab and Shift Tab wrap without focusing hidden section links', (t) => {
    const { shell, handlers, brand, link } = setup(t, { desktop: false });
    shell.openMobile();
    let prevented = 0;
    const key = (shiftKey) => ({ key: 'Tab', shiftKey, preventDefault: () => prevented++ });
    link.focus();
    handlers.keydown(key(false));
    assert.equal(document.activeElement, brand);
    handlers.keydown(key(true));
    assert.equal(document.activeElement, link);
    link.closest = () => ({});
    brand.focus();
    handlers.keydown(key(true));
    assert.equal(document.activeElement.name, 'close');
    assert.equal(prevented, 3);
});

test('breakpoint changes clean up the mobile overlay and keep focus on a visible control', (t) => {
    const { shell, handlers, background, classes, footer, trigger } = setup(t, { desktop: false });
    shell.openMobile();
    handlers.breakpoint({ matches: true });
    assert.equal(shell.mobileOpen, false);
    assert.equal(background.inert, false);
    assert.equal(classes.has('sidebar-mobile-open'), false);
    assert.equal(document.activeElement, footer);
    handlers.breakpoint({ matches: false });
    assert.equal(document.activeElement, trigger);
});

test('hover tooltips wait 150ms, remain hoverable, and Escape dismisses them', (t) => {
    const { shell, link, timers, runTimers } = setup(t, { collapsed: true });
    shell.showTooltip(link, 'Domains');
    assert.equal(shell.tooltip.open, false);
    assert.equal([...timers.values()][0].delay, 150);
    runTimers();
    assert.equal(shell.tooltip.label, 'Domains');
    assert.equal(link.attributes.get('aria-describedby'), 'sidebar-tooltip');
    shell.leaveTooltip();
    shell.keepTooltip();
    runTimers();
    assert.equal(shell.tooltip.open, true);
    shell.closeOverlays();
    assert.equal(shell.tooltip.open, false);
    assert.equal(link.attributes.has('aria-describedby'), false);
});

test('keyboard tooltips open immediately, stay within the viewport, and clear on expand', (t) => {
    const { shell, link, timers } = setup(t, { collapsed: true });
    link.getBoundingClientRect = () => ({ right: 1435, top: 895, height: 44 });
    shell.showTooltip(link, 'Domains', true);
    assert.equal(shell.tooltip.open, true);
    assert.equal(timers.size, 0);
    assert.equal(shell.tooltip.left, 1292);
    assert.equal(shell.tooltip.top, 876);
    shell.setCollapsed(false);
    assert.equal(shell.tooltip.open, false);
    shell.showTooltip(link, 'Domains', true);
    assert.equal(shell.tooltip.open, false);
});

test('leaving before the tooltip delay cancels its appearance', (t) => {
    const { shell, link, runTimers } = setup(t, { collapsed: true });
    shell.showTooltip(link, 'Domains');
    shell.leaveTooltip();
    runTimers();
    assert.equal(shell.tooltip.open, false);
});

test('Escape closes the account disclosure and restores its trigger focus', (t) => {
    const { shell, trigger, link } = setup(t);
    shell.toggleDropdown('account', trigger);
    link.focus();
    shell.closeOverlays();
    assert.equal(shell.openDropdown, null);
    assert.equal(document.activeElement, trigger);
});

test('closing an account disclosure on outside focus does not steal focus', (t) => {
    const { shell, trigger, link } = setup(t);
    shell.toggleDropdown('account', trigger);
    link.focus();
    shell.closeDropdown('account');
    shell.closeOverlays();
    assert.equal(shell.openDropdown, null);
    assert.equal(document.activeElement, link);
});

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import dashboardTheme from '../../resources/js/dashboard/theme.js';

const layout = readFileSync(new URL('../../resources/views/layouts/dashboard.blade.php', import.meta.url), 'utf8');
const earlyScript = layout.match(/<script>([\s\S]*?)<\/script>/)[1];

function setup(t, { saved = null, dark = false, blocked = false, admin = true } = {}) {
    const values = new Map(saved === null ? [] : [['ldms-theme', saved]]);
    const listeners = {};
    const media = { matches: dark, addEventListener: (type, handler) => { listeners.device = handler; } };
    const root = {
        dataset: {}, style: {}, classList: { add() {} },
        hasAttribute: (name) => admin && name === 'data-admin-theme',
    };
    const storage = {
        getItem: (key) => values.get(key) ?? null,
        setItem: (key, value) => values.set(key, value),
    };
    const browser = {
        matchMedia: () => media,
        addEventListener: (type, handler) => { listeners[type] = handler; },
        get localStorage() {
            if (blocked) { throw new Error('Storage blocked'); }
            return storage;
        },
    };
    const page = { documentElement: root };
    for (const [key, value] of Object.entries({ window: browser, document: page })) {
        const previous = Object.getOwnPropertyDescriptor(globalThis, key);
        Object.defineProperty(globalThis, key, { configurable: true, writable: true, value });
        t.after(() => previous ? Object.defineProperty(globalThis, key, previous) : delete globalThis[key]);
    }
    return {
        root, values, listeners, media, storage,
        boot() {
            const context = { window: browser, document: page };
            Object.defineProperty(context, 'localStorage', { get: () => browser.localStorage });
            vm.runInNewContext(earlyScript, context);
        },
        start() {
            const theme = dashboardTheme();
            theme.init();
            return theme;
        },
    };
}

for (const scenario of [
    { name: 'new browser on a dark device', dark: true, expected: 'dark' },
    { name: 'new browser on a light device', expected: 'light' },
    { name: 'explicit light on a dark device', saved: 'light', dark: true, expected: 'light' },
    { name: 'explicit dark on a light device', saved: 'dark', expected: 'dark' },
    { name: 'saved system preference', saved: 'system', dark: true, expected: 'dark' },
    { name: 'invalid stored preference', saved: 'sepia', dark: true, expected: 'dark' },
    { name: 'blocked storage', blocked: true, dark: true, expected: 'dark' },
]) {
    test(`first paint and Alpine agree for ${scenario.name}`, (t) => {
        const env = setup(t, scenario);
        env.boot();
        assert.equal(env.root.dataset.theme, scenario.expected);
        assert.equal(env.root.style.colorScheme, scenario.expected);

        env.start();
        assert.equal(env.root.dataset.theme, scenario.expected);
        assert.equal(env.root.style.colorScheme, scenario.expected);
    });
}

test('selection updates the document and saves all three preferences immediately', (t) => {
    const env = setup(t, { dark: true });
    const theme = env.start();
    theme.select('light');
    assert.equal(env.root.dataset.theme, 'light');
    assert.equal(env.values.get('ldms-theme'), 'light');
    assert.equal(theme.label, 'Theme: Light');
    theme.select('dark');
    assert.equal(env.root.dataset.theme, 'dark');
    assert.equal(env.values.get('ldms-theme'), 'dark');
    theme.select('system');
    assert.equal(env.root.dataset.theme, 'dark');
    assert.equal(env.values.get('ldms-theme'), 'system');
    assert.equal(theme.label, 'Theme: System');
});

test('device changes apply only while System is selected', (t) => {
    const env = setup(t);
    const theme = env.start();
    env.media.matches = true;
    env.listeners.device();
    assert.equal(theme.resolved, 'dark');
    theme.select('light');
    env.listeners.device();
    assert.equal(theme.resolved, 'light');
    theme.select('system');
    assert.equal(theme.resolved, 'dark');
    env.media.matches = false;
    env.listeners.device();
    assert.equal(theme.resolved, 'light');
});

test('cross-tab changes, invalid values, removal, and storage clearing synchronize', (t) => {
    const env = setup(t, { saved: 'light', dark: true });
    const theme = env.start();
    const change = (key, newValue, storageArea = env.storage) => env.listeners.storage({ key, newValue, storageArea });
    change('ldms-theme', 'dark');
    assert.equal(theme.resolved, 'dark');
    change('ldms-theme', 'light');
    assert.equal(theme.resolved, 'light');
    change('unrelated', 'dark');
    change('ldms-theme', 'dark', {});
    assert.equal(theme.resolved, 'light');
    change('ldms-theme', 'invalid');
    assert.equal(theme.preference, 'system');
    assert.equal(theme.resolved, 'dark');
    theme.select('light');
    change('ldms-theme', null);
    assert.equal(theme.resolved, 'dark');
    theme.select('light');
    change(null, null);
    assert.equal(theme.preference, 'system');
    assert.equal(theme.resolved, 'dark');
});

test('blocked storage still permits an explicit choice and device changes respect it', (t) => {
    const env = setup(t, { blocked: true, dark: true });
    const theme = env.start();
    theme.select('light');
    assert.equal(env.root.dataset.theme, 'light');
    env.listeners.device();
    env.listeners.storage({ key: 'ldms-theme', newValue: 'dark', storageArea: null });
    assert.equal(theme.resolved, 'light');
});

test('public and authentication layouts never receive theme state or listeners', (t) => {
    const env = setup(t, { admin: false, saved: 'dark', dark: true });
    env.start();
    assert.deepEqual(env.root.dataset, {});
    assert.deepEqual(env.root.style, {});
    assert.deepEqual(env.listeners, {});
});

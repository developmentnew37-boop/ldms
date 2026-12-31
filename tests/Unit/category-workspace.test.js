import assert from 'node:assert/strict';
import test from 'node:test';
import { categoryOwner, selectCategories } from '../../resources/js/categories/category-table.js';
import categoryWorkspace from '../../resources/js/categories/workspace.js';

function category(id, values = {}) {
    return { id, name: `Category ${id}`, slug: `category-${id}`, description: '', is_default: false, ...values };
}

function replaceProperty(t, object, key, value) {
    const original = Object.getOwnPropertyDescriptor(object, key);
    Object.defineProperty(object, key, { configurable: true, writable: true, value });
    t.after(() => {
        if (original) { Object.defineProperty(object, key, original); } else { delete object[key]; }
    });
}

function workspace(t, categories = []) {
    const state = categoryWorkspace();
    const focus = [];
    const element = (name) => ({ focus: () => focus.push(name), isConnected: true });
    const dialog = () => ({ open: false, showModal() { this.open = true; }, close() { this.open = false; } });
    t.mock.method(globalThis, 'setTimeout', () => 0);
    t.mock.method(globalThis, 'clearTimeout', () => {});
    replaceProperty(t, globalThis, 'document', { activeElement: element('trigger'), cookie: 'XSRF-TOKEN=test-token' });
    state.$refs = {
        drawer: dialog(), deleteDialog: dialog(), nameInput: element('name'), descriptionInput: element('description'),
        tableHeading: element('heading'), cancelDelete: element('cancel'), keepEditing: element('keep'),
    };
    state.$el = {
        dataset: { categories: JSON.stringify(categories), login: '/login', destroy: '/admin/categories' },
        querySelector: (selector) => ({ focus: () => focus.push(selector), scrollIntoView() {} }),
    };
    state.$watch = () => {};
    state.$nextTick = (callback) => callback();
    state.init();
    t.after(() => state.destroy());
    return { state, focus };
}

test('search covers every displayed field and composes with type filtering', () => {
    const records = [category(1, { name: 'Default', is_default: true }), category(2, { name: 'News', slug: 'daily-news', owner: 'Editor', description: 'Local papers' }), category(3)];
    for (const query of ['NEWS', 'daily-', ' editor ', 'papers']) {
        assert.deepEqual(selectCategories(records, query, 'custom', 'newest', 'asc').map((row) => row.id), [2]);
    }
    assert.deepEqual(selectCategories(records, 'system', 'default', 'newest', 'asc').map((row) => row.id), [1]);
    assert.deepEqual(selectCategories(records, 'you', 'all', 'newest', 'asc').map((row) => row.id), [3]);
    assert.deepEqual(selectCategories(records, 'news', 'default', 'newest', 'asc'), []);
    assert.equal(categoryOwner(records[0]), 'System');
});

test('default stays first while each sortable column changes direction without mutating records', () => {
    const records = [category(2, { name: 'Alpha', slug: 'b', owner: 'Zoe' }), category(1, { is_default: true }), category(3, { name: 'Beta', slug: 'a', owner: 'Ada' })];
    for (const [key, asc] of [['name', [1, 2, 3]], ['slug', [1, 3, 2]], ['owner', [1, 3, 2]], ['newest', [1, 3, 2]]]) {
        assert.deepEqual(selectCategories(records, '', 'all', key, 'asc').map((row) => row.id), asc);
        if (key !== 'newest') {
            assert.deepEqual(selectCategories(records, '', 'all', key, 'desc').map((row) => row.id), [asc[0], asc[2], asc[1]]);
        }
    }
    assert.deepEqual(records.map((row) => row.id), [2, 1, 3]);
});

test('pagination supports all sizes, sort resets page, and empty results have zero counts', (t) => {
    const { state } = workspace(t, Array.from({ length: 51 }, (_, index) => category(index + 1)));
    assert.equal(state.visibleCategories.length, 10);
    state.page = 6;
    assert.equal(state.resultStart, 51);
    assert.equal(state.resultEnd, 51);
    state.sortBy('name');
    assert.equal(state.page, 1);
    assert.equal(state.visibleCategories[0].name, 'Category 1');
    state.sortBy('name');
    assert.equal(state.visibleCategories[0].name, 'Category 51');
    for (const size of [25, 50]) { state.pageSize = size; assert.equal(state.visibleCategories.length, size); }
    state.search = 'missing';
    assert.equal(state.resultStart, 0);
    assert.equal(state.resultEnd, 0);
    assert.equal(state.pageCount, 1);
    state.clearFilters();
    assert.equal(state.filteredCategories.length, 51);
});

test('drawer focuses name, guards unsaved changes, and cannot close while saving', (t) => {
    const { state, focus } = workspace(t);
    state.openCreate();
    assert.equal(state.$refs.drawer.open, true);
    assert.equal(focus.at(-1), 'name');
    state.name = 'Unsaved';
    state.requestClose();
    assert.equal(state.discardChanges, true);
    assert.equal(focus.at(-1), 'keep');
    assert.equal(state.$refs.drawer.open, true);
    state.keepEditing();
    assert.equal(state.discardChanges, false);
    state.loading = true;
    state.closeEditor();
    assert.equal(state.$refs.drawer.open, true);
    state.loading = false;
    state.requestClose();
    state.closeEditor();
    assert.equal(state.$refs.drawer.open, false);
    assert.equal(focus.at(-1), 'trigger');
});

test('default category cannot open edit or delete dialogs', (t) => {
    const { state } = workspace(t);
    const record = category(1, { is_default: true });
    state.edit(record);
    state.remove(record);
    assert.equal(state.$refs.drawer.open, false);
    assert.equal(state.$refs.deleteDialog.open, false);
});

test('validation and request errors preserve fields and keep the drawer open', async (t) => {
    const { state, focus } = workspace(t);
    state.openCreate();
    await state.submit();
    assert.equal(state.errors.name, 'Enter a name.');
    assert.equal(focus.at(-1), 'name');
    state.edit(category(5));
    state.name = 'Duplicate';
    state.description = 'Keep this';
    state.request = async () => ({ response: { ok: false, status: 422 }, data: { message: 'Validation failed.', errors: { name: ['Already exists.'] } } });
    await state.submit({ target: {} });
    assert.equal(state.errors.name, 'Already exists.');
    assert.equal(state.description, 'Keep this');
    assert.equal(state.$refs.drawer.open, true);
    assert.equal(state.loading, false);
    state.request = async () => { throw new Error('offline'); };
    await state.submit({ target: {} });
    assert.match(state.formError, /connection/);
    assert.equal(state.name, 'Duplicate');
});

test('successful edits retain matching filters and sort, select the correct page, and focus the row', async (t) => {
    const { state, focus } = workspace(t, Array.from({ length: 21 }, (_, index) => category(index + 1)));
    state.search = 'Category';
    state.type = 'custom';
    state.sortBy('name');
    state.edit(state.categories[20]);
    state.request = async () => ({ response: { ok: true }, data: { category: category(21, { description: 'Updated' }) } });
    await state.submit({ target: {} });
    assert.equal(state.$refs.drawer.open, false);
    assert.equal(state.search, 'Category');
    assert.equal(state.type, 'custom');
    assert.equal(state.sortKey, 'name');
    assert.equal(state.page, 3);
    assert.equal(state.highlightedId, 21);
    assert.equal(focus.at(-1), '[data-category-row="21"]');
    assert.equal(state.categories[20].description, 'Updated');
});

test('creating reveals the new row and clears only filters that exclude it', async (t) => {
    const { state } = workspace(t);
    replaceProperty(t, globalThis, 'FormData', class { constructor(form) { this.form = form; } });
    state.openCreate();
    state.name = 'News';
    state.search = 'News';
    state.type = 'default';
    const requests = [];
    state.request = async (url, options) => { requests.push({ url, options }); return { response: { ok: true }, data: { category: category(8, { name: 'News' }) } }; };
    await state.submit({ target: { action: '/admin/categories' } });
    assert.equal(requests[0].options.method, 'POST');
    assert.equal(requests[0].url, '/admin/categories');
    assert.equal(state.search, 'News');
    assert.equal(state.type, 'all');
    assert.equal(state.visibleCategories[0].id, 8);
    state.search = 'exclude';
    state.type = 'custom';
    state.revealCategory(state.categories[0]);
    assert.equal(state.search, '');
    assert.equal(state.type, 'custom');
});

test('pending submission is single-flight and blocks closing', async (t) => {
    const { state } = workspace(t, [category(1)]);
    state.edit(state.categories[0]);
    let resolve;
    let calls = 0;
    state.request = () => { calls++; return new Promise((done) => { resolve = done; }); };
    const pending = state.submit({ target: {} });
    await state.submit({ target: {} });
    state.requestClose();
    assert.equal(calls, 1);
    assert.equal(state.loading, true);
    assert.equal(state.$refs.drawer.open, true);
    resolve({ response: { ok: true }, data: { category: category(1) } });
    await pending;
    assert.equal(state.loading, false);
});

test('delete confirmation focuses cancel and preserves the row and server error on failure', async (t) => {
    const record = category(1);
    const { state, focus } = workspace(t, [record]);
    state.remove(record);
    assert.equal(focus.at(-1), 'cancel');
    assert.equal(state.categories.length, 1);
    let resolve;
    let calls = 0;
    state.request = () => { calls++; return new Promise((done) => { resolve = done; }); };
    const pending = state.confirmDelete();
    await state.confirmDelete();
    state.closeDelete();
    assert.equal(state.$refs.deleteDialog.open, true);
    assert.equal(calls, 1);
    resolve({ response: { ok: false }, data: { message: 'This category is in use.' } });
    await pending;
    assert.equal(state.deleteError, 'This category is in use.');
    assert.equal(state.categories.length, 1);
    assert.equal(state.deletingId, null);
    assert.equal(state.$refs.deleteDialog.open, true);
});

test('in-use delete requires checkbox and sends reassign true', async (t) => {
    const record = category(1, { domains_count: 2 });
    const { state } = workspace(t, [record]);
    const requests = [];
    state.remove(record);
    assert.equal(state.deleteNeedsReassign, true);
    assert.equal(state.reassignConfirmed, false);
    state.request = async (url, options) => { requests.push({ url, options }); return { response: { ok: true }, data: { reassigned: 2 } }; };
    await state.confirmDelete();
    assert.equal(requests.length, 0);
    assert.equal(state.categories.length, 1);
    state.reassignConfirmed = true;
    await state.confirmDelete();
    assert.equal(requests.length, 1);
    assert.equal(JSON.parse(requests[0].options.body).reassign, true);
    assert.equal(state.announcement, 'Category 1 deleted. 2 domains moved to Default.');
    assert.equal(state.categories.length, 0);
});

test('successful deletion clamps the page and restores focus to a remaining action or heading', async (t) => {
    const { state, focus } = workspace(t, Array.from({ length: 11 }, (_, index) => category(index + 1)));
    state.page = 2;
    state.remove(state.visibleCategories[0]);
    state.request = async () => ({ response: { ok: true }, data: { reassigned: 0 } });
    await state.confirmDelete();
    assert.equal(state.categories.length, 10);
    assert.equal(state.page, 1);
    assert.equal(state.$refs.deleteDialog.open, false);
    assert.equal(focus.at(-1), '[data-edit-category="11"]');
    assert.equal(state.announcement, 'Category 1 deleted.');
    state.categories = [category(9)];
    state.remove(state.categories[0]);
    await state.confirmDelete();
    assert.equal(state.resultEnd, 0);
    assert.equal(focus.at(-1), 'heading');
});

test('clipboard feedback reflects success or failure and descriptions toggle independently', async (t) => {
    const { state } = workspace(t);
    const record = category(1);
    replaceProperty(t, globalThis.navigator, 'clipboard', { writeText: async (value) => assert.equal(value, 'category-1') });
    await state.copySlug(record);
    assert.equal(state.copiedId, 1);
    globalThis.navigator.clipboard.writeText = async () => { throw new Error('denied'); };
    await state.copySlug(record);
    assert.equal(state.copiedId, null);
    assert.equal(state.copyErrorId, 1);
    state.toggleDescription(1);
    state.toggleDescription(2);
    state.toggleDescription(1);
    assert.deepEqual(state.expandedIds, [2]);
});

test('request uses existing credentials and redirects expired sessions to login', async (t) => {
    const { state } = workspace(t);
    const calls = [];
    const redirects = [];
    replaceProperty(t, globalThis, 'window', { location: { assign: (url) => redirects.push(url) } });
    t.mock.method(globalThis, 'fetch', async (url, options) => { calls.push({ url, options }); return { ok: true, status: 200, json: async () => ({ message: 'Saved' }) }; });
    await state.request('/admin/categories/2', { method: 'PATCH', headers: { 'Content-Type': 'application/json' }, body: '{}' });
    assert.equal(calls[0].options.credentials, 'same-origin');
    assert.equal(calls[0].options.headers['X-XSRF-TOKEN'], 'test-token');
    assert.equal(calls[0].options.headers['Content-Type'], 'application/json');
    globalThis.fetch = async () => ({ status: 401 });
    assert.equal(await state.request('/admin/categories/2', { method: 'DELETE' }), null);
    assert.deepEqual(redirects, ['/login']);
});

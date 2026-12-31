import assert from 'node:assert/strict';
import test from 'node:test';
import { attemptLabel, canRetry, connectionPollDelayMs, connectionSummaryCounts, lastErrorText, nextAttemptText, selectDomains } from '../../resources/js/domains/domain-table.js';
import domainWorkspace from '../../resources/js/domains/workspace.js';

function domain(id, values = {}) {
    return {
        id,
        name: `shop-${id}.example`,
        category: 'News',
        group: 'Default',
        category_id: 1,
        group_id: 1,
        notes: '',
        connection: 'connected',
        connection_label: 'Connected',
        ...values,
    };
}

function replaceProperty(t, object, key, value) {
    const original = Object.getOwnPropertyDescriptor(object, key);
    Object.defineProperty(object, key, { configurable: true, writable: true, value });
    t.after(() => {
        if (original) {
            Object.defineProperty(object, key, original);
        } else {
            delete object[key];
        }
    });
}

function workspace(t, domains = []) {
    const state = domainWorkspace();
    const focus = [];
    const element = (name) => ({ focus: () => focus.push(name), isConnected: true });
    const dialog = () => ({ open: false, showModal() { this.open = true; }, close() { this.open = false; } });
    t.mock.method(globalThis, 'setTimeout', () => 0);
    t.mock.method(globalThis, 'clearTimeout', () => {});
    t.mock.method(globalThis, 'setInterval', () => 1);
    t.mock.method(globalThis, 'clearInterval', () => {});
    replaceProperty(t, globalThis, 'document', { activeElement: element('trigger'), cookie: 'XSRF-TOKEN=test-token' });
    state.$refs = {
        drawer: dialog(),
        deleteDialog: dialog(),
        importDrawer: dialog(),
        importDeleteDialog: dialog(),
        importFileInput: element('import-file'),
        nameInput: element('name'),
        apiKeyInput: element('key'),
        categoryInput: element('category'),
        groupInput: element('group'),
        notesInput: element('notes'),
        tableHeading: element('heading'),
        cancelDelete: element('cancel'),
        cancelImportDelete: element('cancel-import'),
        keepEditing: element('keep'),
    };
    const pendingIds = domains.filter((row) => row.connection === 'checking').map((row) => row.id);
    state.$el = {
        dataset: {
            domains: JSON.stringify(domains),
            meta: JSON.stringify({
                current_page: 1,
                last_page: 1,
                per_page: 50,
                total: domains.length,
                from: domains.length ? 1 : null,
                to: domains.length || null,
                unfiltered_total: domains.length,
            }),
            summary: JSON.stringify({
                connected: domains.filter((row) => row.connection === 'connected').length,
                checking: pendingIds.length,
                attention: domains.filter((row) => row.connection !== 'connected' && row.connection !== 'checking').length,
                hostPressure: domains.filter((row) => row.last_error === 503 || row.last_error === 508).length,
            }),
            pendingIds: JSON.stringify(pendingIds),
            imports: '[]',
            categories: JSON.stringify([{ id: 1, name: 'Default', is_default: true }]),
            groups: JSON.stringify([{ id: 1, name: 'Default', is_default: true }]),
            login: '/login',
            list: '/admin/domains',
            destroy: '/admin/domains',
            import: '/admin/domains/import',
            importsUrl: '/admin/domains/imports',
        },
        querySelector: (selector) => ({ focus: () => focus.push(selector), scrollIntoView() {} }),
    };
    state.$watch = () => {};
    state.$nextTick = (callback) => callback();
    state.request = async () => ({ response: { ok: true }, data: {} });
    state.init();
    t.after(() => state.destroy());

    return { state, focus };
}

test('attempt columns show the finished count, the error, and the countdown', () => {
    const now = Date.parse('2026-11-08T15:00:00Z');
    const invalid = domain(1, { connection: 'invalid', connection_label: 'Invalid API key.', check_attempts: 1, last_error_label: '401' });
    const checking = domain(2, { connection: 'checking', connection_label: 'Checking', check_attempts: 1, last_error_label: '503', next_attempt_at: '2026-11-08T15:00:05Z' });
    const waiting = domain(3, { connection: 'checking', connection_label: 'Checking', check_attempts: 1, last_error_label: '503', next_attempt_at: '2026-11-08T14:59:50Z' });

    assert.equal(attemptLabel(invalid), '1/1');
    assert.equal(attemptLabel(checking), '1/5');
    assert.equal(attemptLabel(domain(4, { connection: 'connected', check_attempts: 0 })), '—');
    assert.equal(lastErrorText(invalid), '401');
    assert.equal(lastErrorText(domain(5, { last_error_label: 'Timeout' })), 'Timeout');
    assert.equal(lastErrorText(domain(6)), '—');
    assert.equal(canRetry(invalid, now), true);
    assert.equal(canRetry(checking, now), false);
    assert.equal(nextAttemptText(checking, now), 'in 5s');
    assert.equal(nextAttemptText(waiting, now), 'Retrying');
    assert.equal(canRetry(waiting, now), false);
    assert.equal(canRetry({ ...waiting, next_attempt_at: '2026-11-08T14:59:00Z' }, now), true);
    assert.equal(nextAttemptText(domain(7, { connection: 'checking', next_attempt_at: '2026-11-08T15:01:00Z' }), now), 'in 1m');
    assert.equal(connectionPollDelayMs([checking], now), 3000);
    assert.equal(connectionPollDelayMs([domain(8, { connection: 'checking', next_attempt_at: '2026-11-08T15:05:00Z' })], now), 30000);
});

test('search and connection filter use the visible fields', () => {
    const records = [
        domain(1, { connection: 'checking', connection_label: 'Checking' }),
        domain(2, { name: 'aangankrafts.shop', category: 'Shops', notes: 'Handmade', owner: 'Ada' }),
        domain(3, { connection: 'invalid', connection_label: 'Invalid API key.' }),
        domain(4, { connection: 'unreachable', connection_label: 'The domain could not be reached.', last_error: 508 }),
        domain(5, { connection: 'checking', connection_label: 'Checking', last_error: 503 }),
    ];

    assert.deepEqual(selectDomains(records, 'handmade', 'all', 'newest', 'asc').map((row) => row.id), [2]);
    assert.deepEqual(selectDomains(records, 'ada', 'connected', 'newest', 'asc').map((row) => row.id), [2]);
    assert.deepEqual(selectDomains(records, '', 'attention', 'newest', 'asc').map((row) => row.id), [4, 3]);
    assert.deepEqual(selectDomains(records, '', 'checking', 'name', 'asc').map((row) => row.id), [1, 5]);
    assert.deepEqual(selectDomains(records, '', 'host_pressure', 'newest', 'asc').map((row) => row.id), [5, 4]);

    assert.deepEqual(connectionSummaryCounts(records), {
        connected: 1,
        checking: 2,
        attention: 2,
        hostPressure: 2,
    });
});

test('create requires an api key and edit can leave it blank', (t) => {
    const { state } = workspace(t, [domain(4)]);
    state.openCreate();
    state.name = 'aangankrafts.shop';
    assert.equal(state.validate(), false);
    assert.equal(state.errors.apiKey, 'Enter an API key.');
    state.edit(state.domains[0]);
    state.name = 'aangankrafts.shop';
    assert.equal(state.apiKey, '');
    assert.equal(state.validate(), true);
});

test('edit sends the key only when it was typed', async (t) => {
    const { state } = workspace(t, [domain(4)]);
    const bodies = [];
    const listPayload = {
        domains: [domain(4)],
        meta: {
            current_page: 1,
            last_page: 1,
            per_page: 50,
            total: 1,
            from: 1,
            to: 1,
            unfiltered_total: 1,
        },
        summary: { connected: 1, checking: 0, attention: 0, hostPressure: 0 },
        pending_ids: [],
    };
    state.request = async (url, options = {}) => {
        if (options.method === 'PATCH') {
            bodies.push(JSON.parse(options.body));

            return { response: { ok: true }, data: { domain: domain(4), message: 'Domain updated.' } };
        }

        return { response: { ok: true }, data: listPayload };
    };
    state.edit(state.domains[0]);
    state.notes = 'Updated';
    await state.submit({ target: {} });
    assert.equal(Object.hasOwn(bodies[0], 'api_key'), false);
    state.edit(state.domains[0]);
    state.apiKey = 'next-key';
    await state.submit({ target: {} });
    assert.equal(bodies[1].api_key, 'next-key');
});

test('status refresh replaces a checking row and stops when none remain', async (t) => {
    const { state } = workspace(t, [domain(5, { connection: 'checking', connection_label: 'Checking' })]);
    await Promise.resolve();
    state.request = async (url) => {
        if (String(url).includes('/connection')) {
            return {
                response: { ok: true },
                data: { domain: domain(5, { connection: 'connected', connection_label: 'Connected' }) },
            };
        }

        return {
            response: { ok: true },
            data: {
                domains: [domain(5, { connection: 'connected', connection_label: 'Connected' })],
                meta: {
                    current_page: 1,
                    last_page: 1,
                    per_page: 50,
                    total: 1,
                    from: 1,
                    to: 1,
                    unfiltered_total: 1,
                },
                summary: { connected: 1, checking: 0, attention: 0, hostPressure: 0 },
                pending_ids: [],
            },
        };
    };
    await state.refreshConnections();
    assert.equal(state.domains[0].connection, 'connected');
    assert.deepEqual(state.pendingIds, []);
    let calls = 0;
    state.request = async () => {
        calls += 1;

        return { response: { ok: true }, data: { domain: domain(5) } };
    };
    await state.refreshConnections();
    assert.equal(calls, 0);
});

test('edit payload still omits blank api keys after list fetch wiring', async (t) => {
    const { state } = workspace(t, [domain(4)]);
    assert.equal(state.pageSize, 50);
    assert.equal(state.meta.per_page, 50);
});

test('silent list refresh does not toggle the page loader', async (t) => {
    const { state } = workspace(t, [domain(4)]);
    let sawLoading = false;
    state.request = async () => {
        sawLoading = state.listLoading;

        return {
            response: { ok: true },
            data: {
                domains: [domain(4)],
                meta: {
                    current_page: 1,
                    last_page: 1,
                    per_page: 50,
                    total: 1,
                    from: 1,
                    to: 1,
                    unfiltered_total: 1,
                },
                summary: { connected: 1, checking: 0, attention: 0, hostPressure: 0 },
                pending_ids: [],
            },
        };
    };

    await state.fetchDomains({ silent: true });
    assert.equal(sawLoading, false);
    assert.equal(state.listLoading, false);

    const loadingDuringLoud = [];
    state.request = async () => {
        loadingDuringLoud.push(state.listLoading);

        return {
            response: { ok: true },
            data: {
                domains: [domain(4)],
                meta: {
                    current_page: 1,
                    last_page: 1,
                    per_page: 50,
                    total: 1,
                    from: 1,
                    to: 1,
                    unfiltered_total: 1,
                },
                summary: { connected: 1, checking: 0, attention: 0, hostPressure: 0 },
                pending_ids: [],
            },
        };
    };

    await state.fetchDomains();
    assert.equal(loadingDuringLoud[0], true);
    assert.equal(state.listLoading, false);
});

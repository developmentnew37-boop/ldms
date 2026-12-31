import assert from 'node:assert/strict';
import test from 'node:test';
import { comparison, filterBatches, getDashboardData } from '../../resources/js/dashboard/dashboard-data.js';
import dashboardOverview from '../../resources/js/dashboard/overview.js';

function batch(id, date, values = {}) {
    return {
        id,
        name: 'Editorial outreach',
        subtitle: '',
        date,
        updatedAt: `${date}T12:00:00Z`,
        status: 'Completed',
        domains: 1,
        links: 100,
        total: 100,
        successful: 80,
        failed: 10,
        pending: 10,
        ...values,
    };
}

function fixtureBatches(endDate, days) {
    return Array.from({ length: days }, (_, index) => {
        const date = new Date(`${endDate}T12:00:00Z`);
        date.setUTCDate(date.getUTCDate() - index);

        return batch(`B-${String(days - index).padStart(3, '0')}`, date.toISOString().slice(0, 10), {
            updatedAt: date.toISOString(),
            total: 100,
            successful: 90,
            failed: 5,
            pending: 5,
        });
    });
}

test('report uses inclusive current dates and an exclusive previous period', () => {
    const report = getDashboardData([
        batch('old', '2026-10-25'),
        batch('previous-start', '2026-10-26'),
        batch('previous-end', '2026-11-01'),
        batch('start', '2026-11-02'),
        batch('end', '2026-11-08'),
        batch('future', '2026-11-09'),
    ], 7, '2026-11-08');

    assert.deepEqual(report.batches.map((item) => item.id), ['start', 'end']);
    assert.equal(report.totals.total, 200);
    assert.equal(report.daily.length, 7);
    assert.equal(report.daily[0].successful, 80);
    assert.equal(report.daily[1].total, 0);
    assert.equal(report.metrics[0].text, '0.0%');
    assert.equal(report.rangeLabel, 'Nov 2 – Nov 8, 2026');
});

test('success rate excludes pending deliveries and comparisons use percentage points', () => {
    const report = getDashboardData([batch('one', '2026-11-08')], 7, '2026-11-08');

    assert.equal(report.metrics[3].value, '88.9%');
    assert.equal(report.outcomes[2].percentage, '10.0');
    assert.deepEqual(comparison(95, 90, true), { text: '+5.0 pts', direction: 1 });
    assert.deepEqual(comparison(80, 100), { text: '-20.0%', direction: -1 });
    assert.deepEqual(comparison(80, 0), { text: 'No prior comparison', direction: 0 });
});

test('empty and pending-only periods do not show invalid percentages', () => {
    const empty = getDashboardData([], 30, '2026-11-08');
    const pending = getDashboardData([batch('queued', '2026-11-08', { successful: 0, failed: 0, pending: 100 })], 7, '2026-11-08');

    assert.equal(empty.metrics[0].value, '0');
    assert.equal(empty.metrics[3].value, '—');
    assert.equal(pending.metrics[3].value, '—');
    assert.equal(empty.outcomes[0].percentage, '0.0');
    assert.deepEqual(empty.activity, []);
});

test('search, status, and sorting compose without changing source records', () => {
    const records = [
        batch('BT-1', '2026-11-06'),
        batch('BT-2', '2026-11-08', { status: 'Failed', subtitle: 'Ada' }),
        batch('BT-3', '2026-11-07'),
    ];

    assert.deepEqual(filterBatches(records, ' EDITORIAL ', 'Completed', 'desc').map((item) => item.id), ['BT-3', 'BT-1']);
    assert.deepEqual(filterBatches(records, 'bt-2', 'All statuses', 'asc').map((item) => item.id), ['BT-2']);
    assert.deepEqual(filterBatches(records, 'ada', 'All statuses', 'asc').map((item) => item.id), ['BT-2']);
    assert.deepEqual(filterBatches(records, 'missing', 'All statuses', 'asc'), []);
    assert.deepEqual(records.map((item) => item.id), ['BT-1', 'BT-2', 'BT-3']);
});

test('fixture cards, daily chart, and outcome breakdown agree for every reporting period', () => {
    const endDate = '2026-11-08';

    for (const days of [7, 30, 90]) {
        const report = getDashboardData(fixtureBatches(endDate, days), days, endDate);

        assert.equal(report.batches.length, days);
        assert.equal(report.outcomes.reduce((sum, item) => sum + item.value, 0), report.totals.total);
        assert.equal(report.daily.reduce((sum, item) => sum + item.successful, 0), report.totals.successful);
        assert.equal(report.daily.reduce((sum, item) => sum + item.failed, 0), report.totals.failed);
        assert.equal(report.activity.length, Math.min(5, days));
        assert.ok(report.totals.rate >= 0 && report.totals.rate <= 100);
    }
});

test('activity titles cover distribution and deletion statuses', () => {
    const report = getDashboardData([
        batch('1', '2026-11-08', { status: 'Completed with failures', updatedAt: '2026-11-08T18:00:00Z' }),
        batch('2', '2026-11-08', { status: 'Remote wipe failed', updatedAt: '2026-11-08T17:00:00Z' }),
        batch('3', '2026-11-08', { status: 'Removing domains', updatedAt: '2026-11-08T16:00:00Z' }),
    ], 7, '2026-11-08');

    assert.equal(report.activity[0].title, 'Distribution completed with failures');
    assert.equal(report.activity[1].title, 'Remote wipe needs attention');
    assert.equal(report.activity[2].title, 'Domain removal in progress');
});

test('overview resets pagination on filters and period changes, and exposes empty results', () => {
    const watchers = {};
    const fixtures = fixtureBatches('2026-11-08', 30);
    const overview = dashboardOverview();
    overview.$el = {
        dataset: {
            batches: JSON.stringify(fixtures),
            endDate: '2026-11-08',
            batchesUrl: '',
            batchesIndexUrl: '/admin/batches',
        },
    };
    overview.$watch = (name, callback) => { watchers[name] = callback; };
    overview.$nextTick = () => {};
    overview.init();

    assert.equal(overview.visibleBatches.length, 5);
    assert.equal(overview.pageCount, 6);
    overview.page = 2;
    assert.equal(overview.paginationLabel, '6–10 of 30 batches');
    assert.equal(overview.visibleBatches[0].id, 'B-025');

    overview.search = 'missing';
    watchers.search();
    assert.equal(overview.page, 1);
    assert.equal(overview.paginationLabel, 'No matching batches');
    assert.equal(overview.pageCount, 1);
    assert.deepEqual(overview.visibleBatches, []);

    overview.resetFilters();
    overview.days = 7;
    watchers.days();
    assert.equal(overview.report.daily.length, 7);
    assert.equal(overview.pageCount, 2);
    assert.equal(overview.progress({ total: 100, successful: 60, failed: 10 }), 70);
    assert.equal(overview.progress({ total: 0, successful: 0, failed: 0 }), 0);
    assert.equal(overview.batchMeta({ id: '9', subtitle: 'Ada' }), '9 · Ada');
    assert.equal(overview.batchMeta({ id: '9', subtitle: '' }), '9');
    assert.notEqual(overview.chartData().daily, overview.report.daily);
    overview.destroy();
});

const numberFormatter = new Intl.NumberFormat('en-US');
const dateFormatter = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });

export function formatNumber(value) {
    return numberFormatter.format(value);
}

export function formatDate(value) {
    return dateFormatter.format(new Date(`${value.slice(0, 10)}T12:00:00Z`));
}

function shiftDate(date, days) {
    const value = new Date(`${date}T12:00:00Z`);
    value.setUTCDate(value.getUTCDate() + days);

    return value.toISOString().slice(0, 10);
}

function summarize(batches) {
    const totals = batches.reduce((sum, batch) => ({
        total: sum.total + batch.total,
        successful: sum.successful + batch.successful,
        failed: sum.failed + batch.failed,
        pending: sum.pending + batch.pending,
    }), { total: 0, successful: 0, failed: 0, pending: 0 });
    const completed = totals.successful + totals.failed;

    return { ...totals, rate: completed === 0 ? null : totals.successful / completed * 100 };
}

export function comparison(current, previous, percentagePoints = false) {
    if (current === null || previous === null || (!percentagePoints && previous === 0)) {
        return { text: 'No prior comparison', direction: 0 };
    }

    const difference = percentagePoints ? current - previous : (current - previous) / previous * 100;
    const rounded = Number(difference.toFixed(1));

    return {
        text: `${rounded > 0 ? '+' : ''}${rounded.toFixed(1)}${percentagePoints ? ' pts' : '%'}`,
        direction: Math.sign(rounded),
    };
}

const activityTitles = {
    Processing: 'Distribution started',
    Paused: 'Distribution paused',
    Queued: 'Batch added to queue',
    Failed: 'Batch needs attention',
    Completed: 'Distribution completed',
    'Completed with failures': 'Distribution completed with failures',
    'Removing domains': 'Domain removal in progress',
    'Domain removal failed': 'Domain removal needs attention',
    'Remote wipe': 'Remote wipe in progress',
    'Remote wipe failed': 'Remote wipe needs attention',
    'Removing links': 'Link removal in progress',
    'Link removal failed': 'Link removal needs attention',
};

export function getDashboardData(records, days, endDate) {
    const startDate = shiftDate(endDate, 1 - days);
    const previousStart = shiftDate(startDate, -days);
    const batches = records.filter((batch) => batch.date >= startDate && batch.date <= endDate);
    const previous = summarize(records.filter((batch) => batch.date >= previousStart && batch.date < startDate));
    const totals = summarize(batches);
    const daily = Array.from({ length: days }, (_, index) => {
        const date = shiftDate(startDate, index);

        return { date, label: formatDate(date), ...summarize(batches.filter((batch) => batch.date === date)) };
    });
    const metrics = [
        { key: 'total', value: formatNumber(totals.total), ...comparison(totals.total, previous.total) },
        { key: 'successful', value: formatNumber(totals.successful), ...comparison(totals.successful, previous.successful) },
        { key: 'failed', value: formatNumber(totals.failed), ...comparison(totals.failed, previous.failed) },
        { key: 'rate', value: totals.rate === null ? '—' : `${totals.rate.toFixed(1)}%`, ...comparison(totals.rate, previous.rate, true) },
    ];
    const outcomes = [
        { name: 'successful', label: 'Successful', value: totals.successful, fill: 'var(--chart-success)' },
        { name: 'pending', label: 'Pending', value: totals.pending, fill: 'var(--chart-pending)' },
        { name: 'failed', label: 'Failed', value: totals.failed, fill: 'var(--chart-failed)' },
    ].map((outcome) => ({ ...outcome, percentage: totals.total === 0 ? '0.0' : (outcome.value / totals.total * 100).toFixed(1) }));

    return {
        batches, daily, totals, metrics, outcomes,
        rangeLabel: `${formatDate(startDate)} – ${formatDate(endDate)}, ${endDate.slice(0, 4)}`,
        activity: [...batches].sort((a, b) => b.updatedAt.localeCompare(a.updatedAt)).slice(0, 5).map((batch) => ({
            id: batch.id,
            name: batch.name,
            date: formatDate(batch.date),
            status: batch.status,
            title: activityTitles[batch.status] ?? 'Batch updated',
        })),
    };
}

export function filterBatches(batches, search, status, sortDirection) {
    const query = search.trim().toLowerCase();

    return batches.filter((batch) => (status === 'All statuses' || batch.status === status)
        && `${batch.name} ${batch.id} ${batch.subtitle ?? ''}`.toLowerCase().includes(query))
        .sort((a, b) => sortDirection === 'asc' ? a.updatedAt.localeCompare(b.updatedAt) : b.updatedAt.localeCompare(a.updatedAt));
}

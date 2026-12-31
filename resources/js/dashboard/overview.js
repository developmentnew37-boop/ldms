import { filterBatches, formatDate, formatNumber, getDashboardData } from './dashboard-data.js';

function emptyReport(endDate) {
    return getDashboardData([], 30, endDate || '1970-01-01');
}

export default function dashboardOverview() {
    let charts = null;
    let destroyed = false;
    let pollTimer = null;

    return {
        days: 30,
        search: '',
        status: 'All statuses',
        sortDirection: 'desc',
        page: 1,
        pageSize: 5,
        chartError: false,
        chartsLoading: true,
        batches: [],
        endDate: '1970-01-01',
        batchesUrl: '',
        batchesIndexUrl: '/admin/batches',
        report: emptyReport('1970-01-01'),

        init() {
            this.readEmbeddedPayload();
            this.report = getDashboardData(this.batches, Number(this.days), this.endDate);

            this.$watch('days', () => {
                this.recompute();
                this.page = 1;
                charts?.update(this.chartData());
            });
            ['search', 'status', 'sortDirection'].forEach((key) => this.$watch(key, () => { this.page = 1; }));
            this.$nextTick(() => this.loadCharts());
            this.startPolling();
        },

        readEmbeddedPayload() {
            const root = this.$el;
            const rawBatches = root?.dataset?.batches ?? '[]';
            const rawEndDate = root?.dataset?.endDate ?? '';

            try {
                this.batches = JSON.parse(rawBatches);
            } catch {
                this.batches = [];
            }

            if (! Array.isArray(this.batches)) {
                this.batches = [];
            }

            this.endDate = rawEndDate || new Date().toISOString().slice(0, 10);
            this.batchesUrl = root?.dataset?.batchesUrl ?? '';
            this.batchesIndexUrl = root?.dataset?.batchesIndexUrl ?? '/admin/batches';
        },

        recompute() {
            this.report = getDashboardData(this.batches, Number(this.days), this.endDate);
        },

        startPolling() {
            if (! this.batchesUrl || pollTimer !== null) {
                return;
            }

            pollTimer = window.setInterval(() => {
                if (destroyed || document.visibilityState !== 'visible') {
                    return;
                }

                this.refreshBatches();
            }, 60_000);
        },

        async refreshBatches() {
            if (! this.batchesUrl) {
                return;
            }

            try {
                const response = await fetch(this.batchesUrl, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });

                if (! response.ok) {
                    return;
                }

                const payload = await response.json();

                if (destroyed || ! payload || ! Array.isArray(payload.batches)) {
                    return;
                }

                this.batches = payload.batches;
                if (typeof payload.endDate === 'string' && payload.endDate !== '') {
                    this.endDate = payload.endDate;
                }

                this.recompute();
                charts?.update(this.chartData());
            } catch {
                // Keep the last successful payload when refresh fails.
            }
        },

        async loadCharts() {
            try {
                const { mountCharts } = await import('./charts/mount-charts.jsx');

                if (destroyed) {
                    return;
                }

                charts = mountCharts(this.$refs.trendChart.firstElementChild, this.$refs.outcomesChart.firstElementChild, this.chartData(), () => {
                    if (! destroyed) {
                        this.chartError = true;
                    }
                });
                this.chartsLoading = false;
            } catch (error) {
                if (! destroyed) {
                    this.chartError = true;
                    this.chartsLoading = false;
                }
            }
        },

        chartData() {
            return JSON.parse(JSON.stringify({ daily: this.report.daily, outcomes: this.report.outcomes, total: this.report.totals.total }));
        },

        destroy() {
            destroyed = true;
            if (pollTimer !== null) {
                window.clearInterval(pollTimer);
                pollTimer = null;
            }
            charts?.destroy();
            charts = null;
        },

        get filteredBatches() {
            return filterBatches(this.report.batches, this.search, this.status, this.sortDirection);
        },

        get pageCount() {
            return Math.max(1, Math.ceil(this.filteredBatches.length / this.pageSize));
        },

        get visibleBatches() {
            return this.filteredBatches.slice((this.page - 1) * this.pageSize, this.page * this.pageSize);
        },

        get paginationLabel() {
            const count = this.filteredBatches.length;

            return count === 0 ? 'No matching batches' : `${(this.page - 1) * this.pageSize + 1}–${Math.min(this.page * this.pageSize, count)} of ${count} batches`;
        },

        get hasWorkspaceBatches() {
            return this.batches.length > 0;
        },

        metric(key) {
            return this.report.metrics.find((metric) => metric.key === key);
        },

        progress(batch) {
            return batch.total === 0 ? 0 : Math.round((batch.successful + batch.failed) / batch.total * 100);
        },

        batchMeta(batch) {
            return batch.subtitle ? `${batch.id} · ${batch.subtitle}` : batch.id;
        },

        resetFilters() {
            this.search = '';
            this.status = 'All statuses';
            this.page = 1;
        },

        formatNumber,
        formatDate,
    };
}

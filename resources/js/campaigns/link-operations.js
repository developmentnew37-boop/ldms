import createLiveResync, {
    fetchLiveState,
    filterFreshItems,
    itemIsActive,
    liveStateUrl,
} from '../live-resync.js';

function statusSlug(status) {
    return String(status || '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

export default function campaignLinkOperations(config = {}) {
    const initialMeta = config.meta || {
        current_page: 1,
        last_page: 1,
        per_page: 50,
        total: 0,
        from: null,
        to: null,
        status: 'all',
        prev_page_url: null,
        next_page_url: null,
    };

    return {
        campaignId: Number(config.campaignId) > 0 ? Number(config.campaignId) : null,
        wave: config.wave ?? null,
        rows: Array.isArray(config.rows) ? config.rows : [],
        meta: initialMeta,
        statusFilter: typeof initialMeta.status === 'string' ? initialMeta.status : 'all',
        perPage: [25, 50, 100].includes(Number(initialMeta.per_page))
            ? Number(initialMeta.per_page)
            : 50,
        rowsUrl: config.rowsUrl || '',
        analysisUrl: config.analysisUrl || '',
        cancelRemoteDeleteUrl: config.cancelRemoteDeleteUrl || '',
        forceAbandonUrlTemplate: config.forceAbandonUrlTemplate || '',
        summary: config.summary ?? null,
        deletionStatus: config.deletionStatus ?? null,
        hasActiveLinkRemoval: Boolean(config.hasActiveLinkRemoval),
        hasActiveLinkUpdate: Boolean(config.hasActiveLinkUpdate),
        loading: false,
        error: '',
        _abort: null,
        _requestId: 0,
        authUserId: Number(config.authUserId) > 0 ? Number(config.authUserId) : null,
        listenAsAdmin: Boolean(config.listenAsAdmin),
        campaignChannel: null,
        wsLive: false,
        liveStateUrl: config.liveStateUrl || '/admin/campaigns/live-state',
        liveResync: null,

        init() {
            this.subscribeCampaignRemoteDelete();
            this.startLiveResync();
        },

        destroy() {
            this.liveResync?.destroy();
            this.liveResync = null;
            this.leaveCampaignRemoteDelete();
            this._abort?.abort();
        },

        startLiveResync() {
            this.liveResync = createLiveResync({
                watchedId: this.campaignId,
                isActive: () => itemIsActive({ deletion_status: this.deletionStatus, has_active_link_removal: this.hasActiveLinkRemoval, has_active_link_update: this.hasActiveLinkUpdate }),
                resync: (context) => this.resyncLiveState(context),
            });
            this.liveResync.watch(this.campaignChannel);
        },

        visibleDomainIds() {
            const ids = [];
            const seen = new Set();

            for (const row of Array.isArray(this.rows) ? this.rows : []) {
                const id = Number(row?.domain_id);

                if (!Number.isInteger(id) || id <= 0 || seen.has(id)) {
                    continue;
                }

                seen.add(id);
                ids.push(id);
            }

            return ids.slice(0, 100);
        },

        async resyncLiveState({ isStale } = {}) {
            if (!this.campaignId || !this.liveStateUrl) {
                return;
            }

            const data = await fetchLiveState(liveStateUrl(
                this.liveStateUrl,
                [this.campaignId],
                this.visibleDomainIds(),
            ));

            if (!data) {
                return;
            }

            this.applyCampaignRemoteDeleteUpdates(filterFreshItems(data.remote_delete, isStale));
        },

        waveTitle() {
            if (this.wave === 'update') {
                return 'Updating link URLs';
            }

            if (this.wave === 'removal') {
                return 'Removing links';
            }

            return 'Link operations';
        },

        statusLabel(status) {
            const value = String(status || '');

            if (value === 'pending') {
                return 'Pending';
            }

            if (value === 'running') {
                return 'Running';
            }

            if (value === 'succeeded') {
                return 'Succeeded';
            }

            if (value === 'failed') {
                return 'Failed';
            }

            return value || '—';
        },

        statusSlug,

        formatTime(iso) {
            if (!iso) {
                return '—';
            }

            const date = new Date(iso);

            if (Number.isNaN(date.getTime())) {
                return '—';
            }

            return date.toLocaleString();
        },

        nextAttemptLabel(row) {
            const raw = row?.next_attempt_at;

            if (!raw) {
                return '—';
            }

            const at = new Date(raw);
            const ms = at.getTime() - Date.now();

            if (Number.isNaN(at.getTime())) {
                return '—';
            }

            if (ms <= 0) {
                return 'Due';
            }

            const seconds = Math.max(1, Math.ceil(ms / 1000));

            if (seconds >= 60) {
                const minutes = Math.ceil(seconds / 60);

                return `in ${minutes} ${minutes === 1 ? 'minute' : 'minutes'}`;
            }

            return `in ${seconds} ${seconds === 1 ? 'second' : 'seconds'}`;
        },

        abandonUrl(domainId) {
            if (!this.forceAbandonUrlTemplate) {
                return '';
            }

            return this.forceAbandonUrlTemplate.replace('__DOMAIN__', String(domainId));
        },

        showAbandonForRow(row) {
            if (!row?.can_force_abandon) {
                return false;
            }

            const domainId = Number(row.domain_id);
            const first = this.rows.find(
                (candidate) => Number(candidate.domain_id) === domainId && Boolean(candidate.can_force_abandon),
            );

            return first !== undefined && Number(first.id) === Number(row.id);
        },

        rowsApiUrl(page = 1) {
            if (!this.rowsUrl) {
                return '';
            }

            const url = new URL(this.rowsUrl, window.location.origin);
            url.searchParams.set('page', String(page));
            url.searchParams.set('status', this.statusFilter || 'all');
            url.searchParams.set('per_page', String(this.perPage || 50));

            return url.toString();
        },

        applyFilters() {
            this.loadRowsPage(this.rowsApiUrl(1));
        },

        onPerPageChange() {
            const allowed = [25, 50, 100];
            const value = Number(this.perPage);
            this.perPage = allowed.includes(value) ? value : 50;
            this.loadRowsPage(this.rowsApiUrl(1));
        },

        loadPrevPage() {
            if (this.meta.current_page <= 1) {
                return;
            }

            this.loadRowsPage(this.rowsApiUrl(this.meta.current_page - 1));
        },

        loadNextPage() {
            if (this.meta.current_page >= this.meta.last_page) {
                return;
            }

            this.loadRowsPage(this.rowsApiUrl(this.meta.current_page + 1));
        },

        async loadRowsPage(url) {
            if (!url) {
                return;
            }

            this._abort?.abort();
            this._abort = new AbortController();
            const requestId = ++this._requestId;
            this.loading = true;
            this.error = '';

            try {
                const response = await fetch(url, {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    signal: this._abort.signal,
                });

                const data = await response.json().catch(() => null);

                if (requestId !== this._requestId) {
                    return;
                }

                if (!response.ok || !data) {
                    this.error = 'Could not load site details.';
                    this.loading = false;

                    return;
                }

                this.wave = data.wave ?? null;
                this.rows = Array.isArray(data.rows) ? data.rows : [];
                this.summary = data.summary ?? null;
                this.deletionStatus = data.deletion_status ?? null;
                this.hasActiveLinkRemoval = Boolean(data.has_active_link_removal);
                this.hasActiveLinkUpdate = Boolean(data.has_active_link_update);
                this.meta = {
                    ...this.meta,
                    ...(data.meta || {}),
                };
                this.statusFilter = typeof this.meta.status === 'string' ? this.meta.status : this.statusFilter;
                this.perPage = [25, 50, 100].includes(Number(this.meta.per_page))
                    ? Number(this.meta.per_page)
                    : this.perPage;
                this.loading = false;

                const nextUrl = new URL(window.location.href);
                nextUrl.searchParams.set('status', this.statusFilter || 'all');
                nextUrl.searchParams.set('per_page', String(this.perPage || 50));
                nextUrl.searchParams.set('page', String(this.meta.current_page || 1));
                window.history.replaceState({}, '', nextUrl.toString());
            } catch (error) {
                if (error?.name === 'AbortError' || requestId !== this._requestId) {
                    return;
                }

                this.error = 'Could not load site details.';
                this.loading = false;
            }
        },

        subscribeCampaignRemoteDelete() {
            if (this.campaignChannel !== null || !this.campaignId) {
                return;
            }

            if (!window.Echo) {
                this.wsLive = false;

                return;
            }

            const channelName = this.listenAsAdmin
                ? 'admin.campaigns'
                : (this.authUserId ? `user.${this.authUserId}.campaigns` : null);

            if (!channelName) {
                this.wsLive = false;

                return;
            }

            this.campaignChannel = window.Echo.private(channelName)
                .listen('.CampaignRemoteDeleteUpdated', (payload) => {
                    const updates = payload?.campaigns || [];
                    this.applyCampaignRemoteDeleteUpdates(updates);
                    this.liveResync?.noteEvent(updates);
                });
            this.wsLive = true;
            this.liveResync?.watch(this.campaignChannel);
        },

        leaveCampaignRemoteDelete() {
            if (!window.Echo || this.campaignChannel === null) {
                return;
            }

            const channelName = this.listenAsAdmin
                ? 'admin.campaigns'
                : (this.authUserId ? `user.${this.authUserId}.campaigns` : null);

            if (channelName) {
                window.Echo.leave(channelName);
            }

            this.campaignChannel = null;
            this.wsLive = false;
        },

        applyCampaignRemoteDeleteUpdates(updates) {
            if (!Array.isArray(updates) || updates.length === 0 || !this.campaignId) {
                return;
            }

            for (const update of updates) {
                if (Number(update?.id) !== this.campaignId) {
                    continue;
                }

                if (update.removed === true) {
                    window.location.href = this.analysisUrl || '/admin/campaigns';

                    return;
                }

                if (Object.prototype.hasOwnProperty.call(update, 'link_removal')) {
                    if (this.wave === 'removal' || this.wave === null) {
                        this.summary = update.link_removal ?? null;
                    }
                }

                if (Object.prototype.hasOwnProperty.call(update, 'link_update')) {
                    if (this.wave === 'update' || this.wave === null) {
                        this.summary = update.link_update ?? null;
                    }
                }

                if (Object.prototype.hasOwnProperty.call(update, 'has_active_link_removal')) {
                    this.hasActiveLinkRemoval = Boolean(update.has_active_link_removal);
                }

                if (Object.prototype.hasOwnProperty.call(update, 'has_active_link_update')) {
                    this.hasActiveLinkUpdate = Boolean(update.has_active_link_update);
                }

                if (Object.prototype.hasOwnProperty.call(update, 'deletion_status')) {
                    this.deletionStatus = update.deletion_status ?? null;
                }

                this.loadRowsPage(this.rowsApiUrl(this.meta.current_page || 1));
            }
        },

        async cancelWave() {
            if (!this.cancelRemoteDeleteUrl) {
                return;
            }

            const confirmMessage = this.wave === 'update'
                ? 'Cancel link URL update? Remotes already updated are not rolled back.'
                : 'Cancel link removal? Already-wiped remote sites are not restored.';

            if (!window.confirm(confirmMessage)) {
                return;
            }

            const token = decodeURIComponent(
                document.cookie.split('; ').find((row) => row.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '',
            );

            try {
                const response = await fetch(this.cancelRemoteDeleteUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-XSRF-TOKEN': token,
                    },
                    body: '{}',
                });

                if (!response.ok) {
                    window.alert('Could not cancel this operation.');

                    return;
                }

                window.location.href = this.analysisUrl || '/admin/campaigns';
            } catch {
                window.alert('Could not cancel this operation.');
            }
        },
    };
}

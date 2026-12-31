import createLiveResync, {
    createTrailingThrottle,
    fetchLiveState,
    filterFreshItems,
    itemIsActive,
    liveStateUrl,
    mergeRenderedRows,
} from '../live-resync.js';

const REMOTE_WIPE_STATUSES = new Set(['Links deleted', 'Deleting links', 'Delete failed']);

function remoteDeleteStatusLabel(status) {
    if (status === 'succeeded') {
        return 'Links deleted';
    }

    if (status === 'pending' || status === 'running') {
        return 'Deleting links';
    }

    if (status === 'failed') {
        return 'Delete failed';
    }

    return null;
}

function statusSlug(status) {
    return String(status || '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

function mergeRemoteDelete(current, incoming) {
    if (!incoming || typeof incoming !== 'object') {
        return null;
    }

    const partial = incoming.domains_partial === true;
    const next = {
        ...(current && typeof current === 'object' ? current : {}),
        ...incoming,
    };

    if (partial) {
        const previousDomains = Array.isArray(current?.domains) ? current.domains : [];
        const deltas = Array.isArray(incoming.domains) ? incoming.domains : [];
        const byId = new Map(
            previousDomains
                .map((domain) => [Number(domain?.id), domain])
                .filter(([id]) => Number.isInteger(id) && id > 0),
        );

        for (const domain of deltas) {
            const id = Number(domain?.id);

            if (!Number.isInteger(id) || id <= 0) {
                continue;
            }

            byId.set(id, {
                ...(byId.get(id) || {}),
                ...domain,
            });
        }

        next.domains = [...byId.values()];
    } else if (!Array.isArray(incoming.domains)) {
        next.domains = Array.isArray(current?.domains) ? current.domains : [];
    }

    return next;
}

function remoteDeleteCountersChanged(previous, next) {
    return Number(previous?.deleted_sum || 0) !== Number(next?.deleted_sum || 0)
        || Number(previous?.domains_done || 0) !== Number(next?.domains_done || 0);
}

export default function campaignAnalysis(config = {}) {
    let remoteDeletePulseTimer = null;

    const initialMeta = config.meta || {
        current_page: 1,
        last_page: 1,
        per_page: 25,
        total: 0,
        from: null,
        to: null,
        q: '',
        prev_page_url: null,
        next_page_url: null,
    };

    const pageDomainIds = Array.isArray(config.pageDomainIds)
        ? config.pageDomainIds.map((id) => Number(id)).filter((id) => Number.isInteger(id) && id > 0)
        : [];

    return {
        tab: config.tab === 'links' ? 'links' : 'domains',
        campaignId: Number(config.campaignId) > 0 ? Number(config.campaignId) : null,
        campaignStatus: typeof config.campaignStatus === 'string' ? config.campaignStatus : '',
        deletionStatus: config.deletionStatus ?? null,
        links: Array.isArray(config.links) ? config.links : [],
        meta: initialMeta,
        linksQ: typeof initialMeta.q === 'string' ? initialMeta.q : '',
        linksPerPage: [10, 25, 50].includes(Number(initialMeta.per_page))
            ? Number(initialMeta.per_page)
            : 25,
        linksUrl: config.linksUrl || '',
        domainsUrl: config.domainsUrl || '',
        liveStateUrl: config.liveStateUrl || '/admin/campaigns/live-state',
        domainFilters: {
            q: typeof config.domainFilters?.q === 'string' ? config.domainFilters.q : '',
            status: typeof config.domainFilters?.status === 'string' ? config.domainFilters.status : 'all',
            per_page: [10, 25, 50].includes(Number(config.domainFilters?.per_page))
                ? Number(config.domainFilters.per_page)
                : 25,
            page: Number(config.domainFilters?.page) > 0 ? Number(config.domainFilters.page) : 1,
        },
        deliveryTotal: Number(config.deliveryTotal) >= 0 ? Number(config.deliveryTotal) : 0,
        successCount: Number(config.successCount) >= 0 ? Number(config.successCount) : 0,
        remainingCount: Number(config.remainingCount) >= 0 ? Number(config.remainingCount) : 0,
        failedCount: Number(config.failedCount) >= 0 ? Number(config.failedCount) : 0,
        retryableFailedDomains: Number(config.retryableFailedDomains) >= 0
            ? Number(config.retryableFailedDomains)
            : 0,
        indexUrl: config.indexUrl || '/admin/campaigns',
        pauseUrl: config.pauseUrl || '',
        resumeUrl: config.resumeUrl || '',
        loading: false,
        error: '',
        _abort: null,
        _requestId: 0,
        _domainsAbort: null,
        _domainsRequestId: 0,
        canPause: Boolean(config.canPause),
        canResume: Boolean(config.canResume),
        isPaused: Boolean(config.isPaused),
        pauseBusy: false,
        canRemoveDomains: Boolean(config.canRemoveDomains),
        canRemoveLinks: Boolean(config.canRemoveLinks),
        canUpdateLinks: Boolean(config.canUpdateLinks),
        domainRemovalMode: 'wipe',
        cancelRemoteDeleteUrl: config.cancelRemoteDeleteUrl || '',
        hasActiveRemoteDelete: Boolean(config.hasActiveRemoteDelete),
        hasActiveDomainRemoval: Boolean(config.hasActiveDomainRemoval),
        hasActiveLinkRemoval: Boolean(config.hasActiveLinkRemoval),
        hasActiveLinkUpdate: Boolean(config.hasActiveLinkUpdate),
        hasActiveDeletionWork: Boolean(config.hasActiveDeletionWork),
        remoteDelete: config.remoteDelete ?? null,
        deletionProgress: config.deletionProgress ?? null,
        remoteDeletePulse: false,
        linkRemoval: config.linkRemoval ?? null,
        linkUpdate: config.linkUpdate ?? null,
        updatingLinkId: null,
        updatingUrlCurrent: '',
        updatingUrlKeyword: '',
        updatingUrlDraft: '',
        updateLinkError: '',
        domains: Array.isArray(config.domains) ? config.domains : [],
        totalDomainsInCampaign: Number(config.totalDomainsInCampaign) > 0
            ? Number(config.totalDomainsInCampaign)
            : 0,
        totalLinksInCampaign: Number(config.totalLinksInCampaign) > 0
            ? Number(config.totalLinksInCampaign)
            : 0,
        pageDomainIds,
        selectedDomainIds: [],
        removingDomainId: null,
        selectedLinkIds: [],
        removingLinkId: null,
        authUserId: Number(config.authUserId) > 0 ? Number(config.authUserId) : null,
        listenAsAdmin: Boolean(config.listenAsAdmin),
        campaignChannel: null,
        wsLive: false,
        liveResync: null,
        scheduleDomainsRefresh: null,

        init() {
            this.scheduleDomainsRefresh = createTrailingThrottle(() => {
                this.loadDomainsPage();
            }, 5000);
            this.subscribeCampaignRemoteDelete();
            this.startLiveResync();
        },

        destroy() {
            if (remoteDeletePulseTimer) {
                window.clearTimeout(remoteDeletePulseTimer);
                remoteDeletePulseTimer = null;
            }

            this.scheduleDomainsRefresh?.cancel?.();
            this.liveResync?.destroy();
            this.liveResync = null;

            this._domainsAbort?.abort();
            this.leaveCampaignRemoteDelete();
        },

        startLiveResync() {
            this.liveResync = createLiveResync({
                watchedId: this.campaignId,
                isActive: () => itemIsActive({
                    status: this.campaignStatus,
                    is_paused: this.isPaused,
                    remaining_count: this.remainingCount,
                    has_active_deletion_work: this.hasActiveDeletionWork,
                    deletion_status: this.deletionStatus,
                }),
                resync: (context) => this.resyncLiveState(context),
            });
            this.liveResync.watch(this.campaignChannel);
        },

        async resyncLiveState({ isStale } = {}) {
            if (!this.campaignId || !this.liveStateUrl) {
                return;
            }

            const data = await fetchLiveState(liveStateUrl(
                this.liveStateUrl,
                [this.campaignId],
                this.pageDomainIds,
            ));

            if (!data) {
                return;
            }

            this.applyCampaignProgressUpdates(filterFreshItems(data.progress, isStale));
            this.applyCampaignRemoteDeleteUpdates(filterFreshItems(data.remote_delete, isStale));
        },

        get pageLinkIds() {
            return (Array.isArray(this.links) ? this.links : [])
                .map((link) => Number(link?.id))
                .filter((id) => Number.isInteger(id) && id > 0);
        },

        get hasActiveLinksFilters() {
            return this.linksQ.trim() !== '' || Number(this.linksPerPage) !== 25;
        },

        statusSlug,

        displayCampaignStatus() {
            if (this.deletionStatus === 'deleting_remote') {
                return 'Deleting remotes';
            }

            if (this.deletionStatus === 'remote_failed') {
                return 'Remote delete failed';
            }

            if (this.deletionStatus === 'removing_domains') {
                return 'Removing domains';
            }

            if (this.deletionStatus === 'removing_domains_failed') {
                return 'Domain removal failed';
            }

            if (this.deletionStatus === 'removing_links') {
                return 'Removing links';
            }

            if (this.deletionStatus === 'removing_links_failed') {
                return 'Link removal failed';
            }

            if (this.deletionStatus === 'updating_links') {
                return 'Updating links';
            }

            if (this.deletionStatus === 'updating_links_failed') {
                return 'Link update failed';
            }

            return this.campaignStatus;
        },

        formatDeletionDate(value) {
            if (!value) {
                return '—';
            }

            const date = new Date(value);

            if (Number.isNaN(date.getTime())) {
                return '—';
            }

            return new Intl.DateTimeFormat(undefined, {
                month: 'short',
                day: 'numeric',
                year: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
            }).format(date);
        },

        domainRow(id) {
            const domainId = Number(id);

            return (Array.isArray(this.domains) ? this.domains : []).find(
                (domain) => Number(domain?.id) === domainId,
            ) || null;
        },

        showsRemoteWipe(id) {
            const domain = this.domainRow(id);

            if (!domain) {
                return false;
            }

            return Number(domain.remote_deleted_count || 0) > 0
                || REMOTE_WIPE_STATUSES.has(String(domain.status || ''));
        },

        nextAttemptLabel(id) {
            const domain = this.domainRow(id);

            if (!domain) {
                return '';
            }

            if (typeof domain.next_attempt_label === 'string' && domain.next_attempt_label !== '') {
                if (domain.next_attempt_label === 'No more retries') {
                    return 'No more retries';
                }

                if (domain.next_attempt_label.startsWith('Next attempt ')) {
                    return domain.next_attempt_label;
                }

                if (domain.next_attempt_label.startsWith('in ')) {
                    return `Next attempt ${domain.next_attempt_label}`;
                }
            }

            const fromIso = this.waveNextAttemptLabel({ next_attempt_at: domain.next_attempt_at });

            if (fromIso) {
                return fromIso;
            }

            if (
                String(domain.status || '') === 'Delete failed'
                && domain.error
                && !domain.can_retry_remote_delete
            ) {
                return 'No more retries';
            }

            return '';
        },

        waveNextAttemptLabel(summary) {
            const raw = summary?.next_attempt_at;

            if (!raw) {
                return '';
            }

            const at = new Date(raw);
            const ms = at.getTime() - Date.now();

            if (Number.isNaN(at.getTime()) || ms <= 0) {
                return '';
            }

            const seconds = Math.max(1, Math.ceil(ms / 1000));

            if (seconds >= 60) {
                const minutes = Math.ceil(seconds / 60);

                return `Next attempt in ${minutes} ${minutes === 1 ? 'minute' : 'minutes'}`;
            }

            return `Next attempt in ${seconds} ${seconds === 1 ? 'second' : 'seconds'}`;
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
                .listen('.CampaignProgressUpdated', (payload) => {
                    const updates = payload?.campaigns || [];
                    this.applyCampaignProgressUpdates(updates);
                    this.liveResync?.noteEvent(updates);
                })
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

        applyPresentedCampaign(campaign) {
            if (!campaign || typeof campaign !== 'object') {
                return;
            }

            if (typeof campaign.status === 'string') {
                this.campaignStatus = campaign.status;
            }

            if (Object.prototype.hasOwnProperty.call(campaign, 'is_paused')) {
                this.isPaused = Boolean(campaign.is_paused);
            }

            if (Object.prototype.hasOwnProperty.call(campaign, 'can_pause')) {
                this.canPause = Boolean(campaign.can_pause);
            }

            if (Object.prototype.hasOwnProperty.call(campaign, 'can_resume')) {
                this.canResume = Boolean(campaign.can_resume);
            }

            this.applyCampaignRemoteDeleteUpdates([{
                id: Number(campaign.id) || this.campaignId,
                removed: false,
                deletion_status: campaign.deletion_status ?? null,
                has_active_remote_delete: Boolean(campaign.has_active_remote_delete),
                has_active_domain_removal: Boolean(campaign.has_active_domain_removal),
                has_active_link_removal: Boolean(campaign.has_active_link_removal),
                has_active_deletion_work: Boolean(campaign.has_active_deletion_work),
                can_remove_domains: Boolean(campaign.can_remove_domains),
                can_remove_links: Boolean(campaign.can_remove_links),
                remote_delete: campaign.remote_delete ?? null,
                deletion_progress: campaign.deletion_progress ?? null,
                link_removal: campaign.link_removal ?? null,
            }]);
        },

        applyCampaignProgressUpdates(updates) {
            if (!Array.isArray(updates) || updates.length === 0 || !this.campaignId) {
                return;
            }

            for (const update of updates) {
                const id = Number(update?.id);

                if (id !== this.campaignId) {
                    continue;
                }

                if (typeof update.status === 'string') {
                    this.campaignStatus = update.status;
                }

                if (Object.prototype.hasOwnProperty.call(update, 'is_paused')) {
                    this.isPaused = Boolean(update.is_paused);
                }

                if (Object.prototype.hasOwnProperty.call(update, 'can_pause')) {
                    this.canPause = Boolean(update.can_pause);
                }

                if (Object.prototype.hasOwnProperty.call(update, 'can_resume')) {
                    this.canResume = Boolean(update.can_resume);
                }

                if (Object.prototype.hasOwnProperty.call(update, 'delivery_total')) {
                    this.deliveryTotal = Number(update.delivery_total) || 0;
                }

                if (Object.prototype.hasOwnProperty.call(update, 'success_count')) {
                    this.successCount = Number(update.success_count) || 0;
                }

                if (Object.prototype.hasOwnProperty.call(update, 'remaining_count')) {
                    this.remainingCount = Number(update.remaining_count) || 0;
                }

                if (Object.prototype.hasOwnProperty.call(update, 'failed_count')) {
                    this.failedCount = Number(update.failed_count) || 0;
                }

                if (Object.prototype.hasOwnProperty.call(update, 'retryable_failed_domains')) {
                    this.retryableFailedDomains = Number(update.retryable_failed_domains) || 0;
                }

                this.queueDomainsRefresh();
            }
        },

        queueDomainsRefresh() {
            if (!this.domainsUrl) {
                return;
            }

            this.scheduleDomainsRefresh?.();
        },

        domainsApiUrl() {
            if (!this.domainsUrl) {
                return '';
            }

            const params = new URLSearchParams();
            params.set('page', String(this.domainFilters.page || 1));
            params.set('per_page', String(this.domainFilters.per_page || 25));

            const q = String(this.domainFilters.q || '').trim();

            if (q !== '') {
                params.set('q', q);
            }

            const status = String(this.domainFilters.status || 'all');

            if (status !== '' && status !== 'all') {
                params.set('status', status);
            }

            return `${this.domainsUrl}?${params.toString()}`;
        },

        async loadDomainsPage() {
            const url = this.domainsApiUrl();

            if (!url) {
                return;
            }

            this._domainsAbort?.abort();
            this._domainsAbort = new AbortController();
            const requestId = ++this._domainsRequestId;

            try {
                const response = await fetch(url, {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    signal: this._domainsAbort.signal,
                });

                const data = await response.json().catch(() => null);

                if (requestId !== this._domainsRequestId) {
                    return;
                }

                if (!response.ok || !Array.isArray(data?.domains)) {
                    return;
                }

                this.domains = mergeRenderedRows(this.domains, data.domains);

                if (data.meta && typeof data.meta === 'object') {
                    if (Number(data.meta.current_page) > 0) {
                        this.domainFilters.page = Number(data.meta.current_page);
                    }

                    if ([10, 25, 50].includes(Number(data.meta.per_page))) {
                        this.domainFilters.per_page = Number(data.meta.per_page);
                    }

                    if (typeof data.meta.q === 'string') {
                        this.domainFilters.q = data.meta.q;
                    }

                    if (typeof data.meta.status === 'string') {
                        this.domainFilters.status = data.meta.status;
                    }
                }
            } catch (error) {
                if (error?.name === 'AbortError' || requestId !== this._domainsRequestId) {
                    return;
                }
            }
        },

        async pauseCampaign() {
            await this.togglePause(this.pauseUrl, 'Could not pause distribution.');
        },

        async resumeCampaign() {
            await this.togglePause(this.resumeUrl, 'Could not resume distribution.');
        },

        async togglePause(url, errorMessage) {
            if (!url || this.pauseBusy) {
                return;
            }

            this.pauseBusy = true;

            const token = decodeURIComponent(
                document.cookie.split('; ').find((row) => row.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '',
            );

            try {
                const response = await fetch(url, {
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

                const data = await response.json().catch(() => null);

                if (!response.ok) {
                    this.$store.toast.show(data?.message || errorMessage, 'error');

                    if (data?.campaign) {
                        this.applyPresentedCampaign(data.campaign);
                    }

                    return;
                }

                if (data?.campaign) {
                    this.applyPresentedCampaign(data.campaign);
                }

                this.$store.toast.show(data?.message || 'Updated.', 'success');
            } catch {
                this.$store.toast.show(errorMessage, 'error');
            } finally {
                this.pauseBusy = false;
            }
        },

        applyCampaignRemoteDeleteUpdates(updates) {
            if (!Array.isArray(updates) || updates.length === 0 || !this.campaignId) {
                return;
            }

            for (const update of updates) {
                const id = Number(update?.id);

                if (id !== this.campaignId) {
                    continue;
                }

                if (update.removed) {
                    this.$store.toast.show('Campaign deleted after remote cleanup.', 'success');
                    window.setTimeout(() => {
                        window.location.assign(this.indexUrl || '/admin/campaigns');
                    }, 50);

                    return;
                }

                if (Object.prototype.hasOwnProperty.call(update, 'deletion_status')) {
                    this.deletionStatus = update.deletion_status ?? null;
                }

                if (Object.prototype.hasOwnProperty.call(update, 'has_active_remote_delete')) {
                    this.hasActiveRemoteDelete = Boolean(update.has_active_remote_delete);
                }

                if (Object.prototype.hasOwnProperty.call(update, 'has_active_domain_removal')) {
                    this.hasActiveDomainRemoval = Boolean(update.has_active_domain_removal);
                }

                if (Object.prototype.hasOwnProperty.call(update, 'has_active_link_removal')) {
                    this.hasActiveLinkRemoval = Boolean(update.has_active_link_removal);
                }

                const previouslyUpdating = this.hasActiveLinkUpdate;

                if (Object.prototype.hasOwnProperty.call(update, 'has_active_link_update')) {
                    this.hasActiveLinkUpdate = Boolean(update.has_active_link_update);
                }

                if (Object.prototype.hasOwnProperty.call(update, 'has_active_deletion_work')) {
                    this.hasActiveDeletionWork = Boolean(update.has_active_deletion_work);
                }

                if (Object.prototype.hasOwnProperty.call(update, 'can_remove_domains')) {
                    this.canRemoveDomains = Boolean(update.can_remove_domains);
                }

                if (Object.prototype.hasOwnProperty.call(update, 'can_remove_links')) {
                    this.canRemoveLinks = Boolean(update.can_remove_links);
                }

                if (Object.prototype.hasOwnProperty.call(update, 'can_update_links')) {
                    this.canUpdateLinks = Boolean(update.can_update_links);
                }

                if (Object.prototype.hasOwnProperty.call(update, 'remote_delete')) {
                    const previous = this.remoteDelete;
                    const incoming = update.remote_delete ?? null;
                    const merged = mergeRemoteDelete(previous, incoming);

                    if (remoteDeleteCountersChanged(previous, merged)) {
                        this.flashRemoteDeletePulse();
                    }

                    this.remoteDelete = merged;
                    this.patchDomainsFromRemoteDelete(incoming, {
                        partial: Boolean(incoming?.domains_partial),
                    });
                }

                if (Object.prototype.hasOwnProperty.call(update, 'deletion_progress')) {
                    this.deletionProgress = update.deletion_progress ?? null;
                }

                if (Object.prototype.hasOwnProperty.call(update, 'link_removal')) {
                    this.linkRemoval = update.link_removal ?? null;
                }

                if (Object.prototype.hasOwnProperty.call(update, 'link_update')) {
                    this.linkUpdate = update.link_update ?? null;
                }

                if (previouslyUpdating && ! this.hasActiveLinkUpdate) {
                    this.loadLinksPage(this.linksApiUrl(this.meta.current_page || 1));
                }
            }
        },

        flashRemoteDeletePulse() {
            this.remoteDeletePulse = true;

            if (remoteDeletePulseTimer) {
                window.clearTimeout(remoteDeletePulseTimer);
            }

            remoteDeletePulseTimer = window.setTimeout(() => {
                this.remoteDeletePulse = false;
                remoteDeletePulseTimer = null;
            }, 700);
        },

        patchDomainsFromRemoteDelete(remoteDelete, options = {}) {
            const partial = Boolean(options.partial);
            const wipeDomains = Array.isArray(remoteDelete?.domains) ? remoteDelete.domains : [];

            if (!Array.isArray(this.domains) || this.domains.length === 0) {
                return;
            }

            if (wipeDomains.length === 0) {
                if (partial) {
                    return;
                }

                this.domains = this.domains.map((current) => ({
                    ...current,
                    remote_deleted_count: 0,
                    remote_delete_attempts: 0,
                    error: '',
                    next_attempt_at: null,
                    next_attempt_label: '',
                    can_retry_remote_delete: false,
                    can_force_abandon_remote_delete: false,
                    status: current.distribution_status || current.status,
                }));

                return;
            }

            for (const wipeDomain of wipeDomains) {
                const domainId = Number(wipeDomain?.id);
                const index = this.domains.findIndex((domain) => Number(domain?.id) === domainId);

                if (index === -1) {
                    continue;
                }

                const current = this.domains[index];
                const label = remoteDeleteStatusLabel(wipeDomain?.status);
                const next = {
                    ...current,
                    remote_deleted_count: Number(wipeDomain?.deleted_count) || 0,
                    remote_delete_attempts: Number(wipeDomain?.attempts) || 0,
                    error: wipeDomain?.error || '',
                    next_attempt_at: wipeDomain?.next_attempt_at ?? null,
                    next_attempt_label: '',
                    can_retry_remote_delete: Boolean(wipeDomain?.can_retry_remote_delete),
                    can_force_abandon_remote_delete: Boolean(wipeDomain?.can_force_abandon_remote_delete),
                };

                if (label) {
                    next.status = label;
                } else if (current.distribution_status) {
                    next.status = current.distribution_status;
                }

                this.domains.splice(index, 1, next);
            }
        },

        toggleAllDomainsOnPage(event) {
            if (this.removingDomainId !== null) {
                event.preventDefault();

                return;
            }

            const checked = Boolean(event?.target?.checked);

            if (checked) {
                this.selectedDomainIds = [...new Set([...this.selectedDomainIds, ...this.pageDomainIds])];

                return;
            }

            this.selectedDomainIds = this.selectedDomainIds.filter(
                (id) => !this.pageDomainIds.includes(id),
            );
        },

        confirmRemoveDomains(event) {
            const count = this.selectedDomainIds.length;

            if (count < 1 || this.removingDomainId !== null) {
                event.preventDefault();

                return;
            }

            const removesEntireCampaign = this.totalDomainsInCampaign > 0
                && count >= this.totalDomainsInCampaign;
            const detachOnly = this.domainRemovalMode === 'local';

            let message;

            if (detachOnly) {
                message = removesEntireCampaign
                    ? `Detach ${count} domain(s) locally (no remote wipe)? This includes every domain — the campaign will be deleted. Published URLs may remain on dead sites.`
                    : `Detach ${count} domain(s) locally (no remote wipe)? Published URLs may remain on those sites. Only domains selected on this page are included.`;
            } else {
                message = removesEntireCampaign
                    ? `Remove ${count} domain(s)? This includes every domain in the campaign — remote links will be wiped and the entire campaign will be deleted.`
                    : `Remove ${count} domain(s) from this campaign? Links will be wiped from those sites first. Only domains selected on this page are included.`;
            }

            if (!window.confirm(message)) {
                event.preventDefault();
            }
        },

        removeSingleDomain(id, name) {
            if (!this.canRemoveDomains || this.removingDomainId !== null) {
                return;
            }

            const domainId = Number(id);

            if (!Number.isInteger(domainId) || domainId < 1) {
                return;
            }

            const label = typeof name === 'string' && name.trim() !== '' ? name.trim() : `domain #${domainId}`;
            const isLast = this.totalDomainsInCampaign === 1;
            const detachOnly = this.domainRemovalMode === 'local';

            let message;

            if (detachOnly) {
                message = isLast
                    ? `Detach ${label} locally (no remote wipe)? This is the last domain — the campaign will be deleted. Published URLs may remain on that site.`
                    : `Detach ${label} locally (no remote wipe)? Published URLs may remain on that site.`;
            } else {
                message = isLast
                    ? `Remove ${label}? This is the last domain — remote links will be wiped and the entire campaign will be deleted.`
                    : `Remove ${label} from this campaign? Links will be wiped from that site first.`;
            }

            if (!window.confirm(message)) {
                return;
            }

            this.removingDomainId = domainId;
            this.selectedDomainIds = [domainId];

            this.$nextTick(() => {
                const form = document.getElementById('batch-remove-domains-form');

                if (!(form instanceof HTMLFormElement)) {
                    this.removingDomainId = null;

                    return;
                }

                form.requestSubmit();
            });
        },

        async cancelDomainRemoval() {
            await this.cancelDeletionWork('Cancel domain removal for this campaign?', 'Could not cancel domain removal.');
        },

        async cancelLinkRemoval() {
            await this.cancelDeletionWork(
                'Cancel link removal? Already-wiped remote sites are not restored.',
                'Could not cancel link removal.',
            );
        },

        async cancelDeletionWork(confirmMessage, errorMessage) {
            if (!this.cancelRemoteDeleteUrl) {
                return;
            }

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
                    const data = await response.json().catch(() => null);
                    window.alert(data?.message || errorMessage);

                    return;
                }

                const data = await response.json().catch(() => null);

                if (data?.campaign) {
                    this.applyPresentedCampaign(data.campaign);
                    this.$store.toast.show(data.message || 'Cancelled.', 'success');

                    if (data.reload_links) {
                        this.loadLinksPage(this.linksApiUrl(this.meta.current_page || 1));
                    }

                    return;
                }

                window.location.reload();
            } catch {
                window.alert(errorMessage);
            }
        },

        cancelLinkUpdate() {
            return this.cancelDeletionWork(
                'Cancel link URL update? Remotes already updated are not rolled back.',
                'Could not cancel link URL update.',
            );
        },

        openUpdateLinkModal(id, url, keyword = '') {
            if (!this.canUpdateLinks || this.removingLinkId !== null || this.updatingLinkId !== null || this.hasActiveDeletionWork) {
                return;
            }

            const linkId = Number(id);

            if (!Number.isInteger(linkId) || linkId < 1) {
                return;
            }

            this.updatingLinkId = linkId;
            this.updatingUrlCurrent = typeof url === 'string' ? url.trim() : '';
            this.updatingUrlKeyword = typeof keyword === 'string' ? keyword.trim() : '';
            this.updatingUrlDraft = this.updatingUrlCurrent;
            this.updateLinkError = '';

            this.$nextTick(() => {
                const dialog = this.$refs.updateLinkDialog;

                if (dialog instanceof HTMLDialogElement) {
                    dialog.showModal();
                    this.$refs.updateUrlInput?.focus();
                    this.$refs.updateUrlInput?.select();
                }
            });
        },

        closeUpdateLinkModal() {
            const dialog = this.$refs.updateLinkDialog;

            if (dialog instanceof HTMLDialogElement && dialog.open) {
                dialog.close();
            }

            this.updatingLinkId = null;
            this.updatingUrlCurrent = '';
            this.updatingUrlKeyword = '';
            this.updatingUrlDraft = '';
            this.updateLinkError = '';
        },

        submitUpdateLink() {
            if (!this.canUpdateLinks || this.updatingLinkId === null || this.hasActiveDeletionWork) {
                return;
            }

            const updatedUrl = String(this.updatingUrlDraft || '').trim();
            const current = String(this.updatingUrlCurrent || '').trim();

            if (updatedUrl === '') {
                this.updateLinkError = 'URL cannot be empty.';

                return;
            }

            if (updatedUrl === current) {
                this.updateLinkError = 'The new URL must be different from the current URL.';

                return;
            }

            if (updatedUrl.length > 1000) {
                this.updateLinkError = 'URL must be 1000 characters or fewer.';

                return;
            }

            try {
                new URL(updatedUrl);
            } catch {
                this.updateLinkError = 'Enter a valid URL including http:// or https://.';

                return;
            }

            this.updateLinkError = '';
            this.updatingUrlDraft = updatedUrl;

            this.$nextTick(() => {
                const form = document.getElementById('batch-update-link-form');

                if (!(form instanceof HTMLFormElement)) {
                    this.closeUpdateLinkModal();

                    return;
                }

                form.requestSubmit();
            });
        },

        toggleAllLinksOnPage(event) {
            if (this.removingLinkId !== null) {
                event.preventDefault();

                return;
            }

            const checked = Boolean(event?.target?.checked);
            const pageIds = this.pageLinkIds;

            if (checked) {
                this.selectedLinkIds = [...new Set([...this.selectedLinkIds, ...pageIds])];

                return;
            }

            this.selectedLinkIds = this.selectedLinkIds.filter((id) => !pageIds.includes(id));
        },

        confirmRemoveLinks(event) {
            const count = this.selectedLinkIds.length;

            if (count < 1 || this.removingLinkId !== null) {
                event.preventDefault();

                return;
            }

            const removesEntireCampaign = this.totalLinksInCampaign > 0
                && count >= this.totalLinksInCampaign;

            let message = `Remove ${count} link(s) from this campaign? Each URL will be wiped from all sites first. Only links selected on this page are included.`;

            if (removesEntireCampaign) {
                message = `Remove ${count} link(s)? This includes every link in the campaign — remotes will be wiped and the entire campaign will be deleted.`;
            }

            if (!window.confirm(message)) {
                event.preventDefault();
            }
        },

        removeSingleLink(id, url) {
            if (!this.canRemoveLinks || this.removingLinkId !== null) {
                return;
            }

            const linkId = Number(id);

            if (!Number.isInteger(linkId) || linkId < 1) {
                return;
            }

            const label = typeof url === 'string' && url.trim() !== '' ? url.trim() : `link #${linkId}`;
            const isLast = this.totalLinksInCampaign === 1;

            const message = isLast
                ? `Remove ${label}? This is the last link — remotes will be wiped and the entire campaign will be deleted.`
                : `Remove ${label} from this campaign? The URL will be wiped from all sites first.`;

            if (!window.confirm(message)) {
                return;
            }

            this.removingLinkId = linkId;
            this.selectedLinkIds = [linkId];

            this.$nextTick(() => {
                const form = document.getElementById('batch-remove-links-form');

                if (!(form instanceof HTMLFormElement)) {
                    this.removingLinkId = null;

                    return;
                }

                form.requestSubmit();
            });
        },

        setTab(tab) {
            this.tab = tab === 'links' ? 'links' : 'domains';
            this.syncUrl();
        },

        linksApiUrl(page) {
            const params = new URLSearchParams(window.location.search);
            params.delete('tab');
            params.delete('page');
            params.set('links_page', String(page));
            params.set('links_per_page', String(this.linksPerPage || 25));

            const q = this.linksQ.trim();

            if (q !== '') {
                params.set('links_q', q);
            } else {
                params.delete('links_q');
            }

            const query = params.toString();

            return query === '' ? this.linksUrl : `${this.linksUrl}?${query}`;
        },

        applyLinksFilters() {
            this.loadLinksPage(this.linksApiUrl(1));
        },

        clearLinksFilters() {
            this.linksQ = '';
            this.linksPerPage = 25;
            this.loadLinksPage(this.linksApiUrl(1));
        },

        onLinksPerPageChange() {
            const allowed = [10, 25, 50];
            const value = Number(this.linksPerPage);

            this.linksPerPage = allowed.includes(value) ? value : 25;
            this.loadLinksPage(this.linksApiUrl(1));
        },

        loadPrevLinksPage() {
            if (this.meta.current_page <= 1) {
                return;
            }

            this.loadLinksPage(this.linksApiUrl(this.meta.current_page - 1));
        },

        loadNextLinksPage() {
            if (this.meta.current_page >= this.meta.last_page) {
                return;
            }

            this.loadLinksPage(this.linksApiUrl(this.meta.current_page + 1));
        },

        async loadLinksPage(url) {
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

                if (!response.ok || !data?.links || !data?.meta) {
                    this.error = data?.message || 'Could not load links.';
                    this.loading = false;

                    return;
                }

                this.links = data.links;
                this.meta = data.meta;
                this.linksQ = typeof data.meta.q === 'string' ? data.meta.q : '';
                this.linksPerPage = [10, 25, 50].includes(Number(data.meta.per_page))
                    ? Number(data.meta.per_page)
                    : 25;
                this.selectedLinkIds = [];
                this.removingLinkId = null;
                this.syncUrl();
                this.loading = false;
            } catch (error) {
                if (error?.name === 'AbortError' || requestId !== this._requestId) {
                    return;
                }

                this.error = 'Could not load links.';
                this.loading = false;
            }
        },

        syncUrl() {
            const params = new URLSearchParams(window.location.search);
            params.set('tab', this.tab);
            params.set('links_page', String(this.meta?.current_page || 1));
            params.set('links_per_page', String(this.linksPerPage || 25));

            const q = this.linksQ.trim();

            if (q === '') {
                params.delete('links_q');
            } else {
                params.set('links_q', q);
            }

            const query = params.toString();
            const next = query === '' ? window.location.pathname : `${window.location.pathname}?${query}`;
            window.history.replaceState({}, '', next);
        },
    };
}

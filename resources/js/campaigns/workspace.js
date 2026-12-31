import createLiveResync, {
    collectActiveIds,
    fetchLiveState,
    filterFreshItems,
    itemIsActive,
    liveStateUrl,
} from '../live-resync.js';

const emptyErrors = () => ({
    name: '',
    chunksize: '',
    links_per_site: '',
    description: '',
    domain_ids: '',
    keywords: '',
    urls: '',
});

function splitLines(value) {
    const normalized = String(value ?? '').replace(/\r\n?/g, '\n');
    const parts = normalized.split('\n');

    while (parts.length > 0 && parts[parts.length - 1].trim() === '') {
        parts.pop();
    }

    return parts.map((line) => line.trim());
}

function assignedLinkCounts(siteCount, linkCount, linksPerSite) {
    const counts = Array.from({ length: Math.max(0, siteCount) }, () => 0);

    if (siteCount < 1 || linkCount < 1 || !Number.isInteger(linksPerSite) || linksPerSite < 1) {
        return counts;
    }

    const assignments = Array.from({ length: siteCount }, () => []);
    const assignedAnywhere = Array.from({ length: linkCount }, () => false);
    const firstRoundTarget = Math.min(linksPerSite, linkCount);
    let linkIndex = 0;
    let laterRound = false;

    const unassignedLinkIds = () => assignedAnywhere
        .map((assigned, index) => (assigned ? null : index + 1))
        .filter((id) => id !== null);

    while (true) {
        for (let siteIndex = 0; siteIndex < siteCount; siteIndex++) {
            const onSite = new Set(assignments[siteIndex]);

            if (laterRound) {
                const unassigned = unassignedLinkIds();

                if (unassigned.length === 0) {
                    return assignments.map((siteLinks) => siteLinks.length);
                }

                if (unassigned.length < linksPerSite) {
                    for (const linkId of unassigned) {
                        if (onSite.has(linkId)) {
                            continue;
                        }

                        assignments[siteIndex].push(linkId);
                        onSite.add(linkId);
                        assignedAnywhere[linkId - 1] = true;
                    }

                    continue;
                }
            }

            let needed = laterRound
                ? Math.min(linksPerSite, linkCount - assignments[siteIndex].length)
                : firstRoundTarget - assignments[siteIndex].length;
            let skipped = 0;

            while (needed > 0) {
                if (onSite.size >= linkCount) {
                    break;
                }

                const candidate = (linkIndex % linkCount) + 1;
                linkIndex = (linkIndex + 1) % linkCount;

                if (onSite.has(candidate)) {
                    skipped++;

                    if (skipped >= linkCount) {
                        break;
                    }

                    continue;
                }

                assignments[siteIndex].push(candidate);
                onSite.add(candidate);
                assignedAnywhere[candidate - 1] = true;
                needed--;
                skipped = 0;
            }
        }

        if (unassignedLinkIds().length === 0) {
            break;
        }

        laterRound = true;
    }

    return assignments.map((siteLinks) => siteLinks.length);
}

function isConnected(domain) {
    return domain.connection === 'connected';
}

const PASTE_PREVIEW_LIMIT = 20;
const PASTE_DEBOUNCE_MS = 250;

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

function normalizeDomainName(value) {
    let host = String(value ?? '').trim().toLowerCase();

    host = host.replace(/^[a-z][a-z0-9+.-]*:\/\//, '');
    host = host.split(/[/?#]/, 2)[0] ?? '';
    host = host.replace(/\.+$/, '');

    if (host === '' || host.includes('@') || host.includes(':')) {
        return null;
    }

    return host;
}

function splitPasteTokens(value) {
    const normalized = String(value ?? '').replace(/\r\n?/g, '\n');
    const tokens = [];

    for (const line of normalized.split('\n')) {
        for (const part of line.split(/[,\s]+/)) {
            const token = part.trim();

            if (token !== '') {
                tokens.push(token);
            }
        }
    }

    return tokens;
}

export default function campaignWorkspace() {
    let returnFocus = null;
    let highlightTimer;
    let pasteDebounceTimer = null;
    const remoteDeletePulseTimers = {};
    const remoteDeleteWatchStartedAt = {};

    return {
        campaigns: [],
        domains: [],
        categoryOptions: [],
        groupOptions: [],
        search: '',
        page: 1,
        pageSize: 10,
        step: 1,
        name: '',
        chunksize: 100,
        defaultChunksize: 100,
        linksPerSite: 1,
        description: '',
        domainMode: 'category',
        selectedCategoryIds: [],
        selectedGroupIds: [],
        domainCount: 10,
        selectedDomainIds: [],
        domainSearch: '',
        domainById: {},
        visibleLimit: 50,
        domainPaste: '',
        pasteMatchedIds: [],
        pasteUnmatched: [],
        pasteInvalid: [],
        pasteApplied: false,
        keywords: '',
        urls: '',
        loading: false,
        submitted: false,
        errors: emptyErrors(),
        formError: '',
        highlightedId: null,
        expandedProgressId: null,
        viewingCampaign: null,
        viewingLoading: false,
        viewingError: '',
        deleteTarget: null,
        deletingId: null,
        deleteError: '',
        deleteMode: 'local',
        remoteDeleteBusyId: null,
        pauseBusyId: null,
        retryBusyId: null,
        remoteDeletePulseIds: {},
        announcement: '',
        loginUrl: '/login',
        storeUrl: '/admin/campaigns',
        showUrl: '/admin/campaigns',
        analysisUrlBase: '/admin/campaigns',
        destroyUrl: '/admin/campaigns',
        authUserId: null,
        listenAsAdmin: false,
        batchChannel: null,
        liveStateUrl: '/admin/campaigns/live-state',
        liveResync: null,

        init() {
            this.campaigns = JSON.parse(this.$el.dataset.campaigns || '[]');
            this.domains = JSON.parse(this.$el.dataset.domains || '[]');
            this.categoryOptions = JSON.parse(this.$el.dataset.categories || '[]');
            this.groupOptions = JSON.parse(this.$el.dataset.groups || '[]');
            this.loginUrl = this.$el.dataset.login || '/login';
            this.storeUrl = this.$el.dataset.store || '/admin/campaigns';
            this.showUrl = this.$el.dataset.show || '/admin/campaigns';
            this.analysisUrlBase = this.$el.dataset.analysis || '/admin/campaigns';
            this.destroyUrl = this.$el.dataset.destroy || '/admin/campaigns';
            this.authUserId = Number(this.$el.dataset.authUserId || 0) || null;
            this.listenAsAdmin = this.$el.dataset.listenAsAdmin === 'true' || this.$el.dataset.listenAsAdmin === '1';
            this.liveStateUrl = this.$el.dataset.liveState || '/admin/campaigns/live-state';
            this.defaultChunksize = Math.max(1, Number(this.$el.dataset.defaultChunksize || 100) || 100);
            this.chunksize = this.defaultChunksize;
            this.linksPerSite = 1;
            this.rebuildDomainIndex();
            this.$watch('domainSearch', () => {
                this.visibleLimit = 50;
            });
            this.subscribeCampaignProgress();
            this.startLiveResync();
        },

        rebuildDomainIndex() {
            const map = {};

            for (const domain of this.domains) {
                map[Number(domain.id)] = domain;
            }

            this.domainById = map;
        },

        get filteredCampaigns() {
            const query = this.search.trim().toLowerCase();

            if (!query) {
                return this.campaigns;
            }

            return this.campaigns.filter((batch) => {
                return String(batch.name).toLowerCase().includes(query)
                    || String(batch.slug ?? '').toLowerCase().includes(query)
                    || String(batch.owner ?? '').toLowerCase().includes(query);
            });
        },

        get pageCount() {
            return Math.max(1, Math.ceil(this.filteredCampaigns.length / this.pageSize));
        },

        get visibleCampaigns() {
            return this.filteredCampaigns.slice((this.page - 1) * this.pageSize, this.page * this.pageSize);
        },

        get resultStart() {
            return this.filteredCampaigns.length ? (this.page - 1) * this.pageSize + 1 : 0;
        },

        get resultEnd() {
            return Math.min(this.page * this.pageSize, this.filteredCampaigns.length);
        },

        get keywordLines() {
            return splitLines(this.keywords);
        },

        get urlLines() {
            return splitLines(this.urls);
        },

        get pairCount() {
            return Math.min(this.keywordLines.length, this.urlLines.length);
        },

        get linesMatch() {
            return this.keywordLines.length > 0
                && this.keywordLines.length === this.urlLines.length;
        },

        get assignedSiteCounts() {
            return assignedLinkCounts(
                this.selectedDomainIds.length,
                this.keywordLines.length,
                Number(this.linksPerSite),
            );
        },

        get assignedDeliveries() {
            return this.assignedSiteCounts.reduce((total, count) => total + count, 0);
        },

        get estimatedChunks() {
            const size = Number(this.chunksize);

            if (!Number.isInteger(size) || size < 1 || this.keywordLines.length === 0) {
                return 0;
            }

            return this.assignedSiteCounts.reduce(
                (total, count) => total + (count === 0 ? 0 : Math.ceil(count / size)),
                0,
            );
        },

        get selectedIdSet() {
            return new Set(this.selectedDomainIds.map(Number));
        },

        get filteredDomains() {
            const query = this.domainSearch.trim().toLowerCase();

            if (!query) {
                return this.domains;
            }

            return this.domains.filter((domain) => {
                return String(domain.name).toLowerCase().includes(query)
                    || String(domain.category).toLowerCase().includes(query)
                    || String(domain.group).toLowerCase().includes(query);
            });
        },

        get visibleDomains() {
            return this.filteredDomains.slice(0, this.visibleLimit);
        },

        get canLoadMoreDomains() {
            return this.visibleLimit < this.filteredDomains.length;
        },

        get domainListCaption() {
            const total = this.filteredDomains.length;
            const shown = Math.min(this.visibleLimit, total);

            if (total === 0) {
                return 'No domains match';
            }

            return `Showing ${shown} of ${total}`;
        },

        get pasteInvalidPreview() {
            return this.pasteInvalid.slice(0, PASTE_PREVIEW_LIMIT);
        },

        get pasteInvalidMore() {
            return Math.max(0, this.pasteInvalid.length - PASTE_PREVIEW_LIMIT);
        },

        get pasteUnmatchedPreview() {
            return this.pasteUnmatched.slice(0, PASTE_PREVIEW_LIMIT);
        },

        get pasteUnmatchedMore() {
            return Math.max(0, this.pasteUnmatched.length - PASTE_PREVIEW_LIMIT);
        },

        get canGoNext() {
            if (this.step === 1) {
                return this.name.trim() !== ''
                    && Number.isInteger(Number(this.chunksize))
                    && Number(this.chunksize) >= 1
                    && Number.isInteger(Number(this.linksPerSite))
                    && Number(this.linksPerSite) >= 1;
            }

            if (this.step === 2) {
                return this.selectedDomainIds.length > 0;
            }

            return false;
        },

        get createLabel() {
            return this.loading ? 'Creating…' : 'Create campaign';
        },

        openCreate() {
            returnFocus = document.activeElement;
            this.resetWizard();
            this.$refs.drawer.showModal();
            this.$nextTick(() => this.$refs.nameInput?.focus());
        },

        requestClose() {
            if (this.loading) {
                return;
            }

            this.$refs.drawer.close();
            this.resetWizard();
            this.restoreFocus();
        },

        resetWizard() {
            this.cancelPasteDomainsTimer();
            this.step = 1;
            this.name = '';
            this.chunksize = this.defaultChunksize;
            this.linksPerSite = 1;
            this.description = '';
            this.domainMode = 'category';
            this.selectedCategoryIds = [];
            this.selectedGroupIds = [];
            this.domainCount = 10;
            this.selectedDomainIds = [];
            this.domainSearch = '';
            this.visibleLimit = 50;
            this.domainPaste = '';
            this.pasteMatchedIds = [];
            this.pasteUnmatched = [];
            this.pasteInvalid = [];
            this.pasteApplied = false;
            this.keywords = '';
            this.urls = '';
            this.loading = false;
            this.submitted = false;
            this.errors = emptyErrors();
            this.formError = '';
        },

        restoreFocus() {
            if (returnFocus && typeof returnFocus.focus === 'function') {
                returnFocus.focus();
            }

            returnFocus = null;
        },

        setChunksize(value) {
            this.chunksize = Number(value);
            this.errors.chunksize = '';
        },

        toggleCategory(id) {
            const value = Number(id);
            const index = this.selectedCategoryIds.indexOf(value);

            if (index === -1) {
                this.selectedCategoryIds.push(value);
            } else {
                this.selectedCategoryIds.splice(index, 1);
            }

            this.applyDomainMode();
        },

        toggleGroup(id) {
            const value = Number(id);
            const index = this.selectedGroupIds.indexOf(value);

            if (index === -1) {
                this.selectedGroupIds.push(value);
            } else {
                this.selectedGroupIds.splice(index, 1);
            }

            this.applyDomainMode();
        },

        setDomainMode(mode) {
            this.domainMode = mode;
            this.visibleLimit = 50;
            this.applyDomainMode();

            if (mode === 'paste') {
                this.flushPasteDomains();
            }
        },

        selectAllDomains() {
            if (this.domainMode === 'paste') {
                this.selectedDomainIds = [...this.pasteMatchedIds];
                this.errors.domain_ids = '';
                this.visibleLimit = 50;

                return;
            }

            this.domainMode = 'all';
            this.selectedDomainIds = this.domains.map((domain) => Number(domain.id));
            this.errors.domain_ids = '';
            this.visibleLimit = 50;
        },

        clearDomains() {
            this.selectedDomainIds = [];
            this.errors.domain_ids = '';

            if (this.domainMode === 'paste') {
                this.cancelPasteDomainsTimer();
                this.domainPaste = '';
                this.pasteMatchedIds = [];
                this.pasteUnmatched = [];
                this.pasteInvalid = [];
                this.pasteApplied = false;
            }
        },

        loadMoreDomains() {
            this.visibleLimit += 50;
        },

        cancelPasteDomainsTimer() {
            if (pasteDebounceTimer !== null) {
                clearTimeout(pasteDebounceTimer);
                pasteDebounceTimer = null;
            }
        },

        schedulePasteDomains() {
            this.cancelPasteDomainsTimer();
            pasteDebounceTimer = setTimeout(() => {
                pasteDebounceTimer = null;
                this.applyPasteDomains();
            }, PASTE_DEBOUNCE_MS);
        },

        flushPasteDomains() {
            if (this.domainMode !== 'paste') {
                return;
            }

            this.cancelPasteDomainsTimer();
            this.applyPasteDomains();
        },

        applyDomainMode() {
            this.errors.domain_ids = '';

            if (this.domainMode === 'paste') {
                return;
            }

            if (this.domainMode === 'all') {
                this.selectedDomainIds = this.domains.map((domain) => Number(domain.id));

                return;
            }

            if (this.domainMode === 'category') {
                const categories = new Set(this.selectedCategoryIds.map(Number));
                this.selectedDomainIds = this.domains
                    .filter((domain) => categories.has(Number(domain.category_id)))
                    .map((domain) => Number(domain.id));

                return;
            }

            if (this.domainMode === 'group') {
                const groups = new Set(this.selectedGroupIds.map(Number));
                this.selectedDomainIds = this.domains
                    .filter((domain) => groups.has(Number(domain.group_id)))
                    .map((domain) => Number(domain.id));

                return;
            }

            const count = Math.max(0, Number(this.domainCount) || 0);
            const sorted = [...this.domains].sort((left, right) => {
                const leftConnected = isConnected(left) ? 0 : 1;
                const rightConnected = isConnected(right) ? 0 : 1;

                if (leftConnected !== rightConnected) {
                    return leftConnected - rightConnected;
                }

                return Number(right.id) - Number(left.id);
            });

            this.selectedDomainIds = sorted.slice(0, count).map((domain) => Number(domain.id));
        },

        applyPasteDomains() {
            if (this.domainPaste.trim() === '') {
                this.selectedDomainIds = [];
                this.pasteMatchedIds = [];
                this.pasteUnmatched = [];
                this.pasteInvalid = [];
                this.pasteApplied = false;
                this.errors.domain_ids = '';

                return;
            }

            const tokens = splitPasteTokens(this.domainPaste);
            const byName = new Map();

            for (const domain of this.domains) {
                const normalized = normalizeDomainName(domain.name);

                if (normalized && !byName.has(normalized)) {
                    byName.set(normalized, Number(domain.id));
                }
            }

            const matchedIds = [];
            const matchedIdSet = new Set();
            const unmatched = [];
            const unmatchedSeen = new Set();
            const invalid = [];
            const invalidSeen = new Set();

            const resolveId = (host) => {
                if (byName.has(host)) {
                    return byName.get(host);
                }

                if (host.startsWith('www.')) {
                    const withoutWww = host.slice(4);

                    if (withoutWww !== '' && byName.has(withoutWww)) {
                        return byName.get(withoutWww);
                    }
                } else {
                    const withWww = `www.${host}`;

                    if (byName.has(withWww)) {
                        return byName.get(withWww);
                    }
                }

                return null;
            };

            for (const token of tokens) {
                const host = normalizeDomainName(token);

                if (host === null) {
                    if (!invalidSeen.has(token)) {
                        invalidSeen.add(token);
                        invalid.push(token);
                    }

                    continue;
                }

                const id = resolveId(host);

                if (id === null) {
                    if (!unmatchedSeen.has(host)) {
                        unmatchedSeen.add(host);
                        unmatched.push(host);
                    }

                    continue;
                }

                if (!matchedIdSet.has(id)) {
                    matchedIdSet.add(id);
                    matchedIds.push(id);
                }
            }

            this.pasteMatchedIds = matchedIds;
            this.pasteUnmatched = unmatched;
            this.pasteInvalid = invalid;
            this.pasteApplied = true;
            this.selectedDomainIds = [...matchedIds];
            this.domainSearch = '';
            this.visibleLimit = 50;
            this.errors.domain_ids = matchedIds.length === 0 ? 'Select at least one domain.' : '';
        },

        toggleDomain(id) {
            const value = Number(id);
            const index = this.selectedDomainIds.indexOf(value);

            if (index === -1) {
                this.selectedDomainIds.push(value);
            } else {
                this.selectedDomainIds.splice(index, 1);
            }

            this.errors.domain_ids = '';
        },

        isDomainSelected(id) {
            return this.selectedIdSet.has(Number(id));
        },

        isCategorySelected(id) {
            return this.selectedCategoryIds.includes(Number(id));
        },

        isGroupSelected(id) {
            return this.selectedGroupIds.includes(Number(id));
        },

        nextStep() {
            if (this.step === 1 && !this.validateStep1()) {
                return;
            }

            if (this.step === 2 && !this.validateStep2()) {
                return;
            }

            if (this.step < 3) {
                this.step += 1;
            }
        },

        previousStep() {
            if (this.step > 1 && !this.loading) {
                this.step -= 1;
            }
        },

        validateStep1() {
            let valid = true;
            this.errors.name = '';
            this.errors.chunksize = '';
            this.errors.links_per_site = '';

            if (this.name.trim() === '') {
                this.errors.name = 'Enter a campaign name.';
                valid = false;
            }

            const size = Number(this.chunksize);

            if (!Number.isInteger(size) || size < 1) {
                this.errors.chunksize = 'Chunk size must be at least 1.';
                valid = false;
            }

            const linksPerSite = Number(this.linksPerSite);

            if (!Number.isInteger(linksPerSite) || linksPerSite < 1) {
                this.errors.links_per_site = 'Links per site must be at least 1.';
                valid = false;
            }

            return valid;
        },

        validateStep2() {
            this.flushPasteDomains();

            if (this.selectedDomainIds.length === 0) {
                this.errors.domain_ids = 'Select at least one domain.';

                return false;
            }

            this.errors.domain_ids = '';

            return true;
        },

        validateStep3() {
            let valid = true;
            const keywords = this.keywordLines;
            const urls = this.urlLines;
            this.errors.keywords = '';
            this.errors.urls = '';

            if (keywords.length === 0) {
                this.errors.keywords = 'Paste at least one keyword.';
                valid = false;
            }

            if (urls.length === 0) {
                this.errors.urls = 'Paste at least one URL.';
                valid = false;
            }

            if (keywords.length > 0 && urls.length > 0 && keywords.length !== urls.length) {
                this.errors.keywords = 'Keyword and URL line counts must match.';
                this.errors.urls = 'Keyword and URL line counts must match.';
                valid = false;
            }

            return valid;
        },

        clearFilters() {
            this.search = '';
            this.page = 1;
        },

        formatDate(value) {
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

        subscribeCampaignProgress() {
            if (!window.Echo || this.batchChannel !== null) {
                return;
            }

            const channelName = this.listenAsAdmin
                ? 'admin.campaigns'
                : (this.authUserId ? `user.${this.authUserId}.campaigns` : null);

            if (!channelName) {
                return;
            }

            this.batchChannel = window.Echo.private(channelName)
                .listen('.CampaignProgressUpdated', (payload) => {
                    const updates = payload?.campaigns || [];
                    this.applyBatchProgressUpdates(updates);
                    this.liveResync?.noteEvent(updates);
                })
                .listen('.CampaignRemoteDeleteUpdated', (payload) => {
                    const updates = payload?.campaigns || [];
                    this.applyBatchRemoteDeleteUpdates(updates);
                    this.liveResync?.noteEvent(updates);
                });
            this.liveResync?.watch(this.batchChannel);
        },

        startLiveResync() {
            this.liveResync = createLiveResync({
                isActive: () => this.campaigns.some((campaign) => itemIsActive(campaign))
                    || itemIsActive(this.viewingCampaign),
                resync: (context) => this.resyncLiveState(context),
            });
            this.liveResync.watch(this.batchChannel);
        },

        async resyncLiveState({ isStale } = {}) {
            const ids = collectActiveIds(this.campaigns, this.viewingCampaign?.id);

            if (ids.length === 0 || !this.liveStateUrl) {
                return;
            }

            const data = await fetchLiveState(liveStateUrl(this.liveStateUrl, ids));

            if (!data) {
                return;
            }

            this.applyBatchProgressUpdates(filterFreshItems(data.progress, isStale));
            this.applyBatchRemoteDeleteUpdates(
                filterFreshItems(data.remote_delete, isStale).filter((update) => {
                    if (!update?.removed) {
                        return true;
                    }

                    const id = Number(update.id);

                    return this.campaigns.some((campaign) => Number(campaign.id) === id)
                        || Number(this.viewingCampaign?.id) === id;
                }),
            );
        },

        leaveBatchProgress() {
            if (!window.Echo || this.batchChannel === null) {
                return;
            }

            const channelName = this.listenAsAdmin
                ? 'admin.campaigns'
                : (this.authUserId ? `user.${this.authUserId}.campaigns` : null);

            if (channelName) {
                window.Echo.leave(channelName);
            }

            this.batchChannel = null;
        },

        applyBatchProgressUpdates(updates) {
            if (!Array.isArray(updates) || updates.length === 0) {
                return;
            }

            for (const update of updates) {
                const id = Number(update.id);
                const index = this.campaigns.findIndex((batch) => Number(batch.id) === id);

                if (index !== -1) {
                    this.campaigns.splice(index, 1, {
                        ...this.campaigns[index],
                        ...update,
                    });
                }

                if (this.viewingCampaign && Number(this.viewingCampaign.id) === id) {
                    this.viewingCampaign = {
                        ...this.viewingCampaign,
                        ...update,
                    };
                }
            }
        },

        applyBatchRemoteDeleteUpdates(updates) {
            if (!Array.isArray(updates) || updates.length === 0) {
                return;
            }

            for (const update of updates) {
                const id = Number(update.id);

                if (update.removed) {
                    const existing = this.campaigns.find((batch) => Number(batch.id) === id);
                    const name = existing?.name || `Campaign #${id}`;

                    this.campaigns = this.campaigns.filter((batch) => Number(batch.id) !== id);
                    this.page = Math.min(this.page, this.pageCount);
                    delete remoteDeleteWatchStartedAt[id];
                    this.clearRemoteDeletePulse(id);

                    if (this.viewingCampaign && Number(this.viewingCampaign.id) === id) {
                        this.closeView();
                    }

                    this.announcement = `${name} deleted.`;
                    this.$store.toast.show('Campaign deleted after remote cleanup.', 'success');

                    continue;
                }

                const index = this.campaigns.findIndex((batch) => Number(batch.id) === id);
                const previousRemoteDelete = index !== -1
                    ? this.campaigns[index].remote_delete
                    : (this.viewingCampaign && Number(this.viewingCampaign.id) === id
                        ? this.viewingCampaign.remote_delete
                        : null);

                const mergedUpdate = { ...update };

                if (Object.prototype.hasOwnProperty.call(update, 'remote_delete')) {
                    mergedUpdate.remote_delete = mergeRemoteDelete(previousRemoteDelete, update.remote_delete);

                    if (remoteDeleteCountersChanged(previousRemoteDelete, mergedUpdate.remote_delete)) {
                        this.flashRemoteDeletePulse(id);
                    }
                }

                if (index !== -1) {
                    this.upsertCampaign({
                        ...this.campaigns[index],
                        ...mergedUpdate,
                    });
                }

                if (this.viewingCampaign && Number(this.viewingCampaign.id) === id) {
                    this.viewingCampaign = {
                        ...this.viewingCampaign,
                        ...mergedUpdate,
                    };
                }
            }
        },

        flashRemoteDeletePulse(batchId) {
            const id = Number(batchId);

            if (!Number.isInteger(id) || id <= 0) {
                return;
            }

            this.remoteDeletePulseIds = {
                ...this.remoteDeletePulseIds,
                [id]: true,
            };

            if (remoteDeletePulseTimers[id]) {
                window.clearTimeout(remoteDeletePulseTimers[id]);
            }

            remoteDeletePulseTimers[id] = window.setTimeout(() => {
                this.clearRemoteDeletePulse(id);
            }, 700);
        },

        clearRemoteDeletePulse(batchId) {
            const id = Number(batchId);

            if (remoteDeletePulseTimers[id]) {
                window.clearTimeout(remoteDeletePulseTimers[id]);
                delete remoteDeletePulseTimers[id];
            }

            if (!this.remoteDeletePulseIds[id]) {
                return;
            }

            const next = { ...this.remoteDeletePulseIds };
            delete next[id];
            this.remoteDeletePulseIds = next;
        },

        progressParts(batch) {
            const links = Math.max(0, Number(batch.total_links) || 0);
            const domains = Math.max(1, Number(batch.total_domains) || 1);
            const total = Math.max(
                0,
                Number(batch.delivery_total) || 0,
            );
            const completed = Math.max(0, Number(batch.success_count) || 0);
            const failed = Math.max(0, Number(batch.failed_count) || 0);
            const remaining = Math.max(
                0,
                Number(batch.remaining_count ?? (total - (Number(batch.processed_count) || 0))),
            );

            return { total, completed, failed, remaining };
        },

        progressPercent(batch) {
            const { total, completed, failed } = this.progressParts(batch);

            if (total === 0) {
                return 0;
            }

            // Percent of deliveries finished (success + fail), capped for bad legacy rows.
            const finished = completed + failed;

            return Math.min(100, Math.max(0, Math.round((finished / total) * 100)));
        },

        progressWidths(batch) {
            const { total, completed, failed, remaining } = this.progressParts(batch);

            if (total === 0) {
                return { completed: 0, remaining: 100, failed: 0 };
            }

            const rawCompleted = (completed / total) * 100;
            const rawFailed = (failed / total) * 100;
            const rawRemaining = (remaining / total) * 100;
            const sum = rawCompleted + rawFailed + rawRemaining;

            if (sum <= 100 || sum === 0) {
                return {
                    completed: Math.min(100, Math.max(0, rawCompleted)),
                    remaining: Math.min(100, Math.max(0, rawRemaining)),
                    failed: Math.min(100, Math.max(0, rawFailed)),
                };
            }

            // Normalize when counters temporarily exceed delivery_total.
            return {
                completed: (rawCompleted / sum) * 100,
                remaining: (rawRemaining / sum) * 100,
                failed: (rawFailed / sum) * 100,
            };
        },

        progressLabel(batch) {
            const { completed, remaining, failed } = this.progressParts(batch);

            return `${completed} completed, ${remaining} queued, ${failed} failed`;
        },

        drawerProgressPercent(batch) {
            if (batch?.has_active_deletion_work && batch.deletion_progress) {
                const total = Number(batch.deletion_progress.sites_total || 0);
                const done = Number(batch.deletion_progress.sites_done || 0);

                if (total === 0) {
                    return 0;
                }

                return Math.min(100, Math.max(0, Math.round((done / total) * 100)));
            }

            return this.progressPercent(batch);
        },

        drawerProgressWidths(batch) {
            if (batch?.has_active_deletion_work && batch.deletion_progress) {
                const total = Number(batch.deletion_progress.sites_total || 0);
                const done = Number(batch.deletion_progress.sites_done || 0);
                const failed = Number(batch.deletion_progress.failed || 0);
                const left = Math.max(0, Number(batch.deletion_progress.sites_left || 0) - failed);

                if (total === 0) {
                    return { completed: 0, remaining: 100, failed: 0 };
                }

                return {
                    completed: Math.min(100, Math.max(0, (done / total) * 100)),
                    remaining: Math.min(100, Math.max(0, (left / total) * 100)),
                    failed: Math.min(100, Math.max(0, (failed / total) * 100)),
                };
            }

            return this.progressWidths(batch);
        },

        drawerProgressLabel(batch) {
            if (batch?.has_active_deletion_work && batch.deletion_progress) {
                const done = Number(batch.deletion_progress.sites_done || 0);
                const left = Number(batch.deletion_progress.sites_left || 0);

                return `${done} sites done, ${left} left`;
            }

            return this.progressLabel(batch);
        },

        statusKey(status) {
            return String(status || '')
                .toLowerCase()
                .replace(/[^a-z0-9]+/g, '-')
                .replace(/^-|-$/g, '');
        },

        analysisUrl(batch) {
            if (!batch?.id) {
                return '#';
            }

            return `${this.analysisUrlBase}/${batch.id}/analysis`;
        },

        toggleProgress(id) {
            this.expandedProgressId = this.expandedProgressId === id ? null : id;
        },

        async openView(batch) {
            returnFocus = document.activeElement;
            this.viewingCampaign = batch;
            this.viewingError = '';
            this.$refs.detailDrawer.showModal();
            await this.refreshView();
        },

        async refreshView() {
            if (!this.viewingCampaign?.id) {
                return;
            }

            const batchId = this.viewingCampaign.id;
            this.viewingError = '';
            this.viewingLoading = true;

            const result = await this.request(`${this.showUrl}/${batchId}`, {
                headers: {
                    Accept: 'application/json',
                },
            });

            // Drawer may have been closed while the request was in flight.
            if (!this.viewingCampaign || this.viewingCampaign.id !== batchId) {
                return;
            }

            this.viewingLoading = false;

            if (!result) {
                this.viewingError = 'Could not refresh campaign details.';

                return;
            }

            const { response, data } = result;

            if (!response.ok || !data.campaign) {
                this.viewingError = data.message || 'Could not refresh campaign details.';

                return;
            }

            this.viewingCampaign = data.campaign;

            // Keep the directory row in sync with the freshest counters.
            const index = this.campaigns.findIndex((item) => item.id === data.campaign.id);

            if (index !== -1) {
                this.campaigns.splice(index, 1, data.campaign);
            }
        },

        closeView() {
            this.$refs.detailDrawer.close();
            this.viewingCampaign = null;
            this.viewingLoading = false;
            this.viewingError = '';
            this.restoreFocus();
        },

        remove(batch) {
            if (this.loading || this.deletingId !== null || batch.deletion_status === 'deleting_remote') {
                return;
            }

            returnFocus = document.activeElement;
            this.deleteTarget = batch;
            this.deleteError = '';
            this.deleteMode = batch.has_distributed_links && batch.completed_at ? 'remote' : 'local';
            this.$refs.deleteDialog.showModal();
            this.$nextTick(() => this.$refs.cancelDelete?.focus());
        },

        closeDelete() {
            if (this.deletingId !== null) {
                return;
            }

            this.$refs.deleteDialog.close();
            this.deleteTarget = null;
            this.deleteError = '';
            this.deleteMode = 'local';
            this.restoreFocus();
        },

        displayStatus(batch) {
            if (batch.deletion_status === 'deleting_remote') {
                return 'Deleting remotes';
            }

            if (batch.deletion_status === 'remote_failed') {
                return 'Remote delete failed';
            }

            if (batch.deletion_status === 'removing_domains') {
                return 'Removing domains';
            }

            if (batch.deletion_status === 'removing_domains_failed') {
                return 'Domain removal failed';
            }

            if (batch.deletion_status === 'removing_links') {
                return 'Removing links';
            }

            if (batch.deletion_status === 'removing_links_failed') {
                return 'Link removal failed';
            }

            if (batch.deletion_status === 'updating_links') {
                return 'Updating links';
            }

            if (batch.deletion_status === 'updating_links_failed') {
                return 'Link update failed';
            }

            return batch.status;
        },

        remoteDeleteStallHint(batch) {
            if (batch.deletion_status !== 'deleting_remote' || !batch.remote_delete?.domains?.length) {
                return '';
            }

            const startedAt = remoteDeleteWatchStartedAt[batch.id];

            if (!startedAt || (Date.now() - startedAt) < 120000) {
                return '';
            }

            const stalled = batch.remote_delete.domains.every(
                (domain) => domain.status === 'pending' && Number(domain.attempts || 0) === 0,
            );

            return stalled ? 'Queue may be idle — check workers. You can cancel remote deletion.' : '';
        },

        upsertCampaign(batch) {
            const index = this.campaigns.findIndex((item) => item.id === batch.id);

            if (index === -1) {
                this.campaigns.unshift(batch);
            } else {
                this.campaigns.splice(index, 1, batch);
            }

            if (
                batch.deletion_status === 'deleting_remote'
                || batch.deletion_status === 'remote_failed'
                || batch.deletion_status === 'removing_domains'
                || batch.deletion_status === 'removing_domains_failed'
                || batch.deletion_status === 'removing_links'
                || batch.deletion_status === 'removing_links_failed'
                || batch.deletion_status === 'updating_links'
                || batch.deletion_status === 'updating_links_failed'
            ) {
                if (!remoteDeleteWatchStartedAt[batch.id]) {
                    remoteDeleteWatchStartedAt[batch.id] = Date.now();
                }
            } else {
                delete remoteDeleteWatchStartedAt[batch.id];
            }
        },

        async confirmDelete() {
            if (!this.deleteTarget || this.deletingId !== null) {
                return;
            }

            if (this.deleteMode === 'remote' && !this.deleteTarget.completed_at) {
                this.deleteError = 'Wait for distribution to finish before deleting from remote sites.';

                return;
            }

            const batch = this.deleteTarget;
            this.deletingId = batch.id;
            this.deleteError = '';

            try {
                const result = await this.request(`${this.destroyUrl}/${batch.id}`, {
                    method: 'DELETE',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ mode: this.deleteMode }),
                });

                if (!result) {
                    return;
                }

                if (!result.response.ok) {
                    this.deleteError = result.data.message || 'Unable to delete this campaign. Try again.';
                    if (result.data.campaign) {
                        this.upsertCampaign(result.data.campaign);
                    }
                    this.deletingId = null;

                    return;
                }

                this.deletingId = null;

                if (result.data.campaign) {
                    this.upsertCampaign(result.data.campaign);
                    this.closeDelete();
                    this.announcement = result.data.message || 'Remote deletion started.';
                    this.$store.toast.show(result.data.message || 'Remote deletion started.', 'success');

                    return;
                }

                this.campaigns = this.campaigns.filter((item) => item.id !== batch.id);
                this.page = Math.min(this.page, this.pageCount);
                this.closeDelete();
                this.announcement = `${batch.name} deleted.`;
                this.$store.toast.show(result.data.message || 'Campaign deleted.', 'success');
            } catch (error) {
                this.deleteError = 'Unable to delete. Check your connection and try again.';
                this.deletingId = null;
            }
        },

        async retryFailedBatch(batch) {
            if (this.retryBusyId !== null || !batch?.can_retry_failed) {
                return;
            }

            if (!window.confirm(`Retry failed domains for ${batch.name}?`)) {
                return;
            }

            this.retryBusyId = batch.id;

            try {
                const result = await this.request(`${this.destroyUrl}/${batch.id}/retry-failed`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: '{}',
                });

                if (!result) {
                    return;
                }

                if (!result.response.ok) {
                    this.$store.toast.show(result.data.message || 'Unable to retry failed domains.', 'error');

                    if (result.data.campaign) {
                        this.upsertCampaign(result.data.campaign);
                    }

                    return;
                }

                if (result.data.campaign) {
                    this.upsertCampaign(result.data.campaign);
                }

                const toastType = result.data.type === 'warning' ? 'warning' : 'success';
                this.$store.toast.show(result.data.message || 'Retry queued.', toastType);
            } finally {
                this.retryBusyId = null;
            }
        },

        async pauseBatch(batch) {
            if (this.pauseBusyId !== null || !batch?.can_pause) {
                return;
            }

            this.pauseBusyId = batch.id;

            try {
                const result = await this.request(`${this.destroyUrl}/${batch.id}/pause`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: '{}',
                });

                if (!result) {
                    return;
                }

                if (!result.response.ok) {
                    this.$store.toast.show(result.data.message || 'Unable to pause distribution.', 'error');

                    if (result.data.campaign) {
                        this.upsertCampaign(result.data.campaign);
                    }

                    return;
                }

                if (result.data.campaign) {
                    this.upsertCampaign(result.data.campaign);
                }

                this.$store.toast.show(result.data.message || 'Distribution paused.', 'success');
            } finally {
                this.pauseBusyId = null;
            }
        },

        async resumeBatch(batch) {
            if (this.pauseBusyId !== null || !batch?.can_resume) {
                return;
            }

            this.pauseBusyId = batch.id;

            try {
                const result = await this.request(`${this.destroyUrl}/${batch.id}/resume`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: '{}',
                });

                if (!result) {
                    return;
                }

                if (!result.response.ok) {
                    this.$store.toast.show(result.data.message || 'Unable to resume distribution.', 'error');

                    if (result.data.campaign) {
                        this.upsertCampaign(result.data.campaign);
                    }

                    return;
                }

                if (result.data.campaign) {
                    this.upsertCampaign(result.data.campaign);
                }

                this.$store.toast.show(result.data.message || 'Distribution resumed.', 'success');
            } finally {
                this.pauseBusyId = null;
            }
        },

        async cancelRemoteDelete(batch) {
            if (this.remoteDeleteBusyId !== null) {
                return;
            }

            this.remoteDeleteBusyId = batch.id;

            try {
                const result = await this.request(`${this.destroyUrl}/${batch.id}/cancel-remote-delete`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: '{}',
                });

                if (!result) {
                    return;
                }

                if (!result.response.ok) {
                    this.$store.toast.show(result.data.message || 'Unable to cancel remote deletion.', 'error');

                    return;
                }

                if (result.data.campaign) {
                    this.upsertCampaign(result.data.campaign);
                }

                this.$store.toast.show(result.data.message || 'Remote deletion cancelled.', 'success');
            } finally {
                this.remoteDeleteBusyId = null;
            }
        },

        async retryRemoteDelete(batch) {
            if (this.remoteDeleteBusyId !== null) {
                return;
            }

            this.remoteDeleteBusyId = batch.id;

            try {
                const result = await this.request(`${this.destroyUrl}/${batch.id}/retry-remote-delete`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: '{}',
                });

                if (!result) {
                    return;
                }

                if (!result.response.ok) {
                    this.$store.toast.show(result.data.message || 'Unable to retry remote deletion.', 'error');

                    return;
                }

                if (result.data.campaign) {
                    this.upsertCampaign(result.data.campaign);
                }

                this.$store.toast.show(result.data.message || 'Remote delete retry queued.', 'success');
            } finally {
                this.remoteDeleteBusyId = null;
            }
        },

        connectionClass(domain) {
            if (domain.connection === 'connected') {
                return 'bg-green-100 dark:bg-success-soft text-green-800 dark:text-success';
            }

            if (['invalid', 'unconfirmed', 'unreachable'].includes(domain.connection)) {
                return 'bg-red-50 dark:bg-danger-soft text-red-800 dark:text-danger';
            }

            return 'bg-neutral-100 dark:bg-raised text-ink-soft';
        },

        async request(url, options) {
            const token = decodeURIComponent(document.cookie.split('; ').find((row) => row.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
            const response = await fetch(url, {
                credentials: 'same-origin',
                redirect: 'manual',
                ...options,
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': token,
                    ...options.headers,
                },
            });

            if (response.type === 'opaqueredirect' || response.status === 0 || response.status === 401) {
                window.location.assign(this.loginUrl);

                return null;
            }

            const data = await response.json().catch(() => ({ message: 'Something went wrong. Try again.' }));

            if (data.redirect) {
                window.location.assign(data.redirect);

                return null;
            }

            return { response, data };
        },

        async submit() {
            if (this.loading) {
                return;
            }

            this.submitted = true;

            const step1Valid = this.validateStep1();
            const step2Valid = this.validateStep2();
            const step3Valid = this.validateStep3();

            if (!step1Valid || !step2Valid || !step3Valid) {
                this.step = !step1Valid ? 1 : (!step2Valid ? 2 : 3);

                return;
            }

            this.loading = true;
            this.formError = '';

            try {
                const result = await this.request(this.storeUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        name: this.name.trim(),
                        chunksize: Number(this.chunksize),
                        links_per_site: Number(this.linksPerSite),
                        description: this.description.trim(),
                        domain_ids: this.selectedDomainIds,
                        keywords: this.keywords,
                        urls: this.urls,
                    }),
                });

                if (!result) {
                    return;
                }

                const { response, data } = result;

                if (response.ok && data.campaign) {
                    this.campaigns.unshift(data.campaign);
                    this.page = 1;
                    this.highlight(data.campaign.id);
                    this.announcement = data.message || 'Campaign created.';
                    this.loading = false;
                    this.requestClose();
                    this.$store.toast.show(data.message || 'Campaign created.', 'success');

                    return;
                }

                if (response.status === 422 && data.errors) {
                    this.errors = {
                        ...emptyErrors(),
                        name: data.errors.name?.[0] ?? '',
                        chunksize: data.errors.chunksize?.[0] ?? '',
                        links_per_site: data.errors.links_per_site?.[0] ?? '',
                        description: data.errors.description?.[0] ?? '',
                        domain_ids: data.errors.domain_ids?.[0] ?? '',
                        keywords: data.errors.keywords?.[0] ?? '',
                        urls: data.errors.urls?.[0] ?? '',
                    };

                    if (this.errors.name || this.errors.chunksize || this.errors.links_per_site || this.errors.description) {
                        this.step = 1;
                    } else if (this.errors.domain_ids) {
                        this.step = 2;
                    } else {
                        this.step = 3;
                    }

                    this.formError = data.message || '';
                    this.loading = false;

                    return;
                }

                this.formError = data.message || 'Unable to create this campaign. Try again.';
                this.loading = false;
            } catch (error) {
                this.formError = 'Unable to create this campaign. Try again.';
                this.loading = false;
            }
        },

        highlight(id) {
            this.highlightedId = id;
            window.clearTimeout(highlightTimer);
            highlightTimer = window.setTimeout(() => {
                if (this.highlightedId === id) {
                    this.highlightedId = null;
                }
            }, 2400);
        },

        destroy() {
            this.liveResync?.destroy();
            this.liveResync = null;
            this.leaveBatchProgress();
        },
    };
}

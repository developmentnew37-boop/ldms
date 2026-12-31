import { attemptLabel, domainOwner, lastErrorText, nextAttemptText as domainNextAttemptText } from '../domains/domain-table.js';
import createLiveResync, { createTrailingThrottle } from '../live-resync.js';

const emptyErrors = () => ({ name: '', apiKey: '', categoryId: '', groupId: '', notes: '' });
const emptyMeta = () => ({
    current_page: 1,
    last_page: 1,
    per_page: 50,
    total: 0,
    from: null,
    to: null,
    unfiltered_total: 0,
});
const emptySummary = () => ({ connected: 0, checking: 0, attention: 0, hostPressure: 0 });
const emptyTransferMeta = () => ({
    current_page: 1,
    last_page: 1,
    per_page: 50,
    total: 0,
    from: null,
    to: null,
});
const emptyTransferErrors = () => ({ categoryId: '', groupId: '', domainIds: '', names: '' });


export default function domainWorkspace() {
    let returnFocus = null;
    let highlightTimer;

    return {
        domains: [],
        categoryOptions: [],
        groupOptions: [],
        search: '',
        connection: 'all',
        categoryFilter: 'all',
        groupFilter: 'all',
        sortKey: 'newest',
        sortDirection: 'asc',
        page: 1,
        pageSize: 50,
        meta: emptyMeta(),
        summaryCounts: emptySummary(),
        pendingIds: [],
        listLoading: false,
        listRequestId: 0,
        listAbortController: null,
        name: '',
        apiKey: '',
        showKey: false,
        categoryId: '',
        groupId: '',
        notes: '',
        originalName: '',
        originalApiKey: '',
        originalCategoryId: '',
        originalGroupId: '',
        originalNotes: '',
        editingId: null,
        loading: false,
        submitted: false,
        errors: emptyErrors(),
        formError: '',
        discardChanges: false,
        deleteTarget: null,
        deletingId: null,
        deleteError: '',
        highlightedId: null,
        announcement: '',
        clock: Date.now(),
        clockTimer: null,
        retryingId: null,
        inspectBusy: false,
        inspectTogglingId: null,
        botsOnlyBusy: false,
        botsOnlyTogglingId: null,
        selectedDomainIds: [],
        bulkRetrying: false,
        authUserId: null,
        listenAsAdmin: false,
        domainChannel: null,
        liveResync: null,
        scheduleSilentReload: null,
        loginUrl: '/login',
        listUrl: '/admin/wp-domains',
        destroyUrl: '/admin/wp-domains',
        bulkRetryUrl: '/admin/wp-domains/bulk-retry',
        recheckMatchingUrl: '/admin/wp-domains/recheck-matching',
        inspectUrl: '/admin/wp-domains/inspect',
        rowTooltip: { open: false, label: '', left: 0, top: 0 },
        botsOnlyUrl: '/admin/wp-domains/bots-only',
        importUrl: '/admin/wp-domains/import',
        importsUrl: '/admin/wp-domains/imports',
        imports: [],
        importFile: null,
        importFileName: '',
        importing: false,
        importErrors: { file: '' },
        importFormError: '',
        importDeleteTarget: null,
        deletingImportId: null,
        importDeleteError: '',
        transferUrl: '/admin/wp-domains/transfer-category',
        transferGroupUrl: '/admin/wp-domains/transfer-group',
        transferOptionsUrl: '/admin/wp-domains/transfer-options',
        transferTargetType: 'category',
        transferMethod: 'select',
        transferCategoryId: '',
        transferGroupId: '',
        transferSearch: '',
        transferNamesText: '',
        transferSelected: {},
        transferOptions: [],
        transferOptionsMeta: emptyTransferMeta(),
        transferOptionsPage: 1,
        transferOptionsLoading: false,
        transferOptionsRequestId: 0,
        transferring: false,
        transferErrors: emptyTransferErrors(),
        transferFormError: '',
        transferNotFound: [],

        init() {
            this.domains = JSON.parse(this.$el.dataset.domains || '[]');
            this.meta = { ...emptyMeta(), ...JSON.parse(this.$el.dataset.meta || '{}') };
            this.summaryCounts = { ...emptySummary(), ...JSON.parse(this.$el.dataset.summary || '{}') };
            this.pendingIds = JSON.parse(this.$el.dataset.pendingIds || '[]').map((id) => Number(id));
            this.imports = JSON.parse(this.$el.dataset.imports || '[]');
            this.categoryOptions = JSON.parse(this.$el.dataset.categories || '[]');
            this.groupOptions = JSON.parse(this.$el.dataset.groups || '[]');
            this.loginUrl = this.$el.dataset.login || '/login';
            this.listUrl = this.$el.dataset.list || '/admin/wp-domains';
            this.destroyUrl = this.$el.dataset.destroy || '/admin/wp-domains';
            this.bulkRetryUrl = this.$el.dataset.bulkRetry || '/admin/wp-domains/bulk-retry';
            this.recheckMatchingUrl = this.$el.dataset.recheckMatching || '/admin/wp-domains/recheck-matching';
            this.inspectUrl = this.$el.dataset.inspect || '/admin/wp-domains/inspect';
            this.botsOnlyUrl = this.$el.dataset.botsOnly || '/admin/wp-domains/bots-only';
            this.importUrl = this.$el.dataset.import || '/admin/wp-domains/import';
            this.importsUrl = this.$el.dataset.importsUrl || '/admin/wp-domains/imports';
            this.transferUrl = this.$el.dataset.transfer || '/admin/wp-domains/transfer-category';
            this.transferGroupUrl = this.$el.dataset.transferGroup || '/admin/wp-domains/transfer-group';
            this.transferOptionsUrl = this.$el.dataset.transferOptions || '/admin/wp-domains/transfer-options';
            this.authUserId = Number(this.$el.dataset.authUserId || 0) || null;
            this.listenAsAdmin = this.$el.dataset.listenAsAdmin === 'true' || this.$el.dataset.listenAsAdmin === '1';
            this.page = this.meta.current_page || 1;
            this.pageSize = this.meta.per_page || 50;
            this.transferTargetType = 'category';
            this.transferCategoryId = '';
            this.transferGroupId = '';

            for (const field of ['name', 'apiKey', 'categoryId', 'groupId', 'notes']) {
                this.$watch(field, () => {
                    if (this.submitted) {
                        this.validate();
                    }
                });
            }

            this.scheduleSilentReload = createTrailingThrottle(() => {
                this.fetchDomains({ silent: true });
            }, 3000);
            this.subscribeDomainConnections();
            this.startLiveResync();
            this.clockTimer = setInterval(() => {
                this.clock = Date.now();
            }, 1000);
        },

        get filteredDomains() {
            return this.domains;
        },

        get visibleDomains() {
            return this.domains;
        },

        get pageDomainIds() {
            return this.domains.map((domain) => Number(domain.id)).filter((id) => Number.isFinite(id));
        },

        get transferSelectedIds() {
            return Object.keys(this.transferSelected).map((id) => Number(id)).filter((id) => Number.isFinite(id));
        },

        get transferPastedNames() {
            return this.transferNamesText
                .split(/\r?\n/)
                .map((line) => line.trim())
                .filter((line) => line !== '');
        },

        get transferReadyCount() {
            if (this.transferMethod === 'paste') {
                return this.transferPastedNames.length;
            }

            return this.transferSelectedIds.length;
        },

        get transferSelectedCountLabel() {
            const count = this.transferReadyCount;

            return count === 1 ? '1 ready' : `${count} ready`;
        },

        get pageCount() {
            return Math.max(1, this.meta.last_page || 1);
        },

        get resultStart() {
            return this.meta.from ?? 0;
        },

        get resultEnd() {
            return this.meta.to ?? 0;
        },

        get dirty() {
            return this.name !== this.originalName
                || this.apiKey !== this.originalApiKey
                || this.categoryId !== this.originalCategoryId
                || this.groupId !== this.originalGroupId
                || this.notes !== this.originalNotes;
        },

        get heading() {
            return this.editingId === null ? 'New domain' : 'Edit domain';
        },

        get label() {
            return this.loading ? 'Saving…' : this.editingId === null ? 'Create domain' : 'Save changes';
        },

        owner: domainOwner,
        attemptLabel,
        lastErrorText,

        nextAttemptText(domain) {
            return domainNextAttemptText(domain, this.clock) || '—';
        },

        applyListPayload(data) {
            this.domains = data.domains || [];
            this.meta = { ...emptyMeta(), ...(data.meta || {}) };
            this.summaryCounts = { ...emptySummary(), ...(data.summary || {}) };
            this.pendingIds = (data.pending_ids || []).map((id) => Number(id));
            this.page = this.meta.current_page || this.page;
            this.pageSize = this.meta.per_page || this.pageSize;
        },

        async fetchDomains({ silent = false, applyIf = null } = {}) {
            const requestId = ++this.listRequestId;
            this.listAbortController?.abort();
            this.listAbortController = new AbortController();

            if (! silent) {
                this.listLoading = true;
            }

            const params = new URLSearchParams({
                page: String(this.page),
                per_page: String(this.pageSize),
                q: this.search,
                connection: this.connection,
                sort: this.sortKey,
                direction: this.sortDirection,
            });

            if (this.categoryFilter !== 'all') {
                params.set('category_id', String(this.categoryFilter));
            }

            if (this.groupFilter !== 'all') {
                params.set('group_id', String(this.groupFilter));
            }

            try {
                const result = await this.request(`${this.listUrl}?${params}`, {
                    method: 'GET',
                    signal: this.listAbortController.signal,
                });

                if (requestId !== this.listRequestId) {
                    return false;
                }

                if (!result?.response.ok) {
                    this.announcement = result?.data?.message || 'Unable to load domains. Try again.';

                    return false;
                }

                if (typeof applyIf === 'function' && ! applyIf()) {
                    return false;
                }

                this.applyListPayload(result.data);

                return true;
            } catch (error) {
                if (error?.name === 'AbortError') {
                    return false;
                }

                if (requestId === this.listRequestId) {
                    this.announcement = 'Unable to load domains. Check your connection and try again.';
                }

                return false;
            } finally {
                if (requestId === this.listRequestId) {
                    this.listLoading = false;
                }
            }
        },

        async changePage(nextPage) {
            this.page = nextPage;
            await this.fetchDomains();
        },

        async changePageSize(size) {
            this.pageSize = Number(size) || 50;
            this.page = 1;
            await this.fetchDomains();
        },

        async onSearchInput(value) {
            this.search = value;
            this.page = 1;
            await this.fetchDomains();
        },

        async onConnectionChange() {
            this.page = 1;
            await this.fetchDomains();
        },

        async onCategoryFilterChange() {
            this.page = 1;
            await this.fetchDomains();
        },

        async onGroupFilterChange() {
            this.page = 1;
            await this.fetchDomains();
        },

        async sortBy(key) {
            this.sortDirection = this.sortKey === key && this.sortDirection === 'asc' ? 'desc' : 'asc';
            this.sortKey = key;
            this.page = 1;
            await this.fetchDomains();
        },

        sortState(key) {
            return this.sortKey !== key ? 'none' : this.sortDirection === 'asc' ? 'ascending' : 'descending';
        },

        async clearFilters() {
            this.search = '';
            this.connection = 'all';
            this.categoryFilter = 'all';
            this.groupFilter = 'all';
            this.page = 1;
            await this.fetchDomains();
        },

        async filterBySummary(connection) {
            this.connection = connection;
            this.page = 1;
            await this.fetchDomains();
        },

        defaultOptionId(options) {
            return String(options.find((item) => item.is_default)?.id ?? options[0]?.id ?? '');
        },

        openCreate() {
            this.openEditor();
        },

        edit(domain) {
            this.openEditor(domain);
        },

        importStatusLabel(status) {
            if (status === 'importing') {
                return 'Importing';
            }

            if (status === 'success') {
                return 'Success';
            }

            if (status === 'failed') {
                return 'Failed';
            }

            return status;
        },

        importCreatedLabel(value) {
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
                hour: 'numeric',
                minute: '2-digit',
            }).format(date);
        },

        openImport() {
            if (this.importing || this.deletingImportId !== null) {
                return;
            }

            returnFocus = document.activeElement;
            this.importFile = null;
            this.importFileName = '';
            this.importErrors = { file: '' };
            this.importFormError = '';

            if (this.$refs.importFileInput) {
                this.$refs.importFileInput.value = '';
            }

            this.openAnimatedDialog(this.$refs.importDrawer);
            this.$nextTick(() => this.$refs.importFileInput?.focus());
        },

        openTransfer() {
            if (this.transferring) {
                return;
            }

            returnFocus = document.activeElement;
            this.resetTransferForm();
            this.openAnimatedDialog(this.$refs.transferDrawer);
            this.$nextTick(() => this.$refs.transferCategoryInput?.focus());
            this.fetchTransferOptions();
        },

        async closeTransfer() {
            if (this.transferring) {
                return;
            }

            await this.closeAnimatedDialog(this.$refs.transferDrawer);
            this.resetTransferForm();
            this.restoreFocus();
        },

        prefersReducedMotion() {
            return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        },

        openAnimatedDialog(dialog) {
            if (!dialog) {
                return;
            }

            dialog.classList.remove('is-closing');
            delete dialog.dataset.closing;
            dialog.showModal();
        },

        async closeAnimatedDialog(dialog) {
            if (!dialog?.open) {
                return;
            }

            if (dialog.dataset.closing === '1') {
                return;
            }

            if (this.prefersReducedMotion()) {
                dialog.classList.remove('is-closing');
                delete dialog.dataset.closing;
                dialog.close();

                return;
            }

            dialog.dataset.closing = '1';
            dialog.classList.add('is-closing');

            await new Promise((resolve) => {
                let settled = false;

                const finish = () => {
                    if (settled) {
                        return;
                    }

                    settled = true;
                    dialog.removeEventListener('animationend', onEnd);
                    resolve();
                };

                const onEnd = (event) => {
                    if (event.target !== dialog) {
                        return;
                    }

                    finish();
                };

                dialog.addEventListener('animationend', onEnd);
                window.setTimeout(finish, 320);
            });

            dialog.classList.remove('is-closing');
            delete dialog.dataset.closing;

            if (dialog.open) {
                dialog.close();
            }
        },

        resetTransferForm() {
            this.transferTargetType = 'category';
            this.transferMethod = 'select';
            this.transferCategoryId = '';
            this.transferGroupId = '';
            this.transferSearch = '';
            this.transferNamesText = '';
            this.transferSelected = {};
            this.transferOptions = [];
            this.transferOptionsMeta = emptyTransferMeta();
            this.transferOptionsPage = 1;
            this.transferErrors = emptyTransferErrors();
            this.transferFormError = '';
            this.transferNotFound = [];
        },

        setTransferTargetType(type) {
            if (this.transferring || (type !== 'category' && type !== 'group')) {
                return;
            }

            this.transferTargetType = type;
            this.transferErrors = emptyTransferErrors();
            this.transferFormError = '';

            if (type === 'category') {
                this.transferGroupId = '';
            } else {
                this.transferCategoryId = '';
            }
        },

        isTransferSelected(id) {
            return Boolean(this.transferSelected[String(id)]);
        },

        toggleTransferSelection(option) {
            const key = String(option.id);

            if (this.transferSelected[key]) {
                const next = { ...this.transferSelected };
                delete next[key];
                this.transferSelected = next;

                return;
            }

            this.transferSelected = {
                ...this.transferSelected,
                [key]: option.name,
            };
        },

        selectAllTransferPage() {
            const next = { ...this.transferSelected };

            for (const option of this.transferOptions) {
                next[String(option.id)] = option.name;
            }

            this.transferSelected = next;
        },

        resetTransferSelection() {
            this.transferSelected = {};
        },

        clearTransferPaste() {
            this.transferNamesText = '';
        },

        onTransferSearchInput(value) {
            this.transferSearch = value;
            this.transferOptionsPage = 1;
            this.fetchTransferOptions();
        },

        changeTransferOptionsPage(page) {
            this.transferOptionsPage = Math.max(1, page);
            this.fetchTransferOptions();
        },

        async fetchTransferOptions() {
            const requestId = ++this.transferOptionsRequestId;
            this.transferOptionsLoading = true;

            try {
                const params = new URLSearchParams({
                    page: String(this.transferOptionsPage),
                    per_page: '50',
                });

                if (this.transferSearch.trim() !== '') {
                    params.set('q', this.transferSearch.trim());
                }

                const result = await this.request(`${this.transferOptionsUrl}?${params}`, { method: 'GET' });

                if (!result || requestId !== this.transferOptionsRequestId) {
                    return;
                }

                const { response, data } = result;

                if (response.ok) {
                    this.transferOptions = data.domains || [];
                    this.transferOptionsMeta = { ...emptyTransferMeta(), ...(data.meta || {}) };
                    this.transferOptionsPage = this.transferOptionsMeta.current_page || 1;
                }
            } catch {
                if (requestId === this.transferOptionsRequestId) {
                    this.transferFormError = 'Unable to load domains. Try again.';
                }
            } finally {
                if (requestId === this.transferOptionsRequestId) {
                    this.transferOptionsLoading = false;
                }
            }
        },

        async submitTransfer() {
            if (this.transferring) {
                return;
            }

            this.transferErrors = emptyTransferErrors();
            this.transferFormError = '';
            this.transferNotFound = [];

            const usingGroup = this.transferTargetType === 'group';
            const usingPaste = this.transferMethod === 'paste';
            const domainIds = usingPaste ? [] : this.transferSelectedIds;
            const names = usingPaste ? this.transferPastedNames : [];
            const hasDomains = usingPaste ? names.length > 0 : domainIds.length > 0;
            const targetId = usingGroup ? this.transferGroupId : this.transferCategoryId;
            const targetLabel = usingGroup ? 'group' : 'category';
            let hasClientError = false;

            if (targetId === '') {
                if (usingGroup) {
                    this.transferErrors.groupId = 'Choose a group.';
                } else {
                    this.transferErrors.categoryId = 'Choose a category.';
                }

                hasClientError = true;
            }

            if (!hasDomains) {
                if (usingPaste) {
                    this.transferErrors.names = 'Paste at least one domain name.';
                } else {
                    this.transferErrors.domainIds = 'Select domains on this page or another page.';
                }

                hasClientError = true;
            }

            if (hasClientError) {
                this.transferFormError = usingPaste
                    ? `Choose a ${targetLabel} and paste domain names.`
                    : `Choose a ${targetLabel} and select domains.`;

                return;
            }

            this.transferring = true;

            const payload = {
                domain_ids: domainIds,
                names,
            };

            if (usingGroup) {
                payload.group_id = Number(this.transferGroupId);
            } else {
                payload.category_id = Number(this.transferCategoryId);
            }

            try {
                const result = await this.request(usingGroup ? this.transferGroupUrl : this.transferUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                });

                if (!result) {
                    return;
                }

                const { response, data } = result;

                if (response.ok) {
                    const transferred = Number(data.transferred ?? 0);
                    const message = data.message || (transferred > 0 ? 'Domains transferred.' : 'No domains transferred.');
                    this.announcement = message;
                    this.transferNotFound = Array.isArray(data.not_found) ? data.not_found : [];
                    this.transferFormError = '';
                    this.$store.toast.show(message, transferred > 0 ? 'success' : 'warning');

                    if (transferred > 0) {
                        if (usingPaste) {
                            this.transferNamesText = '';
                        } else {
                            this.transferSelected = {};
                        }

                        await this.fetchDomains({ silent: true });
                        this.fetchTransferOptions();
                    }

                    if (transferred > 0 && this.transferNotFound.length === 0) {
                        this.transferring = false;
                        this.closeTransfer();
                    }
                } else {
                    this.transferErrors = {
                        categoryId: data.errors?.category_id?.[0] ?? '',
                        groupId: data.errors?.group_id?.[0] ?? '',
                        domainIds: data.errors?.domain_ids?.[0] ?? '',
                        names: data.errors?.names?.[0] ?? '',
                    };
                    this.transferFormError = data.message || 'Unable to transfer domains. Try again.';
                }
            } catch {
                this.transferFormError = 'Unable to transfer. Check your connection and try again.';
            } finally {
                this.transferring = false;
            }
        },

        async closeImport() {
            if (this.importing) {
                return;
            }

            await this.closeAnimatedDialog(this.$refs.importDrawer);
            this.importFile = null;
            this.importFileName = '';
            this.importErrors = { file: '' };
            this.importFormError = '';
            this.restoreFocus();
        },

        onImportFileChange(event) {
            const file = event.target.files?.[0] ?? null;
            this.importFile = file;
            this.importFileName = file?.name ?? '';
            this.importErrors = { file: '' };
            this.importFormError = '';
        },

        async submitImport() {
            if (this.importing) {
                return;
            }

            if (!this.importFile) {
                this.importErrors = { file: 'Choose an Excel file.' };

                return;
            }

            this.importing = true;
            this.importErrors = { file: '' };
            this.importFormError = '';

            try {
                const body = new FormData();
                body.append('file', this.importFile);

                const result = await this.request(this.importUrl, { method: 'POST', body });

                if (!result) {
                    return;
                }

                const { response, data } = result;

                if (response.ok && data.import) {
                    const index = this.imports.findIndex((item) => item.id === data.import.id);

                    if (index === -1) {
                        this.imports.unshift(data.import);
                    } else {
                        this.imports.splice(index, 1, data.import);
                    }

                    this.importing = false;
                    this.closeImport();
                    this.announcement = data.message || 'Import queued.';
                } else {
                    this.importErrors = {
                        file: data.errors?.file?.[0] ?? '',
                    };
                    this.importFormError = data.message || 'Unable to queue this import. Try again.';
                }
            } catch {
                this.importFormError = 'Unable to upload. Check your connection and try again.';
            } finally {
                this.importing = false;
            }
        },

        removeImport(item) {
            if (this.importing || this.deletingImportId !== null) {
                return;
            }

            returnFocus = document.activeElement;
            this.importDeleteTarget = item;
            this.importDeleteError = '';
            this.$refs.importDeleteDialog.showModal();
            this.$nextTick(() => this.$refs.cancelImportDelete.focus());
        },

        closeImportDelete() {
            if (this.deletingImportId !== null) {
                return;
            }

            this.$refs.importDeleteDialog.close();
            this.importDeleteTarget = null;
            this.restoreFocus();
        },

        async confirmImportDelete() {
            if (!this.importDeleteTarget || this.deletingImportId !== null) {
                return;
            }

            const item = this.importDeleteTarget;
            this.deletingImportId = item.id;
            this.importDeleteError = '';

            try {
                const result = await this.request(`${this.importsUrl}/${item.id}`, { method: 'DELETE' });

                if (!result) {
                    return;
                }

                if (!result.response.ok) {
                    this.importDeleteError = result.data.message || 'Unable to delete this import. Try again.';

                    return;
                }

                this.imports = this.imports.filter((row) => row.id !== item.id);
                this.deletingImportId = null;
                this.closeImportDelete();
                this.announcement = `${item.filename} deleted.`;
            } catch {
                this.importDeleteError = 'Unable to delete. Check your connection and try again.';
            } finally {
                this.deletingImportId = null;
            }
        },

        openEditor(domain = null) {
            if (this.loading || this.deletingId !== null) {
                return;
            }

            returnFocus = document.activeElement;
            this.editingId = domain?.id ?? null;
            this.name = domain?.name ?? '';
            this.apiKey = '';
            this.showKey = false;
            this.categoryId = domain ? String(domain.category_id) : this.defaultOptionId(this.categoryOptions);
            this.groupId = domain ? String(domain.group_id) : this.defaultOptionId(this.groupOptions);
            this.notes = domain?.notes ?? '';
            this.originalName = this.name;
            this.originalApiKey = '';
            this.originalCategoryId = this.categoryId;
            this.originalGroupId = this.groupId;
            this.originalNotes = this.notes;
            this.errors = emptyErrors();
            this.formError = '';
            this.submitted = false;
            this.discardChanges = false;
            this.openAnimatedDialog(this.$refs.drawer);
            this.$nextTick(() => this.$refs.nameInput.focus());
        },

        requestClose() {
            if (this.loading) {
                return;
            }

            if (this.dirty) {
                this.discardChanges = true;
                this.$nextTick(() => this.$refs.keepEditing.focus());

                return;
            }

            this.closeEditor();
        },

        keepEditing() {
            this.discardChanges = false;
            this.$refs.nameInput.focus();
        },

        async closeEditor() {
            if (this.loading) {
                return;
            }

            await this.closeAnimatedDialog(this.$refs.drawer);
            this.discardChanges = false;
            this.restoreFocus();
        },

        restoreFocus() {
            if (returnFocus?.isConnected) {
                returnFocus.focus();
            } else {
                this.$refs.tableHeading.focus();
            }
        },

        validate() {
            const name = this.name.trim();
            const apiKey = this.apiKey.trim();
            this.errors = {
                name: !name ? 'Enter a domain name.' : Array.from(name).length > 255 ? 'Domain name must be 255 characters or fewer.' : '',
                apiKey: this.editingId === null && !apiKey ? 'Enter an API key.' : Array.from(apiKey).length > 1000 ? 'API key must be 1000 characters or fewer.' : '',
                categoryId: this.categoryId ? '' : 'Choose a category.',
                groupId: this.groupId ? '' : 'Choose a group.',
                notes: Array.from(this.notes.trim()).length > 500 ? 'Notes must be 500 characters or fewer.' : '',
            };

            return !this.errors.name && !this.errors.apiKey && !this.errors.categoryId && !this.errors.groupId && !this.errors.notes;
        },

        focusInvalidField() {
            this.$nextTick(() => {
                const field = this.errors.name ? this.$refs.nameInput
                    : this.errors.apiKey ? this.$refs.apiKeyInput
                        : this.errors.categoryId ? this.$refs.categoryInput
                            : this.errors.groupId ? this.$refs.groupInput
                                : this.$refs.notesInput;
                field.focus();
            });
        },

        async request(url, options = {}) {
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

        async submit(event) {
            if (this.loading || this.discardChanges) {
                return;
            }

            this.submitted = true;

            if (!this.validate()) {
                this.focusInvalidField();

                return;
            }

            this.loading = true;
            this.formError = '';

            try {
                const creating = this.editingId === null;
                const payload = {
                    name: this.name,
                    category_id: Number(this.categoryId),
                    group_id: Number(this.groupId),
                    notes: this.notes,
                };

                if (this.apiKey.trim() !== '') {
                    payload.api_key = this.apiKey;
                }

                const result = await this.request(creating ? event.target.action : `${this.destroyUrl}/${this.editingId}`, creating
                    ? { method: 'POST', body: new FormData(event.target) }
                    : { method: 'PATCH', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });

                if (!result) {
                    return;
                }

                const { response, data } = result;

                if (response.ok && data.domain) {
                    this.loading = false;
                    this.closeEditor();
                    this.announcement = data.message || 'Domain saved.';
                    await this.revealDomain(data.domain);
                } else {
                    this.errors = {
                        name: data.errors?.name?.[0] ?? '',
                        apiKey: data.errors?.api_key?.[0] ?? '',
                        categoryId: data.errors?.category_id?.[0] ?? '',
                        groupId: data.errors?.group_id?.[0] ?? '',
                        notes: data.errors?.notes?.[0] ?? '',
                    };
                    this.formError = data.message || 'Unable to save this domain. Try again.';

                    if (this.errors.name || this.errors.apiKey || this.errors.categoryId || this.errors.groupId || this.errors.notes) {
                        this.focusInvalidField();
                    }
                }
            } catch {
                this.formError = 'Unable to save. Check your connection and try again. Your changes are still here.';
            } finally {
                this.loading = false;
            }
        },

        async revealDomain(domain) {
            this.search = '';
            this.connection = 'all';
            this.sortKey = 'newest';
            this.sortDirection = 'asc';
            this.page = 1;
            await this.fetchDomains();
            this.highlightedId = domain.id;
            clearTimeout(highlightTimer);
            highlightTimer = setTimeout(() => {
                this.highlightedId = null;
            }, 2400);
            this.$nextTick(() => {
                const row = this.$el.querySelector(`[data-domain-row="${domain.id}"]`);
                row?.focus({ preventScroll: true });
                row?.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'instant' });
            });
        },

        remove(domain) {
            if (this.loading || this.deletingId !== null) {
                return;
            }

            returnFocus = document.activeElement;
            this.deleteTarget = domain;
            this.deleteError = '';
            this.$refs.deleteDialog.showModal();
            this.$nextTick(() => this.$refs.cancelDelete.focus());
        },

        closeDelete() {
            if (this.deletingId !== null) {
                return;
            }

            this.$refs.deleteDialog.close();
            this.deleteTarget = null;
            this.restoreFocus();
        },

        async confirmDelete() {
            if (!this.deleteTarget || this.deletingId !== null) {
                return;
            }

            const domain = this.deleteTarget;
            const rowIndex = this.visibleDomains.findIndex((item) => item.id === domain.id);
            this.deletingId = domain.id;
            this.deleteError = '';

            try {
                const result = await this.request(`${this.destroyUrl}/${domain.id}`, { method: 'DELETE' });

                if (!result) {
                    return;
                }

                if (!result.response.ok) {
                    this.deleteError = result.data.message || 'Unable to delete this domain. Try again.';

                    return;
                }

                this.deletingId = null;
                this.closeDelete();
                this.announcement = `${domain.name} deleted.`;
                await this.fetchDomains();

                if (this.domains.length === 0 && this.page > 1) {
                    this.page -= 1;
                    await this.fetchDomains();
                }

                this.$nextTick(() => {
                    const rows = this.visibleDomains;
                    const next = [...rows.slice(rowIndex), ...rows.slice(0, rowIndex).reverse()][0];
                    const action = next ? this.$el.querySelector(`[data-edit-domain="${next.id}"]`) : null;
                    (action || this.$refs.tableHeading).focus();
                });
            } catch {
                this.deleteError = 'Unable to delete. Check your connection and try again.';
            } finally {
                this.deletingId = null;
            }
        },

        toggleDomain(id, checked) {
            const domainId = Number(id);

            if (!Number.isFinite(domainId)) {
                return;
            }

            if (checked) {
                if (!this.selectedDomainIds.includes(domainId)) {
                    this.selectedDomainIds = [...this.selectedDomainIds, domainId];
                }

                return;
            }

            this.selectedDomainIds = this.selectedDomainIds.filter((selectedId) => selectedId !== domainId);
        },

        toggleAllOnPage(checked) {
            const pageIds = this.pageDomainIds;

            if (checked) {
                const selected = new Set(this.selectedDomainIds);

                for (const id of pageIds) {
                    selected.add(id);
                }

                this.selectedDomainIds = [...selected];

                return;
            }

            const pageIdSet = new Set(pageIds);
            this.selectedDomainIds = this.selectedDomainIds.filter((id) => !pageIdSet.has(id));
        },

        clearSelection() {
            this.selectedDomainIds = [];
        },

        showRowTooltip(event, label) {
            const trigger = event.currentTarget;
            const rect = trigger.getBoundingClientRect();
            const left = Math.min(Math.max(rect.left + (rect.width / 2), 72), window.innerWidth - 72);

            this.rowTooltip = {
                open: true,
                label,
                left,
                top: Math.max(rect.top, 36),
            };
        },

        hideRowTooltip() {
            this.rowTooltip = { ...this.rowTooltip, open: false };
        },

        inspectLabel(domain) {
            if (domain.block_inspect === true) {
                return 'Inspect blocked';
            }

            if (domain.block_inspect === false) {
                return 'Inspect allowed';
            }

            return 'Inspect unknown';
        },

        botsOnlyLabel(domain) {
            if (domain.bots_only === true) {
                return 'Bots only';
            }

            if (domain.bots_only === false) {
                return 'All visitors';
            }

            return 'Bots-only unknown';
        },

        async setDomainInspect(domain, blockInspect) {
            if (this.inspectBusy || this.inspectTogglingId !== null || this.listLoading) {
                return;
            }

            const action = blockInspect ? 'block inspect' : 'allow inspect';

            if (!window.confirm((blockInspect ? 'Block' : 'Allow') + ' inspect on ' + domain.name + '?')) {
                return;
            }

            this.inspectTogglingId = domain.id;

            try {
                const result = await this.request(`${this.destroyUrl}/${domain.id}/inspect`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ block_inspect: blockInspect }),
                });

                if (!result) {
                    return;
                }

                if (!result.response.ok || !result.data.domain) {
                    const message = result.data.message || 'Unable to ' + action + ' on this domain.';
                    this.announcement = message;
                    this.$store.toast.show(message, 'error');

                    return;
                }

                const index = this.domains.findIndex((item) => item.id === domain.id);

                if (index !== -1) {
                    this.domains.splice(index, 1, result.data.domain);
                }

                const message = result.data.message || (blockInspect ? 'Block inspect queued.' : 'Allow inspect queued.');
                this.announcement = message;
                this.$store.toast.show(message, 'success');
            } catch {
                this.announcement = 'Unable to update inspect. Check your connection and try again.';
                this.$store.toast.show(this.announcement, 'error');
            } finally {
                this.inspectTogglingId = null;
            }
        },

        async setAllInspect(blockInspect) {
            const total = Number(this.meta.unfiltered_total || 0);

            await this.queueDomainSetting({
                url: this.inspectUrl,
                busyKey: 'inspectBusy',
                payload: { block_inspect: blockInspect },
                emptyMessage: total < 1 ? 'No WP domains to update.' : '',
                confirmMessage: (blockInspect ? 'Block' : 'Allow') + ' inspect on all ' + (total === 1 ? '1 domain' : total + ' domains') + ' in WP batches?',
                errorKey: 'block_inspect',
                fallbackError: 'Unable to update inspect.',
            });
        },

        async setSelectedInspect(blockInspect) {
            await this.queueDomainSetting({
                url: this.inspectUrl,
                busyKey: 'inspectBusy',
                payload: { block_inspect: blockInspect, domain_ids: this.selectedDomainIds },
                emptyMessage: 'Select at least one domain.',
                confirmMessage: (blockInspect ? 'Block' : 'Allow') + ' inspect on ' + this.selectedDomainIds.length + ' selected domain' + (this.selectedDomainIds.length === 1 ? '' : 's') + '?',
                errorKey: 'block_inspect',
                fallbackError: 'Unable to update inspect.',
            });
        },

        async setDomainBotsOnly(domain, botsOnly) {
            if (this.botsOnlyBusy || this.botsOnlyTogglingId !== null || this.listLoading) {
                return;
            }

            const action = botsOnly ? 'enable bots-only' : 'allow visitors';

            if (!window.confirm((botsOnly ? 'Enable bots-only' : 'Allow all visitors') + ' on ' + domain.name + '?')) {
                return;
            }

            this.botsOnlyTogglingId = domain.id;

            try {
                const result = await this.request(`${this.destroyUrl}/${domain.id}/bots-only`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ bots_only: botsOnly }),
                });

                if (!result) {
                    return;
                }

                if (!result.response.ok || !result.data.domain) {
                    const message = result.data.message || 'Unable to ' + action + ' on this domain.';
                    this.announcement = message;
                    this.$store.toast.show(message, 'error');

                    return;
                }

                const index = this.domains.findIndex((item) => item.id === domain.id);

                if (index !== -1) {
                    this.domains.splice(index, 1, result.data.domain);
                }

                const message = result.data.message || (botsOnly ? 'Bots-only on queued.' : 'Bots-only off queued.');
                this.announcement = message;
                this.$store.toast.show(message, 'success');
            } catch {
                this.announcement = 'Unable to update bots-only. Check your connection and try again.';
                this.$store.toast.show(this.announcement, 'error');
            } finally {
                this.botsOnlyTogglingId = null;
            }
        },

        async setAllBotsOnly(botsOnly) {
            const total = Number(this.meta.unfiltered_total || 0);

            await this.queueDomainSetting({
                url: this.botsOnlyUrl,
                busyKey: 'botsOnlyBusy',
                payload: { bots_only: botsOnly },
                emptyMessage: total < 1 ? 'No WP domains to update.' : '',
                confirmMessage: (botsOnly ? 'Enable bots-only' : 'Allow all visitors') + ' on all ' + (total === 1 ? '1 domain' : total + ' domains') + ' in WP batches?',
                errorKey: 'bots_only',
                fallbackError: 'Unable to update bots-only.',
            });
        },

        async setSelectedBotsOnly(botsOnly) {
            await this.queueDomainSetting({
                url: this.botsOnlyUrl,
                busyKey: 'botsOnlyBusy',
                payload: { bots_only: botsOnly, domain_ids: this.selectedDomainIds },
                emptyMessage: 'Select at least one domain.',
                confirmMessage: (botsOnly ? 'Enable bots-only' : 'Allow all visitors') + ' on ' + this.selectedDomainIds.length + ' selected domain' + (this.selectedDomainIds.length === 1 ? '' : 's') + '?',
                errorKey: 'bots_only',
                fallbackError: 'Unable to update bots-only.',
            });
        },

        async queueDomainSetting({ url, busyKey, payload, emptyMessage, confirmMessage, errorKey, fallbackError }) {
            if (this[busyKey] || this.listLoading) {
                return;
            }

            if (emptyMessage) {
                this.$store.toast.show(emptyMessage, 'warning');

                return;
            }

            if (!window.confirm(confirmMessage)) {
                return;
            }

            this[busyKey] = true;

            try {
                const result = await this.request(url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                });

                if (!result) {
                    return;
                }

                if (!result.response.ok) {
                    const message = result.data.message
                        || result.data.errors?.[errorKey]?.[0]
                        || result.data.errors?.domain_ids?.[0]
                        || fallbackError;
                    this.announcement = message;
                    this.$store.toast.show(message, 'error');

                    return;
                }

                const queued = Number(result.data.queued_count || 0);
                const message = result.data.message
                    || `Queued update for ${queued} domain${queued === 1 ? '' : 's'}.`;
                this.announcement = message;
                this.$store.toast.show(message, 'success');
            } catch {
                this.announcement = fallbackError + ' Check your connection and try again.';
                this.$store.toast.show(this.announcement, 'error');
            } finally {
                this[busyKey] = false;
            }
        },

        async retry(domain) {
            if (this.retryingId !== null || this.bulkRetrying) {
                return;
            }

            this.retryingId = domain.id;

            try {
                const result = await this.request(`${this.destroyUrl}/${domain.id}/retry`, { method: 'POST' });

                if (!result) {
                    return;
                }

                if (!result.response.ok || !result.data.domain) {
                    this.announcement = result.data.message || 'Unable to retry this domain.';

                    return;
                }

                const index = this.domains.findIndex((item) => item.id === domain.id);

                if (index !== -1) {
                    this.domains.splice(index, 1, result.data.domain);
                }

                if (!this.pendingIds.includes(domain.id)) {
                    this.pendingIds = [domain.id, ...this.pendingIds].slice(0, 100);
                }

                this.announcement = result.data.message || 'Connection check queued.';
            } catch {
                this.announcement = 'Unable to retry. Check your connection and try again.';
            } finally {
                this.retryingId = null;
            }
        },

        async bulkRetry() {
            if (this.bulkRetrying || this.listLoading || this.selectedDomainIds.length === 0) {
                return;
            }

            this.bulkRetrying = true;

            try {
                const result = await this.request(this.bulkRetryUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ domain_ids: this.selectedDomainIds }),
                });

                if (!result) {
                    return;
                }

                if (!result.response.ok) {
                    const message = result.data.message
                        || result.data.errors?.domain_ids?.[0]
                        || 'Unable to recheck selected domains.';
                    this.announcement = message;
                    this.$store.toast.show(message, 'error');

                    return;
                }

                const updated = Array.isArray(result.data.domains) ? result.data.domains : [];

                for (const domain of updated) {
                    const index = this.domains.findIndex((item) => item.id === domain.id);

                    if (index !== -1) {
                        this.domains.splice(index, 1, domain);
                    }

                    if (!this.pendingIds.includes(domain.id)) {
                        this.pendingIds = [domain.id, ...this.pendingIds].slice(0, 100);
                    }
                }

                const message = result.data.message || `Queued connection check for ${updated.length} domain(s).`;
                this.announcement = message;
                this.$store.toast.show(message, 'success');
                this.clearSelection();
            } catch {
                this.announcement = 'Unable to recheck. Check your connection and try again.';
                this.$store.toast.show(this.announcement, 'error');
            } finally {
                this.bulkRetrying = false;
            }
        },

        async recheckMatching() {
            if (this.bulkRetrying || this.listLoading) {
                return;
            }

            const total = Number(this.meta.total || 0);

            if (total < 1) {
                this.$store.toast.show('No domains match the current filters.', 'warning');

                return;
            }

            const label = total === 1 ? '1 domain' : `${total} domains`;

            if (!window.confirm(`Recheck ${label} matching the current filters?`)) {
                return;
            }

            this.bulkRetrying = true;

            const body = {
                q: this.search,
                connection: this.connection,
            };

            if (this.categoryFilter !== 'all') {
                body.category_id = Number(this.categoryFilter);
            }

            if (this.groupFilter !== 'all') {
                body.group_id = Number(this.groupFilter);
            }

            try {
                const result = await this.request(this.recheckMatchingUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(body),
                });

                if (!result) {
                    return;
                }

                if (!result.response.ok) {
                    const message = result.data.message || 'Unable to recheck matching domains.';
                    this.announcement = message;
                    this.$store.toast.show(message, 'error');

                    return;
                }

                const queued = Number(result.data.queued_count || 0);
                const message = result.data.message
                    || `Queued connection check for ${queued} domain${queued === 1 ? '' : 's'}.`;
                this.announcement = message;
                this.$store.toast.show(message, 'success');
                this.clearSelection();
                await this.fetchDomains();
            } catch {
                this.announcement = 'Unable to recheck. Check your connection and try again.';
                this.$store.toast.show(this.announcement, 'error');
            } finally {
                this.bulkRetrying = false;
            }
        },

        subscribeDomainConnections() {
            if (!window.Echo || this.domainChannel !== null) {
                return;
            }

            const channelName = this.listenAsAdmin
                ? 'admin.wp-domains'
                : (this.authUserId ? `user.${this.authUserId}.wp-domains` : null);

            if (!channelName) {
                return;
            }

            this.domainChannel = window.Echo.private(channelName)
                .listen('.WpDomainConnectionsUpdated', (payload) => {
                    const updates = payload?.domains || [];
                    this.applyDomainConnectionUpdates(updates);
                    this.liveResync?.noteEvent(updates);
                })
                .listen('.WpDomainImportsUpdated', (payload) => {
                    const updates = payload?.imports || [];
                    this.applyDomainImportUpdates(updates);
                    this.liveResync?.noteEvent(updates);
                });
            this.liveResync?.watch(this.domainChannel);
        },

        startLiveResync() {
            this.liveResync = createLiveResync({
                isActive: () => this.pendingIds.length > 0
                    || this.domains.some((domain) => domain.connection === 'checking')
                    || this.imports.some((item) => item.status === 'importing'),
                resync: (context) => this.resyncLiveState(context),
            });
            this.liveResync.watch(this.domainChannel);
        },

        async resyncLiveState({ isStale } = {}) {
            if (this.listLoading) {
                return;
            }

            if (this.imports.some((item) => item.status === 'importing')) {
                const result = await this.request(this.importsUrl, { method: 'GET' }).catch(() => null);
                const imports = result?.response.ok ? result.data?.imports : null;

                if (Array.isArray(imports) && (typeof isStale !== 'function' || ! isStale())) {
                    const pending = this.imports.filter((item) => item.status === 'importing').map((item) => Number(item.id));
                    this.applyDomainImportUpdates(imports.filter((item) => pending.includes(Number(item.id))));

                    if (this.listLoading) {
                        return;
                    }
                }
            }

            await this.fetchDomains({
                silent: true,
                applyIf: () => typeof isStale !== 'function' || ! isStale(),
            });
        },

        leaveDomainConnections() {
            if (!window.Echo || this.domainChannel === null) {
                return;
            }

            const channelName = this.listenAsAdmin
                ? 'admin.wp-domains'
                : (this.authUserId ? `user.${this.authUserId}.wp-domains` : null);

            if (channelName) {
                window.Echo.leave(channelName);
            }

            this.domainChannel = null;
        },

        applyDomainImportUpdates(updates) {
            if (!Array.isArray(updates) || updates.length === 0) {
                return;
            }

            let finishedSuccess = false;

            for (const update of updates) {
                const id = Number(update.id);
                const index = this.imports.findIndex((row) => Number(row.id) === id);
                const previous = index !== -1 ? this.imports[index] : null;

                if (index === -1) {
                    this.imports.unshift(update);
                } else {
                    this.imports.splice(index, 1, {
                        ...previous,
                        ...update,
                    });
                }

                if (update.status === 'success' && previous?.status !== 'success') {
                    finishedSuccess = true;
                    this.announcement = `${update.filename}: ${update.rows_imported} imported, ${update.rows_skipped} skipped.`;
                } else if (update.status === 'failed' && previous?.status !== 'failed') {
                    this.announcement = `${update.filename} failed.`;
                }
            }

            if (finishedSuccess) {
                this.page = 1;
                this.search = '';
                this.connection = 'all';
                this.sortKey = 'newest';
                this.fetchDomains();
            }
        },

        applyDomainConnectionUpdates(updates) {
            if (!Array.isArray(updates) || updates.length === 0) {
                return;
            }

            let changed = false;

            for (const domain of updates) {
                const id = Number(domain.id);
                const index = this.domains.findIndex((item) => item.id === id);

                if (index !== -1) {
                    const current = this.domains[index];
                    const incomingGeneration = Number(domain.check_generation ?? 0);
                    const currentGeneration = Number(current.check_generation ?? 0);

                    if (incomingGeneration > 0 && currentGeneration > incomingGeneration) {
                        continue;
                    }

                    if (current.connection !== domain.connection) {
                        changed = true;
                    }

                    this.domains.splice(index, 1, {
                        ...current,
                        ...domain,
                    });
                }

                if (domain.connection !== 'checking') {
                    this.pendingIds = this.pendingIds.filter((pendingId) => pendingId !== id);
                    changed = true;
                }
            }

            if (changed) {
                this.scheduleSilentReload?.();
            }
        },

        destroy() {
            clearTimeout(highlightTimer);
            clearInterval(this.clockTimer);
            this.scheduleSilentReload?.cancel?.();
            this.liveResync?.destroy();
            this.liveResync = null;
            this.listAbortController?.abort();
            this.leaveDomainConnections();

            if (this.$refs.drawer?.open) {
                this.$refs.drawer.close();
            }

            if (this.$refs.deleteDialog?.open) {
                this.$refs.deleteDialog.close();
            }

            if (this.$refs.importDrawer?.open) {
                this.$refs.importDrawer.close();
            }

            if (this.$refs.transferDrawer?.open) {
                this.$refs.transferDrawer.close();
            }

            if (this.$refs.importDeleteDialog?.open) {
                this.$refs.importDeleteDialog.close();
            }
        },
    };
}

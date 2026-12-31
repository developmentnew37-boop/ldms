import { groupOwner, matchesGroup, selectGroups } from '../groups/group-table.js';

export default function groupWorkspace() {
    let returnFocus = null;
    let highlightTimer;
    let clipboardTimer;

    return {
        groups: [],
        search: '',
        type: 'all',
        sortKey: 'newest',
        sortDirection: 'asc',
        page: 1,
        pageSize: 10,
        name: '',
        description: '',
        originalName: '',
        originalDescription: '',
        editingId: null,
        loading: false,
        submitted: false,
        errors: { name: '', description: '' },
        formError: '',
        discardChanges: false,
        deleteTarget: null,
        deletingId: null,
        deleteError: '',
        reassignConfirmed: false,
        highlightedId: null,
        expandedIds: [],
        copiedId: null,
        copyErrorId: null,
        announcement: '',
        loginUrl: '/login',
        destroyUrl: '/admin/campaign-groups',

        init() {
            this.groups = JSON.parse(this.$el.dataset.groups || '[]');
            this.loginUrl = this.$el.dataset.login || '/login';
            this.destroyUrl = this.$el.dataset.destroy || '/admin/campaign-groups';
            for (const field of ['name', 'description']) {
                this.$watch(field, () => {
                    if (this.submitted) {
                        this.validate();
                    }
                });
            }
        },

        get filteredGroups() {
            return selectGroups(this.groups, this.search, this.type, this.sortKey, this.sortDirection);
        },

        get pageCount() {
            return Math.max(1, Math.ceil(this.filteredGroups.length / this.pageSize));
        },

        get visibleGroups() {
            return this.filteredGroups.slice((this.page - 1) * this.pageSize, this.page * this.pageSize);
        },

        get resultStart() {
            return this.filteredGroups.length ? (this.page - 1) * this.pageSize + 1 : 0;
        },

        get resultEnd() {
            return Math.min(this.page * this.pageSize, this.filteredGroups.length);
        },

        get dirty() {
            return this.name !== this.originalName || this.description !== this.originalDescription;
        },

        get heading() {
            return this.editingId === null ? 'New group' : 'Edit group';
        },

        get label() {
            return this.loading ? 'Saving…' : this.editingId === null ? 'Create group' : 'Save changes';
        },

        get deleteNeedsReassign() {
            return (this.deleteTarget?.domains_count ?? 0) > 0;
        },

        owner: groupOwner,

        sortBy(key) {
            this.sortDirection = this.sortKey === key && this.sortDirection === 'asc' ? 'desc' : 'asc';
            this.sortKey = key;
            this.page = 1;
        },
        sortState(key) {
            return this.sortKey !== key ? 'none' : this.sortDirection === 'asc' ? 'ascending' : 'descending';
        },

        clearFilters() {
            this.search = '';
            this.type = 'all';
            this.page = 1;
        },

        toggleDescription(id) {
            this.expandedIds = this.expandedIds.includes(id)
                ? this.expandedIds.filter((item) => item !== id)
                : [...this.expandedIds, id];
        },

        openCreate() {
            this.openEditor();
        },

        edit(group) {
            if (!group.is_default) {
                this.openEditor(group);
            }
        },
        openEditor(group = null) {
            if (this.loading || this.deletingId !== null) { return; }
            returnFocus = document.activeElement;
            this.editingId = group?.id ?? null;
            this.name = group?.name ?? '';
            this.description = group?.description ?? '';
            this.originalName = this.name;
            this.originalDescription = this.description;
            this.errors = { name: '', description: '' };
            this.formError = '';
            this.submitted = false;
            this.discardChanges = false;
            this.$refs.drawer.showModal();
            this.$nextTick(() => this.$refs.nameInput.focus());
        },
        requestClose() {
            if (this.loading) { return; }
            if (this.dirty) {
                this.discardChanges = true;
                this.$nextTick(() => this.$refs.keepEditing.focus());
                return;
            }
            this.closeEditor();
        },
        keepEditing() { this.discardChanges = false; this.$refs.nameInput.focus(); },
        closeEditor() {
            if (this.loading) { return; }
            this.$refs.drawer.close();
            this.discardChanges = false;
            this.restoreFocus();
        },
        restoreFocus() {
            if (returnFocus?.isConnected) { returnFocus.focus(); } else { this.$refs.tableHeading.focus(); }
        },
        validate() {
            const name = this.name.trim();
            this.errors = {
                name: !name ? 'Enter a name.' : Array.from(name).length > 255 ? 'Name must be 255 characters or fewer.' : '',
                description: Array.from(this.description.trim()).length > 500 ? 'Description must be 500 characters or fewer.' : '',
            };
            return !this.errors.name && !this.errors.description;
        },
        focusInvalidField() {
            this.$nextTick(() => (this.errors.name ? this.$refs.nameInput : this.$refs.descriptionInput).focus());
        },
        async request(url, options) {
            const token = decodeURIComponent(document.cookie.split('; ').find((row) => row.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
            const response = await fetch(url, {
                credentials: 'same-origin', redirect: 'manual', ...options,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': token, ...options.headers },
            });
            if (response.type === 'opaqueredirect' || response.status === 0 || response.status === 401) {
                window.location.assign(this.loginUrl);
                return null;
            }
            const data = await response.json().catch(() => ({ message: 'Something went wrong. Try again.' }));
            if (data.redirect) { window.location.assign(data.redirect); return null; }
            return { response, data };
        },
        async submit(event) {
            if (this.loading || this.discardChanges) { return; }
            this.submitted = true;
            if (!this.validate()) { this.focusInvalidField(); return; }
            this.loading = true;
            this.formError = '';
            try {
                const result = await this.request(this.editingId === null ? event.target.action : `${this.destroyUrl}/${this.editingId}`, this.editingId === null
                    ? { method: 'POST', body: new FormData(event.target) }
                    : { method: 'PATCH', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ name: this.name, description: this.description }) });
                if (!result) { return; }
                const { response, data } = result;
                if (response.ok && data.group) {
                    const index = this.groups.findIndex((item) => item.id === data.group.id);
                    if (index === -1) { this.groups.push(data.group); } else { this.groups.splice(index, 1, data.group); }
                    this.loading = false;
                    this.closeEditor();
                    this.revealGroup(data.group);
                    this.announcement = data.message || 'Group saved.';
                } else {
                    this.errors = { name: data.errors?.name?.[0] ?? '', description: data.errors?.description?.[0] ?? '' };
                    this.formError = data.message || 'Unable to save this group. Try again.';
                    if (this.errors.name || this.errors.description) { this.focusInvalidField(); }
                }
            } catch {
                this.formError = 'Unable to save. Check your connection and try again. Your changes are still here.';
            } finally { this.loading = false; }
        },
        revealGroup(group) {
            if (!matchesGroup(group, this.search, 'all')) { this.search = ''; }
            if (!matchesGroup(group, '', this.type)) { this.type = 'all'; }
            const index = this.filteredGroups.findIndex((item) => item.id === group.id);
            this.page = Math.floor(index / this.pageSize) + 1;
            this.highlightedId = group.id;
            clearTimeout(highlightTimer);
            highlightTimer = setTimeout(() => { this.highlightedId = null; }, 2400);
            this.$nextTick(() => {
                const row = this.$el.querySelector(`[data-group-row="${group.id}"]`);
                row?.focus({ preventScroll: true });
                row?.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'instant' });
            });
        },
        remove(group) {
            if (group.is_default || this.loading || this.deletingId !== null) { return; }
            returnFocus = document.activeElement;
            this.deleteTarget = group;
            this.deleteError = '';
            this.reassignConfirmed = false;
            this.$refs.deleteDialog.showModal();
            this.$nextTick(() => this.$refs.cancelDelete.focus());
        },
        closeDelete() {
            if (this.deletingId !== null) { return; }
            this.$refs.deleteDialog.close();
            this.deleteTarget = null;
            this.reassignConfirmed = false;
            this.restoreFocus();
        },
        syncDomainsCount(count) {
            if (typeof count !== 'number' || !this.deleteTarget) { return; }
            this.deleteTarget.domains_count = count;
            const index = this.groups.findIndex((item) => item.id === this.deleteTarget.id);
            if (index !== -1) {
                this.groups[index] = { ...this.groups[index], domains_count: count };
                this.deleteTarget = this.groups[index];
            }
        },
        async confirmDelete() {
            if (!this.deleteTarget || this.deleteTarget.is_default || this.deletingId !== null) { return; }
            if (this.deleteNeedsReassign && !this.reassignConfirmed) { return; }
            const group = this.deleteTarget;
            const rowIndex = this.visibleGroups.findIndex((item) => item.id === group.id);
            const shouldReassign = this.deleteNeedsReassign;
            this.deletingId = group.id;
            this.deleteError = '';
            try {
                const result = await this.request(`${this.destroyUrl}/${group.id}`, {
                    method: 'DELETE',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ reassign: shouldReassign }),
                });
                if (!result) { return; }
                if (!result.response.ok) {
                    this.syncDomainsCount(result.data.domains_count);
                    this.deleteError = result.data.message || 'Unable to delete this group. Try again.';
                    return;
                }
                this.groups = this.groups.filter((item) => item.id !== group.id);
                this.page = Math.min(this.page, this.pageCount);
                this.deletingId = null;
                this.closeDelete();
                const moved = Number(result.data.reassigned ?? 0);
                this.announcement = moved > 0
                    ? `${group.name} deleted. ${moved.toLocaleString()} ${moved === 1 ? 'domain' : 'domains'} moved to Default.`
                    : `${group.name} deleted.`;
                this.$nextTick(() => {
                    const rows = this.visibleGroups;
                    const next = [...rows.slice(rowIndex), ...rows.slice(0, rowIndex).reverse()].find((item) => !item.is_default);
                    const action = next ? this.$el.querySelector(`[data-edit-group="${next.id}"]`) : null;
                    (action || this.$refs.tableHeading).focus();
                });
            } catch { this.deleteError = 'Unable to delete. Check your connection and try again.'; }
            finally { this.deletingId = null; }
        },
        async copySlug(group) {
            clearTimeout(clipboardTimer);
            this.copiedId = null;
            this.copyErrorId = null;
            try {
                await navigator.clipboard.writeText(group.slug);
                this.copiedId = group.id;
                this.announcement = `Copied slug: ${group.slug}.`;
                clipboardTimer = setTimeout(() => { this.copiedId = null; }, 2400);
            } catch {
                this.copyErrorId = group.id;
                this.announcement = 'Clipboard unavailable. Select and copy the slug manually.';
            }
        },
        destroy() {
            clearTimeout(highlightTimer);
            clearTimeout(clipboardTimer);
            if (this.$refs.drawer.open) { this.$refs.drawer.close(); }
            if (this.$refs.deleteDialog.open) { this.$refs.deleteDialog.close(); }
        },
    };
}

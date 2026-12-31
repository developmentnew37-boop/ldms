import './echo.js';
import Alpine from 'alpinejs';
import homePlanner, { homeMotion } from './home.js';
import dashboardOverview from './dashboard/overview.js';
import dashboardShell from './dashboard/shell.js';
import dashboardTheme from './dashboard/theme.js';
import categoryWorkspace from './categories/workspace.js';
import groupWorkspace from './groups/workspace.js';
import domainWorkspace from './domains/workspace.js';
import campaignCategoryWorkspace from './campaign-categories/workspace.js';
import campaignGroupWorkspace from './campaign-groups/workspace.js';
import campaignDomainWorkspace from './campaign-domains/workspace.js';
import wpCategoryWorkspace from './wp-categories/workspace.js';
import wpGroupWorkspace from './wp-groups/workspace.js';
import wpDomainWorkspace from './wp-domains/workspace.js';
import wpBatchWorkspace from './wp-batches/workspace.js';
import wpBatchAnalysis from './wp-batches/analysis.js';
import wpBatchLinkOperations from './wp-batches/link-operations.js';
import campaignWorkspace from './campaigns/workspace.js';
import campaignAnalysis from './campaigns/analysis.js';
import campaignLinkOperations from './campaigns/link-operations.js';
import batchWorkspace from './batches/workspace.js';
import batchAnalysis from './batches/analysis.js';
import batchLinkOperations from './batches/link-operations.js';
import '../css/categories.css';
import '../css/groups.css';
import '../css/domains.css';
import '../css/batches.css';
import '../css/profile.css';
import '../css/accounts.css';
import '../css/settings.css';
import '../css/webhook.css';

function toastType(status) {
    if (status >= 200 && status < 300) {
        return 'success';
    }

    if (status === 429) {
        return 'warning';
    }

    return 'error';
}

const toastKinds = {
    success: 'success',
    warning: 'warning',
    error: 'error',
    alert: 'error',
};

const toastDuration = {
    success: 4500,
    warning: 6000,
    error: 7000,
};

// Forms call authForm() directly. Alpine's expression scope does not resolve
// Alpine.data() names here, which left loading and label undefined.
window.authForm = () => ({
    loading: false,
    label: 'Continue',
    idleLabel: 'Continue',

    init() {
        this.idleLabel = this.$el.dataset.idle || 'Continue';
        this.label = this.idleLabel;
    },

    async submit() {
        if (this.loading) {
            return;
        }

        this.loading = true;
        this.label = this.$el.dataset.busy || 'Please wait...';

        const token = decodeURIComponent(
            document.cookie.split('; ').find((row) => row.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '',
        );

        try {
            const response = await fetch(this.$el.action, {
                method: 'POST',
                credentials: 'same-origin',
                redirect: 'manual',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': token,
                },
                body: new FormData(this.$el),
            });

            if (response.type === 'opaqueredirect' || response.status === 0) {
                this.fail('Something went wrong. Try again.');

                return;
            }

            const data = await response.json().catch(() => ({
                message: 'Something went wrong. Try again.',
            }));

            Alpine.store('toast').show(
                data.message || 'Something went wrong. Try again.',
                toastType(response.status),
            );

            if (data.redirect) {
                window.setTimeout(() => {
                    window.location.assign(data.redirect);
                }, 1000);

                return;
            }

            this.loading = false;
            this.label = this.idleLabel;
        } catch (error) {
            this.fail('Something went wrong. Try again.');
        }
    },

    fail(message) {
        Alpine.store('toast').show(message, 'error');
        this.loading = false;
        this.label = this.idleLabel;
    },
});

window.categoryForm = categoryWorkspace;
window.groupForm = groupWorkspace;
window.domainForm = domainWorkspace;
window.campaignCategoryForm = campaignCategoryWorkspace;
window.campaignGroupForm = campaignGroupWorkspace;
window.campaignDomainForm = campaignDomainWorkspace;
window.wpCategoryForm = wpCategoryWorkspace;
window.wpGroupForm = wpGroupWorkspace;
window.wpDomainForm = wpDomainWorkspace;
window.wpBatchForm = wpBatchWorkspace;
window.wpBatchAnalysis = wpBatchAnalysis;
window.wpBatchLinkOperations = wpBatchLinkOperations;
window.campaignForm = campaignWorkspace;
window.campaignAnalysis = campaignAnalysis;
window.campaignLinkOperations = campaignLinkOperations;
window.batchForm = batchWorkspace;
window.batchAnalysis = batchAnalysis;
window.batchLinkOperations = batchLinkOperations;

document.addEventListener('alpine:init', () => {
    Alpine.store('toast', {
        message: '',
        type: 'error',
        open: false,
        paused: false,
        duration: toastDuration.error,
        generation: 0,
        holds: 0,
        remaining: toastDuration.error,
        timer: null,
        startedAt: 0,

        show(message, type = 'error') {
            window.clearTimeout(this.timer);
            this.message = message;
            this.type = toastKinds[type] ?? 'error';
            this.duration = toastDuration[this.type];
            this.remaining = this.duration;
            this.paused = false;
            this.holds = 0;
            this.generation += 1;
            this.open = true;
            this.arm();
        },

        arm() {
            window.clearTimeout(this.timer);
            this.startedAt = Date.now();
            this.timer = window.setTimeout(() => this.dismiss(), this.remaining);
        },

        hold() {
            if (! this.open) {
                return;
            }

            if (this.holds === 0) {
                this.paused = true;
                window.clearTimeout(this.timer);
                this.timer = null;
                this.remaining = Math.max(0, this.remaining - (Date.now() - this.startedAt));
            }

            this.holds += 1;
        },

        release() {
            if (this.holds === 0) {
                return;
            }

            this.holds -= 1;

            if (this.holds === 0 && this.open) {
                this.paused = false;
                this.arm();
            }
        },

        dismiss() {
            window.clearTimeout(this.timer);
            this.timer = null;
            this.paused = false;
            this.holds = 0;
            this.open = false;
        },
    });

    Alpine.data('authForm', window.authForm);
    Alpine.data('categoryForm', window.categoryForm);
    Alpine.data('groupForm', window.groupForm);
    Alpine.data('domainForm', window.domainForm);
    Alpine.data('campaignCategoryForm', window.campaignCategoryForm);
    Alpine.data('campaignGroupForm', window.campaignGroupForm);
    Alpine.data('campaignDomainForm', window.campaignDomainForm);
    Alpine.data('campaignForm', window.campaignForm);
    Alpine.data('campaignAnalysis', window.campaignAnalysis);
    Alpine.data('campaignLinkOperations', window.campaignLinkOperations);
    Alpine.data('wpBatchAnalysis', window.wpBatchAnalysis);
    Alpine.data('wpBatchLinkOperations', window.wpBatchLinkOperations);
    Alpine.data('batchForm', window.batchForm);
    Alpine.data('batchAnalysis', window.batchAnalysis);
    Alpine.data('batchLinkOperations', window.batchLinkOperations);
    Alpine.data('dashboardOverview', dashboardOverview);
    Alpine.data('homePlanner', homePlanner);
    Alpine.data('homeMotion', homeMotion);

    Alpine.store('shell', dashboardShell());
    Alpine.store('theme', dashboardTheme());
});

window.Alpine = Alpine;
Alpine.start();

const preferences = ['light', 'dark', 'system'];

function normalizePreference(value) {
    return preferences.includes(value) ? value : 'system';
}

export default function dashboardTheme() {
    let media;
    let storage;

    return {
        preference: 'system',
        resolved: 'light',

        get label() {
            return `Theme: ${this.preference[0].toUpperCase()}${this.preference.slice(1)}`;
        },

        init() {
            if (!document.documentElement.hasAttribute('data-admin-theme')) {
                return;
            }

            media = window.matchMedia('(prefers-color-scheme: dark)');
            try {
                storage = window.localStorage;
                this.preference = normalizePreference(storage.getItem('ldms-theme'));
            } catch {
                this.preference = 'system';
            }
            this.apply();

            media.addEventListener('change', () => {
                if (this.preference === 'system') {
                    this.apply();
                }
            });
            window.addEventListener('storage', (event) => {
                if (event.key !== 'ldms-theme' && event.key !== null) {
                    return;
                }
                if (!storage || event.storageArea !== storage) {
                    return;
                }
                this.preference = normalizePreference(event.newValue);
                this.apply();
            });
        },

        select(preference) {
            this.preference = normalizePreference(preference);
            this.apply();
            try {
                window.localStorage.setItem('ldms-theme', this.preference);
            } catch {
                // Keep the current selection usable when browser storage is unavailable.
            }
        },

        apply() {
            this.resolved = this.preference === 'system'
                ? (media.matches ? 'dark' : 'light')
                : this.preference;
            document.documentElement.dataset.theme = this.resolved;
            document.documentElement.style.colorScheme = this.resolved;
        },
    };
}

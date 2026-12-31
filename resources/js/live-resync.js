const DEFAULT_IDLE_MS = 30000;

function isHidden() {
    return typeof document !== 'undefined' && document.visibilityState === 'hidden';
}

function positiveIds(values) {
    if (!Array.isArray(values)) {
        return [];
    }

    return values
        .map((value) => Number(value?.id ?? value))
        .filter((id) => Number.isInteger(id) && id > 0);
}

export function createTrailingThrottle(callback, waitMs) {
    let lastRunAt = 0;
    let timer = null;
    let pending = false;

    const run = () => {
        lastRunAt = Date.now();
        pending = false;
        callback();
    };

    const schedule = () => {
        if (timer !== null) {
            pending = true;

            return;
        }

        const elapsed = Date.now() - lastRunAt;

        if (lastRunAt === 0 || elapsed >= waitMs) {
            run();

            return;
        }

        pending = true;
        timer = window.setTimeout(() => {
            timer = null;

            if (pending) {
                run();
            }
        }, waitMs - elapsed);
    };

    schedule.cancel = () => {
        if (timer !== null) {
            window.clearTimeout(timer);
            timer = null;
        }

        pending = false;
    };

    return schedule;
}

export default function createLiveResync(options = {}) {
    const idleMs = Number(options.idleMs) > 0 ? Number(options.idleMs) : DEFAULT_IDLE_MS;
    const isActive = typeof options.isActive === 'function' ? options.isActive : () => false;
    const resync = typeof options.resync === 'function' ? options.resync : async () => {};

    let destroyed = false;
    const watchedId = Number(options.watchedId) > 0 ? Number(options.watchedId) : null;
    let subscribedOnce = false;
    let idleTimer = null;
    let inFlight = false;
    let pendingResync = false;
    let generation = 0;
    const itemGenerations = new Map();
    let startedGeneration = 0;
    let startedItemGenerations = new Map();

    const clearIdle = () => {
        if (idleTimer !== null) {
            window.clearTimeout(idleTimer);
            idleTimer = null;
        }
    };

    const armIdle = () => {
        clearIdle();

        if (destroyed || isHidden() || !isActive()) {
            return;
        }

        idleTimer = window.setTimeout(() => {
            idleTimer = null;
            run('idle');
        }, idleMs);
    };

    const isStale = (id) => {
        const key = Number(id);

        if (!Number.isInteger(key) || key <= 0) {
            return generation !== startedGeneration;
        }

        return (itemGenerations.get(key) || 0) > (startedItemGenerations.get(key) || 0);
    };

    const run = async (reason) => {
        if (destroyed || isHidden()) {
            return;
        }

        if (reason === 'idle' && !isActive()) {
            return;
        }

        if (inFlight) {
            pendingResync = true;

            return;
        }

        inFlight = true;
        startedGeneration = generation;
        startedItemGenerations = new Map(itemGenerations);

        try {
            await resync({ isStale, reason });
        } catch {
            // Pages keep the last known live state when a resync request fails.
        } finally {
            inFlight = false;

            if (destroyed) {
                return;
            }

            if (pendingResync) {
                pendingResync = false;
                run('pending');

                return;
            }

            armIdle();
        }
    };

    const onVisibility = () => {
        if (destroyed) {
            return;
        }

        if (isHidden()) {
            clearIdle();

            return;
        }

        run('visible');
    };

    if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', onVisibility);
    }

    armIdle();

    // Work started from this page may never produce an event, so keep checking whether to poll.
    const watchTimer = window.setInterval(() => {
        if (idleTimer === null && !inFlight) {
            armIdle();
        }
    }, idleMs);

    return {
        watch(channel) {
            if (!channel || typeof channel.subscribed !== 'function') {
                return;
            }

            if (channel.subscription?.subscribed) {
                subscribedOnce = true;
            }

            channel.subscribed(() => {
                if (destroyed) {
                    return;
                }

                if (!subscribedOnce) {
                    subscribedOnce = true;
                    armIdle();

                    return;
                }

                run('resubscribe');
            });
        },

        noteEvent(ids = []) {
            const eventIds = positiveIds(Array.isArray(ids) ? ids : [ids]);

            if (watchedId !== null && !eventIds.includes(watchedId)) {
                return;
            }

            generation += 1;

            for (const id of eventIds) {
                itemGenerations.set(id, (itemGenerations.get(id) || 0) + 1);
            }

            armIdle();
        },

        isStale,

        destroy() {
            destroyed = true;
            pendingResync = false;
            clearIdle();
            window.clearInterval(watchTimer);

            if (typeof document !== 'undefined') {
                document.removeEventListener('visibilitychange', onVisibility);
            }
        },
    };
}

export function liveStateUrl(base, ids, domainIds = []) {
    const params = new URLSearchParams();
    params.set('ids', ids.join(','));

    if (Array.isArray(domainIds) && domainIds.length > 0) {
        params.set('domain_ids', domainIds.join(','));
    }

    return `${base}?${params.toString()}`;
}

export function itemIsActive(item) {
    if (!item || typeof item !== 'object') {
        return false;
    }

    if (item.deletion_status) {
        return !String(item.deletion_status).endsWith('_failed');
    }

    if (item.has_active_deletion_work || item.has_active_remote_delete || item.has_active_domain_removal
        || item.has_active_link_removal || item.has_active_link_update) {
        return true;
    }

    if (item.is_paused || item.completed_at) {
        return false;
    }

    const status = String(item.status || '');

    return status === 'Queued' || status === 'Processing';
}

/**
 * Server-rendered rows stay on screen, so keep the last known values for rows
 * that dropped out of the refreshed page.
 */
export function mergeRenderedRows(current, fresh) {
    const freshById = new Map(fresh.map((row) => [Number(row?.id), row]));

    return (Array.isArray(current) ? current : []).map((row) => freshById.get(Number(row?.id)) ?? row);
}

export function collectActiveIds(items, viewedId = null, limit = 50) {
    const ids = [];
    const seen = new Set();

    const add = (value) => {
        const id = Number(value);

        if (!Number.isInteger(id) || id <= 0 || seen.has(id) || ids.length >= limit) {
            return;
        }

        seen.add(id);
        ids.push(id);
    };

    add(viewedId);

    for (const item of Array.isArray(items) ? items : []) {
        if (itemIsActive(item)) {
            add(item?.id);
        }
    }

    return ids;
}

export function filterFreshItems(items, isStale) {
    if (!Array.isArray(items)) {
        return [];
    }

    if (typeof isStale !== 'function') {
        return items;
    }

    return items.filter((item) => !isStale(item?.id));
}

export async function fetchLiveState(url) {
    const response = await fetch(url, {
        method: 'GET',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });

    const data = await response.json().catch(() => null);

    if (!response.ok || !data || typeof data !== 'object') {
        return null;
    }

    return {
        progress: Array.isArray(data.progress) ? data.progress : [],
        remote_delete: Array.isArray(data.remote_delete) ? data.remote_delete : [],
    };
}

export const maxAutomaticAttempts = 5;
export const inFlightMs = 25000;
export const retryGraceMs = 30000;
export const fastPollMs = 3000;
export const slowPollMs = 30000;
export const nearDueMs = 30000;

export function connectionPollDelayMs(domains, now = Date.now()) {
    const pending = domains.filter((domain) => domain.connection === 'checking');

    if (pending.length === 0) {
        return fastPollMs;
    }

    const needsFastPoll = pending.some((domain) => {
        if (domain.check_started_at) {
            const started = Date.parse(domain.check_started_at);

            if (!Number.isNaN(started) && now - started < inFlightMs) {
                return true;
            }
        }

        if (!domain.next_attempt_at) {
            return true;
        }

        const next = Date.parse(domain.next_attempt_at);

        if (Number.isNaN(next)) {
            return true;
        }

        return next - now <= nearDueMs;
    });

    return needsFastPoll ? fastPollMs : slowPollMs;
}

export function domainOwner(domain) {
    return domain.owner || 'You';
}

export function attemptLabel(domain) {
    const done = Number(domain.check_attempts || 0);

    if (domain.connection !== 'checking' && done === 0) {
        return '—';
    }

    const total = domain.connection === 'checking' ? maxAutomaticAttempts : Math.max(done, 1);

    return `${done}/${total}`;
}

export function lastErrorText(domain) {
    return domain.last_error_label || '—';
}

export function canRetry(domain, now = Date.now()) {
    if (domain.connection === 'connected') {
        return false;
    }

    const next = domain.next_attempt_at ? Date.parse(domain.next_attempt_at) : Number.NaN;

    if (!Number.isNaN(next) && now - next < retryGraceMs) {
        return false;
    }

    const started = domain.check_started_at ? Date.parse(domain.check_started_at) : Number.NaN;

    if (domain.connection === 'checking' && !Number.isNaN(started) && now - started < inFlightMs) {
        return false;
    }

    if (domain.connection === 'checking' && !domain.next_attempt_at && !domain.check_started_at) {
        const updated = domain.updated_at ? Date.parse(domain.updated_at) : now;

        if (!Number.isNaN(updated) && now - updated < inFlightMs) {
            return false;
        }
    }

    return true;
}

export function nextAttemptText(domain, now = Date.now()) {
    if (canRetry(domain, now)) {
        return '';
    }

    const next = domain.next_attempt_at ? Date.parse(domain.next_attempt_at) : Number.NaN;

    if (!Number.isNaN(next) && next > now) {
        const seconds = Math.max(1, Math.ceil((next - now) / 1000));

        return seconds >= 60 ? `in ${Math.ceil(seconds / 60)}m` : `in ${seconds}s`;
    }

    if (!Number.isNaN(next) && now - next < retryGraceMs) {
        return 'Retrying';
    }

    if (domain.connection === 'checking') {
        return 'Checking';
    }

    return '—';
}

export function isHostPressure(domain) {
    return Number(domain.last_error) === 503 || Number(domain.last_error) === 508;
}

export function connectionSummaryCounts(domains) {
    let connected = 0;
    let checking = 0;
    let attention = 0;
    let hostPressure = 0;

    for (const domain of domains) {
        if (domain.connection === 'connected') {
            connected += 1;
        } else if (domain.connection === 'checking') {
            checking += 1;
        } else {
            attention += 1;
        }

        if (isHostPressure(domain)) {
            hostPressure += 1;
        }
    }

    return { connected, checking, attention, hostPressure };
}

export function matchesDomain(domain, search, connection) {
    const query = search.trim().toLocaleLowerCase();
    const needsAttention = domain.connection !== 'connected' && domain.connection !== 'checking';
    const matchesConnection = connection === 'all'
        || (connection === 'attention' ? needsAttention : false)
        || (connection === 'host_pressure' ? isHostPressure(domain) : false)
        || (connection !== 'attention' && connection !== 'host_pressure' && domain.connection === connection);

    return matchesConnection && [domain.name, domain.category, domain.group, domainOwner(domain), domain.connection_label, domain.last_error_label, attemptLabel(domain), domain.notes]
        .some((value) => String(value ?? '').toLocaleLowerCase().includes(query));
}

export function selectDomains(domains, search, connection, sortKey, sortDirection) {
    return domains.filter((domain) => matchesDomain(domain, search, connection)).sort((left, right) => {
        if (sortKey === 'newest') {
            return right.id - left.id;
        }

        const value = (domain) => sortKey === 'owner' ? domainOwner(domain) : domain[sortKey];
        const comparison = String(value(left) ?? '').localeCompare(String(value(right) ?? ''), undefined, { sensitivity: 'base', numeric: true });

        return comparison * (sortDirection === 'asc' ? 1 : -1) || right.id - left.id;
    });
}

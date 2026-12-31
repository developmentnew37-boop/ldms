export function groupOwner(group) {
    return group.is_default ? 'System' : group.owner || 'You';
}

export function matchesGroup(group, search, type) {
    const query = search.trim().toLocaleLowerCase();
    const matchesType = type === 'all' || (type === 'default' ? group.is_default : ! group.is_default);

    return matchesType && [group.name, group.slug, groupOwner(group), group.description]
        .some((value) => String(value ?? '').toLocaleLowerCase().includes(query));
}

export function selectGroups(groups, search, type, sortKey, sortDirection) {
    return groups.filter((group) => matchesGroup(group, search, type)).sort((left, right) => {
        if (Boolean(left.is_default) !== Boolean(right.is_default)) {
            return left.is_default ? -1 : 1;
        }

        if (sortKey === 'newest') {
            return right.id - left.id;
        }

        const value = (group) => sortKey === 'owner' ? groupOwner(group) : group[sortKey];
        const comparison = String(value(left) ?? '').localeCompare(String(value(right) ?? ''), undefined, { sensitivity: 'base', numeric: true });

        return comparison * (sortDirection === 'asc' ? 1 : -1) || right.id - left.id;
    });
}

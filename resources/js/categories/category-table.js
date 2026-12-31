export function categoryOwner(category) {
    return category.is_default ? 'System' : category.owner || 'You';
}

export function matchesCategory(category, search, type) {
    const query = search.trim().toLocaleLowerCase();
    const matchesType = type === 'all' || (type === 'default' ? category.is_default : !category.is_default);

    return matchesType && [category.name, category.slug, categoryOwner(category), category.description]
        .some((value) => String(value ?? '').toLocaleLowerCase().includes(query));
}

export function selectCategories(categories, search, type, sortKey, sortDirection) {
    return categories.filter((category) => matchesCategory(category, search, type)).sort((left, right) => {
        if (Boolean(left.is_default) !== Boolean(right.is_default)) {
            return left.is_default ? -1 : 1;
        }

        if (sortKey === 'newest') {
            return right.id - left.id;
        }

        const value = (category) => sortKey === 'owner' ? categoryOwner(category) : category[sortKey];
        const comparison = String(value(left) ?? '').localeCompare(String(value(right) ?? ''), undefined, { sensitivity: 'base', numeric: true });

        return comparison * (sortDirection === 'asc' ? 1 : -1) || right.id - left.id;
    });
}

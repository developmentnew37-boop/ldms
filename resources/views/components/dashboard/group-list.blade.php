<section class="overflow-hidden rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface" aria-labelledby="group-table-heading">
    <x-dashboard.group-toolbar />
    <div class="overflow-x-auto" role="region" aria-label="Groups table" tabindex="0">
        <table class="group-table w-full min-w-[960px] table-fixed text-left text-sm">
            <caption class="sr-only">Group directory. Sort by name, slug, or owner using the column heading buttons.</caption>
            <thead>
                <tr>
                    @foreach (['name' => 'Name', 'slug' => 'Slug', 'owner' => 'Owner'] as $key => $label)
                        <th scope="col" class="{{ $key === 'owner' ? 'w-[13%]' : 'w-[20%]' }}" :aria-sort="sortState('{{ $key }}')">
                            <button type="button" class="group-sort" @click="sortBy('{{ $key }}')" :aria-label="'Sort {{ strtolower($label) }} ' + (sortKey === '{{ $key }}' && sortDirection === 'asc' ? 'descending' : 'ascending')">
                                {{ $label }}
                                <x-icon name="sort" class="size-3.5" x-show="sortKey !== '{{ $key }}'" />
                                <span x-show="sortKey === '{{ $key }}'" x-text="sortDirection === 'asc' ? '↑' : '↓'" aria-hidden="true" class="text-logo dark:text-accent"></span>
                            </button>
                        </th>
                    @endforeach
                    <th scope="col">Description</th>
                    <th scope="col" class="w-[154px] text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <template x-for="group in visibleGroups" :key="group.id">
                    <tr :data-group-row="group.id" tabindex="-1" :class="{ 'is-highlighted': highlightedId === group.id }">
                        <th scope="row" class="font-normal">
                            <span class="block font-medium break-words text-ink" x-text="group.name"></span>
                            <span class="mt-1.5 flex items-center gap-1.5 text-xs text-ink-soft" x-show="group.is_default"><x-icon name="lock" class="size-3" /> System default</span>
                        </th>
                        <td>
                            <div class="flex items-start gap-1.5">
                                <code class="min-w-0 pt-1.5 font-sans text-xs leading-5 break-all text-ink-soft" x-text="group.slug"></code>
                                <button type="button" class="group-icon-button shrink-0" @click="copySlug(group)" :aria-label="'Copy slug for ' + group.name" :title="copiedId === group.id ? 'Copied' : 'Copy slug'">
                                    <x-icon name="copy" class="size-3.5" x-show="copiedId !== group.id" />
                                    <x-icon name="check" class="size-3.5 text-teal-700 dark:text-success" x-show="copiedId === group.id" />
                                </button>
                            </div>
                            <span class="mt-1 block text-xs text-teal-700 dark:text-success" x-show="copiedId === group.id">Copied</span>
                            <span class="mt-1 block text-xs text-red-700 dark:text-danger" x-show="copyErrorId === group.id">Clipboard unavailable. Select and copy the slug manually.</span>
                        </td>
                        <td class="break-words text-ink-soft" x-text="owner(group)"></td>
                        <td>
                            <p class="whitespace-pre-line break-words text-ink-soft" :id="'group-description-' + group.id" x-text="!expandedIds.includes(group.id) && (group.description || '').length > 140 ? group.description.slice(0, 140) + '…' : group.description || 'No description'"></p>
                            <button type="button" class="mt-1.5 cursor-pointer text-xs font-medium text-ink underline decoration-neutral-300 underline-offset-4 hover:decoration-logo" x-show="(group.description || '').length > 140" @click="toggleDescription(group.id)" :aria-expanded="expandedIds.includes(group.id)" :aria-controls="'group-description-' + group.id" :aria-label="(expandedIds.includes(group.id) ? 'Show less description for ' : 'Show more description for ') + group.name" x-text="expandedIds.includes(group.id) ? 'Show less' : 'Show more'"></button>
                        </td>
                        <td class="text-right">
                            <span class="block text-xs leading-5 text-ink-soft" x-show="group.is_default">Protected group<br>Cannot edit or delete</span>
                            <div class="flex items-center justify-end gap-2" x-show="!group.is_default">
                                <button type="button" class="group-edit" :data-edit-group="group.id" @click="edit(group)" :aria-label="'Edit ' + group.name"><x-icon name="pencil" class="size-3.5" /> Edit</button>
                                <button type="button" class="group-icon-button group-delete-action" @click="remove(group)" :aria-label="'Delete ' + group.name"><x-icon name="trash" class="size-4" /></button>
                            </div>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>
    <div class="flex flex-col items-center gap-3 px-6 py-16 text-center" x-show="filteredGroups.length === 0">
        <x-icon name="folder" class="mb-1 size-6 text-ink-soft" />
        <h3 class="font-medium text-ink" x-text="groups.length === 0 ? 'A place for every domain' : 'No groups match'"></h3>
        <p class="max-w-sm text-sm text-ink-soft" x-text="groups.length === 0 ? 'Create your first group to start organizing your domains.' : 'Try a different search or clear your filters to see all groups.'"></p>
        <button type="button" class="group-button" @click="groups.length === 0 ? openCreate() : clearFilters()" x-text="groups.length === 0 ? 'Create a group' : 'Clear filters'"></button>
    </div>
    <footer class="flex flex-wrap items-center justify-between gap-4 border-t border-neutral-200 dark:border-edge px-5 py-4 text-xs text-ink-soft">
        <p role="status" aria-live="polite"><span class="font-medium tabular-nums text-ink" x-text="resultStart + '–' + resultEnd"></span> of <span x-text="filteredGroups.length"></span> groups<span x-show="filteredGroups.length !== groups.length" x-text="' (' + groups.length + ' total)'"></span></p>
        <div class="flex flex-wrap items-center gap-4">
            <label class="flex items-center gap-2">Rows per page
                <select class="group-select py-1.5" x-model.number="pageSize" @change="page = 1"><option value="10">10</option><option value="25">25</option><option value="50">50</option></select>
            </label>
            <nav class="flex items-center gap-2" aria-label="Group pagination">
                <button type="button" class="group-icon-button" :disabled="page <= 1" @click="page--" aria-label="Previous page"><x-icon name="chevron" class="size-4 rotate-90" /></button>
                <span class="min-w-16 text-center tabular-nums" x-text="page + ' / ' + pageCount" aria-label="Current page"></span>
                <button type="button" class="group-icon-button" :disabled="page >= pageCount" @click="page++" aria-label="Next page"><x-icon name="chevron" class="size-4 -rotate-90" /></button>
            </nav>
        </div>
    </footer>
</section>

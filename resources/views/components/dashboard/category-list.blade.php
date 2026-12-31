<section class="overflow-hidden rounded-xl border border-neutral-200 dark:border-edge bg-white dark:bg-surface" aria-labelledby="category-table-heading">
    <x-dashboard.category-toolbar />
    <div class="overflow-x-auto" role="region" aria-label="Categories table" tabindex="0">
        <table class="category-table w-full min-w-[960px] table-fixed text-left text-sm">
            <caption class="sr-only">Category directory. Sort by name, slug, or owner using the column heading buttons.</caption>
            <thead>
                <tr>
                    @foreach (['name' => 'Name', 'slug' => 'Slug', 'owner' => 'Owner'] as $key => $label)
                        <th scope="col" class="{{ $key === 'owner' ? 'w-[13%]' : 'w-[20%]' }}" :aria-sort="sortState('{{ $key }}')">
                            <button type="button" class="category-sort" @click="sortBy('{{ $key }}')" :aria-label="'Sort {{ strtolower($label) }} ' + (sortKey === '{{ $key }}' && sortDirection === 'asc' ? 'descending' : 'ascending')">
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
                <template x-for="category in visibleCategories" :key="category.id">
                    <tr :data-category-row="category.id" tabindex="-1" :class="{ 'is-highlighted': highlightedId === category.id }">
                        <th scope="row" class="font-normal">
                            <span class="block font-medium break-words text-ink" x-text="category.name"></span>
                            <span class="mt-1.5 flex items-center gap-1.5 text-xs text-ink-soft" x-show="category.is_default"><x-icon name="lock" class="size-3" /> System default</span>
                        </th>
                        <td>
                            <div class="flex items-start gap-1.5">
                                <code class="min-w-0 pt-1.5 font-sans text-xs leading-5 break-all text-ink-soft" x-text="category.slug"></code>
                                <button type="button" class="category-icon-button shrink-0" @click="copySlug(category)" :aria-label="'Copy slug for ' + category.name" :title="copiedId === category.id ? 'Copied' : 'Copy slug'">
                                    <x-icon name="copy" class="size-3.5" x-show="copiedId !== category.id" />
                                    <x-icon name="check" class="size-3.5 text-teal-700 dark:text-success" x-show="copiedId === category.id" />
                                </button>
                            </div>
                            <span class="mt-1 block text-xs text-teal-700 dark:text-success" x-show="copiedId === category.id">Copied</span>
                            <span class="mt-1 block text-xs text-red-700 dark:text-danger" x-show="copyErrorId === category.id">Clipboard unavailable. Select and copy the slug manually.</span>
                        </td>
                        <td class="break-words text-ink-soft" x-text="owner(category)"></td>
                        <td>
                            <p class="whitespace-pre-line break-words text-ink-soft" :id="'category-description-' + category.id" x-text="!expandedIds.includes(category.id) && (category.description || '').length > 140 ? category.description.slice(0, 140) + '…' : category.description || 'No description'"></p>
                            <button type="button" class="mt-1.5 cursor-pointer text-xs font-medium text-ink underline decoration-neutral-300 underline-offset-4 hover:decoration-logo" x-show="(category.description || '').length > 140" @click="toggleDescription(category.id)" :aria-expanded="expandedIds.includes(category.id)" :aria-controls="'category-description-' + category.id" :aria-label="(expandedIds.includes(category.id) ? 'Show less description for ' : 'Show more description for ') + category.name" x-text="expandedIds.includes(category.id) ? 'Show less' : 'Show more'"></button>
                        </td>
                        <td class="text-right">
                            <span class="block text-xs leading-5 text-ink-soft" x-show="category.is_default">Protected category<br>Cannot edit or delete</span>
                            <div class="flex items-center justify-end gap-2" x-show="!category.is_default">
                                <button type="button" class="category-edit" :data-edit-category="category.id" @click="edit(category)" :aria-label="'Edit ' + category.name"><x-icon name="pencil" class="size-3.5" /> Edit</button>
                                <button type="button" class="category-icon-button category-delete-action" @click="remove(category)" :aria-label="'Delete ' + category.name"><x-icon name="trash" class="size-4" /></button>
                            </div>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>
    <div class="flex flex-col items-center gap-3 px-6 py-16 text-center" x-show="filteredCategories.length === 0">
        <x-icon name="tags" class="mb-1 size-6 text-ink-soft" />
        <h3 class="font-medium text-ink" x-text="categories.length === 0 ? 'A place for every domain' : 'No categories match'"></h3>
        <p class="max-w-sm text-sm text-ink-soft" x-text="categories.length === 0 ? 'Create your first category to start organizing your domains.' : 'Try a different search or clear your filters to see all categories.'"></p>
        <button type="button" class="category-button" @click="categories.length === 0 ? openCreate() : clearFilters()" x-text="categories.length === 0 ? 'Create a category' : 'Clear filters'"></button>
    </div>
    <footer class="flex flex-wrap items-center justify-between gap-4 border-t border-neutral-200 dark:border-edge px-5 py-4 text-xs text-ink-soft">
        <p role="status" aria-live="polite"><span class="font-medium tabular-nums text-ink" x-text="resultStart + '–' + resultEnd"></span> of <span x-text="filteredCategories.length"></span> categories<span x-show="filteredCategories.length !== categories.length" x-text="' (' + categories.length + ' total)'"></span></p>
        <div class="flex flex-wrap items-center gap-4">
            <label class="flex items-center gap-2">Rows per page
                <select class="category-select py-1.5" x-model.number="pageSize" @change="page = 1"><option value="10">10</option><option value="25">25</option><option value="50">50</option></select>
            </label>
            <nav class="flex items-center gap-2" aria-label="Category pagination">
                <button type="button" class="category-icon-button" :disabled="page <= 1" @click="page--" aria-label="Previous page"><x-icon name="chevron" class="size-4 rotate-90" /></button>
                <span class="min-w-16 text-center tabular-nums" x-text="page + ' / ' + pageCount" aria-label="Current page"></span>
                <button type="button" class="category-icon-button" :disabled="page >= pageCount" @click="page++" aria-label="Next page"><x-icon name="chevron" class="size-4 -rotate-90" /></button>
            </nav>
        </div>
    </footer>
</section>

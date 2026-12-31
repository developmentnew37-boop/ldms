<?php

namespace App\Http\Controllers;

use App\Exports\WpDomainsExport;
use App\Jobs\CheckWpDomainConnection;
use App\Jobs\DispatchWpDomainConnectionRechecks;
use App\Jobs\ToggleWpDomainBotsOnly;
use App\Jobs\ToggleWpDomainInspect;
use App\Models\User;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Models\WpImport;
use App\Services\QueueWpDomainConnectionCheck;
use App\Services\WpDomainListQuery;
use App\Support\DomainHost;
use App\Support\ReservedHost;
use App\Support\WpDomainHost;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class WpDomainController extends Controller
{
    private const PENDING_IDS_LIMIT = 100;

    private const TRANSFER_BATCH_LIMIT = 500;

    /**
     * @var list<int>
     */
    private const PER_PAGE_OPTIONS = [50, 100, 150];

    public function index(Request $request): View|JsonResponse
    {
        $user = $this->user($request);
        $filters = $this->listFilters($request);
        $page = $this->domainsPage($user, $filters);

        if ($this->wantsDomainListJson($request)) {
            return response()->json($page);
        }

        return view('admin.wp-domains', [
            'domains' => $page['domains'],
            'meta' => $page['meta'],
            'summary' => $page['summary'],
            'pendingIds' => $page['pending_ids'],
            'authUserId' => (int) $user->id,
            'listensAsAdmin' => $this->managesEveryDomain($user),
            'imports' => $this->importsFor($user),
            'categories' => $this->assignmentOptions($user, WpCategory::class),
            'groups' => $this->assignmentOptions($user, WpGroup::class),
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $user = $this->user($request);

        $query = WpDomain::query()
            ->with(['category:id,name', 'group:id,name'])
            ->orderByDesc('id');

        if (! $this->managesEveryDomain($user)) {
            $query->where('user_id', $user->id);
        }

        return Excel::download(
            new WpDomainsExport($query),
            'wp-domains-'.now()->format('Y-m-d-His').'.xlsx',
        );
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $attributes = $this->domainAttributes($request, $user);

        try {
            $domain = DB::transaction(function () use ($user, $attributes): WpDomain {
                $domain = $user->wpDomains()->create($attributes);
                WpGroup::query()->whereKey($attributes['wp_group_id'])->increment('total_domains');
                $domain->forceFill([
                    'check_generation' => (int) $domain->check_generation + 1,
                ])->refreshConnectionStatus()->save();
                CheckWpDomainConnection::dispatch($domain->id, (int) $domain->check_generation)->afterCommit();

                return $domain;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'A domain with this name already exists.',
            ]);
        }

        $domain->load(['category:id,name', 'group:id,name']);

        return response()->json([
            'message' => 'Domain created.',
            'domain' => $this->present($domain, $user),
        ], 201);
    }

    public function update(Request $request, WpDomain $domain): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeDomain($user, $domain);
        $attributes = $this->domainAttributes($request, $user, $domain);
        $oldGroupId = (int) $domain->wp_group_id;
        $recheck = $domain->name !== $attributes['name'] || array_key_exists('api_key', $attributes);

        try {
            DB::transaction(function () use ($domain, $attributes, $oldGroupId, $recheck): void {
                $domain->update($attributes);

                if ($recheck) {
                    $domain->forceFill([
                        'last_error' => null,
                        'last_health_error' => null,
                        'last_checked_at' => null,
                        'check_attempts' => 0,
                        'next_attempt_at' => null,
                        'check_started_at' => null,
                        'check_generation' => (int) $domain->check_generation + 1,
                    ])->refreshConnectionStatus()->save();
                }

                $newGroupId = (int) $attributes['wp_group_id'];

                if ($oldGroupId !== $newGroupId) {
                    WpGroup::query()->whereKey($oldGroupId)->where('total_domains', '>', 0)->decrement('total_domains');
                    WpGroup::query()->whereKey($newGroupId)->increment('total_domains');
                }

                if ($recheck) {
                    CheckWpDomainConnection::dispatch($domain->id, (int) $domain->check_generation)->afterCommit();
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'A domain with this name already exists.',
            ]);
        }

        $domain->refresh()->load(['category:id,name', 'group:id,name']);

        if ($this->managesEveryDomain($user)) {
            $domain->load('user:id,name');
        }

        return response()->json([
            'message' => 'Domain updated.',
            'domain' => $this->present($domain, $user),
        ]);
    }

    public function destroy(Request $request, WpDomain $domain): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeDomain($user, $domain);

        $domainIsInUse = DB::table('wp_batch_domains')->where('wp_domain_id', $domain->id)->exists();

        if ($domainIsInUse) {
            return response()->json([
                'message' => 'This domain is in use.',
            ], 422);
        }

        DB::transaction(function () use ($domain): void {
            WpGroup::query()->whereKey($domain->wp_group_id)->where('total_domains', '>', 0)->decrement('total_domains');
            $domain->delete();
        });

        return response()->json([
            'message' => 'Domain deleted.',
        ]);
    }

    public function retry(Request $request, WpDomain $domain): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeDomain($user, $domain);

        DB::transaction(function () use ($domain): void {
            app(QueueWpDomainConnectionCheck::class)->handle($domain);
        });

        $domain->refresh()->load(['category:id,name', 'group:id,name']);

        if ($this->managesEveryDomain($user)) {
            $domain->load('user:id,name');
        }

        return response()->json([
            'message' => 'Connection check queued.',
            'domain' => $this->present($domain, $user),
        ]);
    }

    public function bulkRetry(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validate([
            'domain_ids' => ['required', 'array', 'min:1', 'max:'.self::TRANSFER_BATCH_LIMIT],
            'domain_ids.*' => ['integer'],
        ], [
            'domain_ids.required' => 'Select at least one domain.',
            'domain_ids.min' => 'Select at least one domain.',
            'domain_ids.max' => 'Recheck at most '.self::TRANSFER_BATCH_LIMIT.' domains at a time.',
        ]);

        $domainIds = array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            $validated['domain_ids'],
        )));

        if ($domainIds === []) {
            throw ValidationException::withMessages([
                'domain_ids' => 'Select at least one domain.',
            ]);
        }

        $domains = $this->scopedDomainsQuery($user)
            ->whereKey($domainIds)
            ->get();

        if ($domains->count() !== count($domainIds)) {
            throw ValidationException::withMessages([
                'domain_ids' => 'One or more selected domains could not be found.',
            ]);
        }

        $queueCheck = app(QueueWpDomainConnectionCheck::class);

        DB::transaction(function () use ($domains, $queueCheck): void {
            foreach ($domains as $domain) {
                $queueCheck->handle($domain);
            }
        });

        $domains->each->refresh();
        $domains->load(['category:id,name', 'group:id,name']);

        if ($this->managesEveryDomain($user)) {
            $domains->load('user:id,name');
        }

        $count = $domains->count();

        return response()->json([
            'message' => 'Queued connection check for '.$count.' domain'.($count === 1 ? '' : 's').'.',
            'domains' => $domains
                ->map(fn (WpDomain $domain): array => $this->present($domain, $user))
                ->values()
                ->all(),
        ]);
    }

    public function recheckMatching(Request $request, WpDomainListQuery $listQuery): JsonResponse
    {
        $user = $this->user($request);
        $filters = $this->recheckFilters($request);
        $matching = $listQuery->matching($user, $filters);
        $count = (int) (clone $matching)->count();

        if ($count === 0) {
            return response()->json([
                'message' => 'No domains match the current filters.',
            ], 422);
        }

        $syncMax = max(1, (int) config('ldms.domain_recheck_sync_max', 500));

        if ($count <= $syncMax) {
            $queueCheck = app(QueueWpDomainConnectionCheck::class);

            $matching->orderBy('id')->chunkById(100, function ($domains) use ($queueCheck): void {
                foreach ($domains as $domain) {
                    $queueCheck->handle($domain);
                }
            });
        } else {
            DispatchWpDomainConnectionRechecks::dispatch($user->id, $filters);
        }

        return response()->json([
            'message' => 'Queued connection check for '.$count.' domain'.($count === 1 ? '' : 's').'.',
            'queued_count' => $count,
        ]);
    }

    public function inspect(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $request->validate([
            'block_inspect' => ['required', 'boolean'],
            'domain_ids' => ['sometimes', 'array', 'min:1', 'max:'.self::TRANSFER_BATCH_LIMIT],
            'domain_ids.*' => ['integer'],
        ], [
            'block_inspect.required' => 'Choose block or allow inspect.',
            'block_inspect.boolean' => 'Choose block or allow inspect.',
            'domain_ids.min' => 'Select at least one domain.',
            'domain_ids.max' => 'Update at most '.self::TRANSFER_BATCH_LIMIT.' domains at a time.',
        ]);
        $blockInspect = $request->boolean('block_inspect');
        $query = $this->toggleTargetQuery($request, $user);
        $count = (int) (clone $query)->count();

        if ($count === 0) {
            return response()->json([
                'message' => 'No WP domains to update.',
            ], 422);
        }

        $query->orderBy('id')->chunkById(100, function ($domains) use ($blockInspect): void {
            foreach ($domains as $domain) {
                ToggleWpDomainInspect::dispatch($domain->id, $blockInspect);
            }
        });

        $action = $blockInspect ? 'block inspect' : 'allow inspect';

        return response()->json([
            'message' => 'Queued '.$action.' for '.$count.' domain'.($count === 1 ? '' : 's').'.',
            'queued_count' => $count,
            'block_inspect' => $blockInspect,
        ]);
    }

    public function toggleInspect(Request $request, WpDomain $domain): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeDomain($user, $domain);
        $request->validate([
            'block_inspect' => ['required', 'boolean'],
        ], [
            'block_inspect.required' => 'Choose block or allow inspect.',
            'block_inspect.boolean' => 'Choose block or allow inspect.',
        ]);
        $blockInspect = $request->boolean('block_inspect');

        ToggleWpDomainInspect::dispatch($domain->id, $blockInspect);

        $domain->load(['category:id,name', 'group:id,name']);

        if ($this->managesEveryDomain($user)) {
            $domain->load('user:id,name');
        }

        return response()->json([
            'message' => $blockInspect ? 'Block inspect queued.' : 'Allow inspect queued.',
            'domain' => $this->present($domain, $user),
        ]);
    }

    public function botsOnly(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $request->validate([
            'bots_only' => ['required', 'boolean'],
            'domain_ids' => ['sometimes', 'array', 'min:1', 'max:'.self::TRANSFER_BATCH_LIMIT],
            'domain_ids.*' => ['integer'],
        ], [
            'bots_only.required' => 'Choose bots-only on or off.',
            'bots_only.boolean' => 'Choose bots-only on or off.',
            'domain_ids.min' => 'Select at least one domain.',
            'domain_ids.max' => 'Update at most '.self::TRANSFER_BATCH_LIMIT.' domains at a time.',
        ]);
        $botsOnly = $request->boolean('bots_only');
        $query = $this->toggleTargetQuery($request, $user);
        $count = (int) (clone $query)->count();

        if ($count === 0) {
            return response()->json([
                'message' => 'No WP domains to update.',
            ], 422);
        }

        $query->orderBy('id')->chunkById(100, function ($domains) use ($botsOnly): void {
            foreach ($domains as $domain) {
                ToggleWpDomainBotsOnly::dispatch($domain->id, $botsOnly);
            }
        });

        $action = $botsOnly ? 'bots-only on' : 'bots-only off';

        return response()->json([
            'message' => 'Queued '.$action.' for '.$count.' domain'.($count === 1 ? '' : 's').'.',
            'queued_count' => $count,
            'bots_only' => $botsOnly,
        ]);
    }

    public function toggleBotsOnly(Request $request, WpDomain $domain): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeDomain($user, $domain);
        $request->validate([
            'bots_only' => ['required', 'boolean'],
        ], [
            'bots_only.required' => 'Choose bots-only on or off.',
            'bots_only.boolean' => 'Choose bots-only on or off.',
        ]);
        $botsOnly = $request->boolean('bots_only');

        ToggleWpDomainBotsOnly::dispatch($domain->id, $botsOnly);

        $domain->load(['category:id,name', 'group:id,name']);

        if ($this->managesEveryDomain($user)) {
            $domain->load('user:id,name');
        }

        return response()->json([
            'message' => $botsOnly ? 'Bots-only on queued.' : 'Bots-only off queued.',
            'domain' => $this->present($domain, $user),
        ]);
    }

    public function connection(Request $request, WpDomain $domain): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeDomain($user, $domain);
        $domain->load(['category:id,name', 'group:id,name']);

        if ($this->managesEveryDomain($user)) {
            $domain->load('user:id,name');
        }

        return response()->json([
            'domain' => $this->present($domain, $user),
        ]);
    }

    public function transferOptions(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $search = trim((string) $request->string('q'));
        $perPage = (int) $request->integer('per_page', 50);

        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = 50;
        }

        $page = max(1, (int) $request->integer('page', 1));
        $query = $this->scopedDomainsQuery($user)->select(['wp_domains.id', 'wp_domains.name']);

        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where('wp_domains.name', 'ilike', $like);
        }

        $paginator = $query
            ->orderBy('wp_domains.name')
            ->orderByDesc('wp_domains.id')
            ->paginate($perPage, ['wp_domains.id', 'wp_domains.name'], 'page', $page);

        return response()->json([
            'domains' => $paginator->getCollection()
                ->map(fn (WpDomain $domain): array => [
                    'id' => (int) $domain->id,
                    'name' => $domain->name,
                ])
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function transferCategory(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $validated = $this->validateTransferPayload($request, 'category_id', 'Choose a category.');
        $categoryId = (int) $validated['category_id'];

        if (! $this->canAssign($user, WpCategory::class, $categoryId)) {
            throw ValidationException::withMessages([
                'category_id' => 'Choose a category you can use.',
            ]);
        }

        $resolved = $this->resolveTransferDomains(
            $user,
            $validated['domain_ids'],
            $validated['names'],
        );

        $alreadyInCategory = 0;
        $transferIds = [];

        if ($resolved['ids'] !== []) {
            $candidates = $this->scopedDomainsQuery($user)
                ->whereKey($resolved['ids'])
                ->get(['wp_domains.id', 'wp_domains.wp_category_id']);

            foreach ($candidates as $domain) {
                if ((int) $domain->wp_category_id === $categoryId) {
                    $alreadyInCategory++;

                    continue;
                }

                $transferIds[] = (int) $domain->id;
            }
        }

        if ($transferIds !== []) {
            WpDomain::query()
                ->whereKey($transferIds)
                ->update(['wp_category_id' => $categoryId]);
        }

        $transferred = count($transferIds);

        return response()->json([
            'message' => $this->transferResultMessage(
                $transferred,
                $alreadyInCategory,
                count($resolved['not_found']),
                $resolved['skipped'],
                'category',
            ),
            'transferred' => $transferred,
            'already_in_category' => $alreadyInCategory,
            'not_found' => $resolved['not_found'],
            'skipped' => $resolved['skipped'],
        ]);
    }

    public function transferGroup(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $validated = $this->validateTransferPayload($request, 'group_id', 'Choose a group.');
        $groupId = (int) $validated['group_id'];

        if (! $this->canAssign($user, WpGroup::class, $groupId)) {
            throw ValidationException::withMessages([
                'group_id' => 'Choose a group you can use.',
            ]);
        }

        $resolved = $this->resolveTransferDomains(
            $user,
            $validated['domain_ids'],
            $validated['names'],
        );

        $alreadyInGroup = 0;
        $transferIds = [];

        if ($resolved['ids'] !== []) {
            $candidates = $this->scopedDomainsQuery($user)
                ->whereKey($resolved['ids'])
                ->get(['wp_domains.id', 'wp_domains.wp_group_id']);

            foreach ($candidates as $domain) {
                if ((int) $domain->wp_group_id === $groupId) {
                    $alreadyInGroup++;

                    continue;
                }

                $transferIds[] = (int) $domain->id;
            }
        }

        if ($transferIds !== []) {
            DB::transaction(function () use ($transferIds, $groupId): void {
                $oldGroupIds = WpDomain::query()
                    ->whereKey($transferIds)
                    ->pluck('wp_group_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->unique()
                    ->values()
                    ->all();

                WpDomain::query()
                    ->whereKey($transferIds)
                    ->update(['wp_group_id' => $groupId]);

                foreach (array_values(array_unique([...$oldGroupIds, $groupId])) as $affectedGroupId) {
                    WpGroup::query()->whereKey($affectedGroupId)->update([
                        'total_domains' => WpDomain::query()->where('wp_group_id', $affectedGroupId)->count(),
                    ]);
                }
            });
        }

        $transferred = count($transferIds);

        return response()->json([
            'message' => $this->transferResultMessage(
                $transferred,
                $alreadyInGroup,
                count($resolved['not_found']),
                $resolved['skipped'],
                'group',
            ),
            'transferred' => $transferred,
            'already_in_group' => $alreadyInGroup,
            'not_found' => $resolved['not_found'],
            'skipped' => $resolved['skipped'],
        ]);
    }

    /**
     * @return array{q: string, connection: string, category_id: int|null, group_id: int|null, sort: string, direction: string, per_page: int, page: int}
     */
    private function listFilters(Request $request): array
    {
        $connection = (string) $request->string('connection', 'all');
        $allowedConnections = ['all', 'connected', 'checking', 'attention', 'host_pressure'];

        if (! in_array($connection, $allowedConnections, true)) {
            $connection = 'all';
        }

        $sort = (string) $request->string('sort', 'newest');
        $allowedSorts = ['newest', 'name', 'category', 'group', 'owner'];

        if (! in_array($sort, $allowedSorts, true)) {
            $sort = 'newest';
        }

        $direction = strtolower((string) $request->string('direction', 'asc')) === 'desc' ? 'desc' : 'asc';
        $perPage = (int) $request->integer('per_page', 50);

        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = 50;
        }

        $page = max(1, (int) $request->integer('page', 1));

        return [
            'q' => trim((string) $request->string('q')),
            'connection' => $connection,
            'category_id' => $this->optionalPositiveInt($request, 'category_id'),
            'group_id' => $this->optionalPositiveInt($request, 'group_id'),
            'sort' => $sort,
            'direction' => $direction,
            'per_page' => $perPage,
            'page' => $page,
        ];
    }

    private function optionalPositiveInt(Request $request, string $key): ?int
    {
        if (! $request->filled($key)) {
            return null;
        }

        $value = (int) $request->integer($key);

        return $value > 0 ? $value : null;
    }

    /**
     * @param  array{q: string, connection: string, category_id: int|null, group_id: int|null, sort: string, direction: string, per_page: int, page: int}  $filters
     * @return array{
     *     domains: list<array<string, mixed>>,
     *     meta: array{current_page: int, last_page: int, per_page: int, total: int, from: int|null, to: int|null, unfiltered_total: int},
     *     summary: array{connected: int, checking: int, attention: int, hostPressure: int},
     *     pending_ids: list<int>
     * }
     */
    private function domainsPage(User $user, array $filters): array
    {
        $summary = $this->summaryCountsFor($user, $filters);
        $paginator = $this->paginateDomains($user, $filters);

        return [
            'domains' => $paginator->getCollection()->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'unfiltered_total' => (int) $this->scopedDomainsQuery($user)->count(),
            ],
            'summary' => $summary,
            'pending_ids' => $this->pendingCheckingIdsFor($user, $filters),
        ];
    }

    /**
     * @param  array{q: string, connection: string, category_id: int|null, group_id: int|null, sort: string, direction: string, per_page: int, page: int}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function paginateDomains(User $user, array $filters): LengthAwarePaginator
    {
        $query = $this->scopedDomainsQuery($user)
            ->with(['category:id,name', 'group:id,name'])
            ->select('wp_domains.*');

        if ($this->managesEveryDomain($user)) {
            $query->with('user:id,name');
        }

        $this->applyDomainSearch($query, $filters['q'], $user);
        $this->applyCategoryGroupFilters($query, $filters['category_id'], $filters['group_id']);
        $this->applyConnectionFilter($query, $filters['connection']);
        $this->applyDomainSort($query, $filters['sort'], $filters['direction'], $user);

        /** @var LengthAwarePaginator<int, WpDomain> $paginator */
        $paginator = $query->paginate(
            perPage: $filters['per_page'],
            page: $filters['page'],
        );

        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (WpDomain $domain): array => $this->present($domain, $user, useStoredConnection: true),
            ),
        );

        return $paginator;
    }

    /**
     * @return Builder<WpDomain>
     */
    private function scopedDomainsQuery(User $user): Builder
    {
        $query = WpDomain::query();

        if (! $this->managesEveryDomain($user)) {
            $query->where('wp_domains.user_id', $user->id);
        }

        return $query;
    }

    /**
     * @return Builder<WpDomain>
     */
    private function toggleTargetQuery(Request $request, User $user): Builder
    {
        $query = $this->scopedDomainsQuery($user);

        if (! $request->exists('domain_ids')) {
            return $query;
        }

        $domainIds = array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            $request->input('domain_ids', []),
        )));

        $matched = (clone $query)->whereKey($domainIds)->count();

        if ($matched !== count($domainIds)) {
            throw ValidationException::withMessages([
                'domain_ids' => 'One or more selected domains could not be found.',
            ]);
        }

        return $query->whereKey($domainIds);
    }

    /**
     * Search name, notes, category, group, owner, and numeric last_error only.
     *
     * @param  Builder<WpDomain>  $query
     */
    private function applyDomainSearch(Builder $query, string $search, User $user): void
    {
        if ($search === '') {
            return;
        }

        $like = '%'.$search.'%';

        $query->where(function (Builder $builder) use ($like, $search, $user): void {
            $builder->where('wp_domains.name', 'ilike', $like)
                ->orWhere('wp_domains.notes', 'ilike', $like)
                ->orWhereHas('category', function (Builder $categoryQuery) use ($like): void {
                    $categoryQuery->where('name', 'ilike', $like);
                })
                ->orWhereHas('group', function (Builder $groupQuery) use ($like): void {
                    $groupQuery->where('name', 'ilike', $like);
                });

            if (ctype_digit($search)) {
                $builder->orWhere('wp_domains.last_error', (int) $search);
            }

            if ($this->managesEveryDomain($user)) {
                $builder->orWhereHas('user', function (Builder $ownerQuery) use ($like): void {
                    $ownerQuery->where('name', 'ilike', $like);
                });
            }
        });
    }

    /**
     * @param  Builder<WpDomain>  $query
     */
    private function applyCategoryGroupFilters(Builder $query, ?int $categoryId, ?int $groupId): void
    {
        if ($categoryId !== null) {
            $query->where('wp_domains.wp_category_id', $categoryId);
        }

        if ($groupId !== null) {
            $query->where('wp_domains.wp_group_id', $groupId);
        }
    }

    /**
     * @param  Builder<WpDomain>  $query
     */
    private function applyConnectionFilter(Builder $query, string $connection): void
    {
        match ($connection) {
            'connected' => $query->where('wp_domains.connection_status', WpDomain::CONNECTION_CONNECTED),
            'checking' => $query->where('wp_domains.connection_status', WpDomain::CONNECTION_CHECKING),
            'attention' => $query->whereNotIn('wp_domains.connection_status', [
                WpDomain::CONNECTION_CONNECTED,
                WpDomain::CONNECTION_CHECKING,
            ]),
            'host_pressure' => $query->whereIn('wp_domains.last_error', [503, 508]),
            default => null,
        };
    }

    /**
     * @param  Builder<WpDomain>  $query
     */
    private function applyDomainSort(Builder $query, string $sort, string $direction, User $user): void
    {
        if ($sort === 'newest') {
            $query->orderByDesc('wp_domains.id');

            return;
        }

        if ($sort === 'name') {
            $query->orderBy('wp_domains.name', $direction)->orderByDesc('wp_domains.id');

            return;
        }

        if ($sort === 'category') {
            $query->leftJoin('wp_categories', 'wp_categories.id', '=', 'wp_domains.wp_category_id')
                ->orderBy('wp_categories.name', $direction)
                ->orderByDesc('wp_domains.id');

            return;
        }

        if ($sort === 'group') {
            $query->leftJoin('wp_groups', 'wp_groups.id', '=', 'wp_domains.wp_group_id')
                ->orderBy('wp_groups.name', $direction)
                ->orderByDesc('wp_domains.id');

            return;
        }

        if ($sort === 'owner' && $this->managesEveryDomain($user)) {
            $query->leftJoin('users', 'users.id', '=', 'wp_domains.user_id')
                ->orderBy('users.name', $direction)
                ->orderByDesc('wp_domains.id');

            return;
        }

        $query->orderByDesc('wp_domains.id');
    }

    /**
     * @param  array{q: string, category_id: int|null, group_id: int|null}  $filters
     * @return array{connected: int, checking: int, attention: int, hostPressure: int}
     */
    private function summaryCountsFor(User $user, array $filters): array
    {
        $query = $this->scopedDomainsQuery($user);
        $this->applyDomainSearch($query, $filters['q'], $user);
        $this->applyCategoryGroupFilters($query, $filters['category_id'], $filters['group_id']);

        $row = $query
            ->toBase()
            ->selectRaw(
                'coalesce(sum(case when connection_status = ? then 1 else 0 end), 0) as connected,
                coalesce(sum(case when connection_status = ? then 1 else 0 end), 0) as checking,
                coalesce(sum(case when connection_status not in (?, ?) then 1 else 0 end), 0) as attention,
                coalesce(sum(case when last_error in (503, 508) then 1 else 0 end), 0) as host_pressure',
                [
                    WpDomain::CONNECTION_CONNECTED,
                    WpDomain::CONNECTION_CHECKING,
                    WpDomain::CONNECTION_CONNECTED,
                    WpDomain::CONNECTION_CHECKING,
                ],
            )
            ->first();

        return [
            'connected' => (int) ($row->connected ?? 0),
            'checking' => (int) ($row->checking ?? 0),
            'attention' => (int) ($row->attention ?? 0),
            'hostPressure' => (int) ($row->host_pressure ?? 0),
        ];
    }

    /**
     * @param  array{q: string, category_id: int|null, group_id: int|null}  $filters
     * @return list<int>
     */
    private function pendingCheckingIdsFor(User $user, array $filters): array
    {
        $query = $this->scopedDomainsQuery($user);
        $this->applyDomainSearch($query, $filters['q'], $user);
        $this->applyCategoryGroupFilters($query, $filters['category_id'], $filters['group_id']);

        return $query
            ->where('wp_domains.connection_status', WpDomain::CONNECTION_CHECKING)
            ->orderByDesc('wp_domains.id')
            ->limit(self::PENDING_IDS_LIMIT)
            ->pluck('wp_domains.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function wantsDomainListJson(Request $request): bool
    {
        // Browser navigations Prefer HTML Accept; Alpine fetch and getJson send application/json.
        return $request->wantsJson();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function importsFor(User $user): Collection
    {
        $query = WpImport::query()->orderByDesc('id');

        if ($this->managesEveryDomain($user)) {
            $query->with('user:id,name');
        } else {
            $query->where('user_id', $user->id);
        }

        return $query->get()
            ->map(fn (WpImport $import): array => $this->presentImport($import, $user))
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function presentImport(WpImport $import, User $viewer): array
    {
        $item = [
            'id' => $import->id,
            'filename' => $import->filename,
            'status' => $import->status,
            'total_rows' => (int) $import->total_rows,
            'rows_imported' => (int) $import->rows_imported,
            'rows_skipped' => (int) $import->rows_skipped,
            'created_at' => $import->created_at?->clone()->utc()->toIso8601String(),
            'updated_at' => $import->updated_at?->clone()->utc()->toIso8601String(),
        ];

        if ($this->managesEveryDomain($viewer)) {
            $item['owner'] = $import->user?->name ?? $viewer->name;
        }

        return $item;
    }

    /**
     * @param  class-string<Model>  $model
     * @return Collection<int, array{id: int, name: string, is_default: bool}>
     */
    private function assignmentOptions(User $user, string $model): Collection
    {
        $query = $model::query()->orderByDesc('is_default')->orderBy('name');

        if (! $this->managesEveryDomain($user)) {
            $query->where(function (Builder $query) use ($user): void {
                $query->where('is_default', true)
                    ->orWhere('user_id', $user->id);
            });
        }

        return $query->get(['id', 'name', 'is_default'])
            ->map(fn (Model $record): array => [
                'id' => (int) $record->getAttribute('id'),
                'name' => (string) $record->getAttribute('name'),
                'is_default' => (bool) $record->getAttribute('is_default'),
            ])
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(WpDomain $domain, User $viewer, bool $useStoredConnection = false): array
    {
        $item = [
            'id' => $domain->id,
            'name' => $domain->name,
            'notes' => $domain->notes,
            'category_id' => $domain->wp_category_id,
            'category' => $domain->category?->name ?? '',
            'group_id' => $domain->wp_group_id,
            'group' => $domain->group?->name ?? '',
            'last_error' => $domain->last_error !== null && $domain->last_error > 0 ? $domain->last_error : null,
            'last_error_label' => $domain->lastErrorLabel(),
            'check_attempts' => (int) $domain->check_attempts,
            'attempts_total' => $domain->attemptTotal(),
            'check_generation' => (int) $domain->check_generation,
            'next_attempt_at' => $domain->next_attempt_at?->clone()->utc()->toIso8601String(),
            'check_started_at' => $domain->check_started_at?->clone()->utc()->toIso8601String(),
            'updated_at' => $domain->updated_at?->clone()->utc()->toIso8601String(),
            'can_retry' => $domain->canRetry(),
            'show_hidden_links' => $domain->show_hidden_links,
            'visibility_error' => $domain->visibility_error,
            'visibility_checked_at' => $domain->visibility_checked_at?->clone()->utc()->toIso8601String(),
            'block_inspect' => $domain->block_inspect,
            'inspect_error' => $domain->inspect_error,
            'inspect_checked_at' => $domain->inspect_checked_at?->clone()->utc()->toIso8601String(),
            'bots_only' => $domain->bots_only,
            'bots_only_error' => $domain->bots_only_error,
            'bots_only_checked_at' => $domain->bots_only_checked_at?->clone()->utc()->toIso8601String(),
            ...($useStoredConnection ? $domain->listedConnectionState() : $domain->connectionState()),
        ];

        if ($this->managesEveryDomain($viewer)) {
            $item['owner'] = $domain->user?->name ?? $viewer->name;
        }

        return $item;
    }

    /**
     * @return array{name: string, api_url: string, category_id: int, group_id: int, notes: string|null, api_key?: string}
     */
    private function domainAttributes(Request $request, User $user, ?WpDomain $current = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'api_key' => [$current === null ? 'required' : 'nullable', 'string', 'max:1000'],
            'category_id' => ['required', 'integer'],
            'group_id' => ['required', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'name.required' => 'Enter a domain name.',
            'name.max' => 'Domain name must be 255 characters or fewer.',
            'api_key.required' => 'Enter an API key.',
            'api_key.max' => 'API key must be 1000 characters or fewer.',
            'category_id.required' => 'Choose a category.',
            'group_id.required' => 'Choose a group.',
            'notes.max' => 'Notes must be 500 characters or fewer.',
        ]);

        $host = DomainHost::normalize($validated['name']);

        if ($host === null) {
            throw ValidationException::withMessages([
                'name' => 'Enter a valid domain name.',
            ]);
        }

        $apiUrl = WpDomainHost::statusUrl($host);
        $nameAlreadyUsed = WpDomain::query()
            ->where(function (Builder $query) use ($host, $apiUrl): void {
                $query->where('name', $host)->orWhere('api_url', $apiUrl);
            })
            ->when($current !== null, fn (Builder $query): Builder => $query->whereKeyNot($current->id))
            ->exists();

        if ($nameAlreadyUsed) {
            throw ValidationException::withMessages([
                'name' => 'A domain with this name already exists.',
            ]);
        }

        if (ReservedHost::usedByLinkBatchesOrCampaigns($host)) {
            throw ValidationException::withMessages([
                'name' => ReservedHost::otherWorkspaceMessage(),
            ]);
        }

        $categoryId = (int) $validated['category_id'];
        $groupId = (int) $validated['group_id'];
        $errors = [];

        if (! $this->canAssign($user, WpCategory::class, $categoryId)) {
            $errors['category_id'] = 'Choose a category you can use.';
        }

        if (! $this->canAssign($user, WpGroup::class, $groupId)) {
            $errors['group_id'] = 'Choose a group you can use.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $notes = trim((string) ($validated['notes'] ?? ''));
        $apiKey = trim((string) ($validated['api_key'] ?? ''));

        if ($current === null && $apiKey === '') {
            throw ValidationException::withMessages([
                'api_key' => 'Enter an API key.',
            ]);
        }

        $attributes = [
            'name' => $host,
            'api_url' => $apiUrl,
            'wp_category_id' => $categoryId,
            'wp_group_id' => $groupId,
            'notes' => $notes === '' ? null : $notes,
        ];

        if ($apiKey !== '') {
            $attributes['api_key'] = $apiKey;
        }

        return $attributes;
    }

    /**
     * @return array{category_id?: int, group_id?: int, domain_ids: list<int>, names: list<string>}
     */
    private function validateTransferPayload(Request $request, string $targetKey, string $targetRequiredMessage): array
    {
        $validated = $request->validate([
            $targetKey => ['required', 'integer'],
            'domain_ids' => ['nullable', 'array', 'max:'.self::TRANSFER_BATCH_LIMIT],
            'domain_ids.*' => ['integer'],
            'names' => ['nullable', 'array', 'max:'.self::TRANSFER_BATCH_LIMIT],
            'names.*' => ['string', 'max:255'],
        ], [
            "{$targetKey}.required" => $targetRequiredMessage,
            'domain_ids.max' => 'Transfer at most '.self::TRANSFER_BATCH_LIMIT.' domains by id.',
            'names.max' => 'Paste at most '.self::TRANSFER_BATCH_LIMIT.' domain names.',
        ]);

        $domainIds = array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            $validated['domain_ids'] ?? [],
        )));
        $names = array_values($validated['names'] ?? []);

        if ($domainIds === [] && $names === []) {
            throw ValidationException::withMessages([
                'domain_ids' => 'Select domains or paste a name list.',
            ]);
        }

        return [
            $targetKey => (int) $validated[$targetKey],
            'domain_ids' => $domainIds,
            'names' => $names,
        ];
    }

    /**
     * @param  list<int>  $domainIds
     * @param  list<string>  $rawNames
     * @return array{ids: list<int>, not_found: list<string>, skipped: int}
     */
    private function resolveTransferDomains(User $user, array $domainIds, array $rawNames): array
    {
        $notFound = [];
        $skipped = 0;
        $resolvedIds = [];

        foreach ($domainIds as $domainId) {
            $domain = $this->scopedDomainsQuery($user)->whereKey($domainId)->first(['wp_domains.id']);

            if ($domain === null) {
                $skipped++;

                continue;
            }

            $resolvedIds[$domain->id] = true;
        }

        $normalizedByOriginal = [];

        foreach ($rawNames as $rawName) {
            $trimmed = trim($rawName);

            if ($trimmed === '') {
                continue;
            }

            $host = DomainHost::normalize($trimmed);

            if ($host === null) {
                $notFound[] = $trimmed;

                continue;
            }

            $normalizedByOriginal[$host] ??= $trimmed;
        }

        if ($normalizedByOriginal !== []) {
            $hosts = array_keys($normalizedByOriginal);
            $matchedByName = WpDomain::query()
                ->whereIn('name', $hosts)
                ->get(['id', 'name', 'user_id']);
            $matchedNames = [];

            foreach ($matchedByName as $domain) {
                $matchedNames[$domain->name] = $domain;
            }

            foreach ($normalizedByOriginal as $host => $original) {
                $domain = $matchedNames[$host] ?? null;

                if ($domain === null) {
                    $notFound[] = $original;

                    continue;
                }

                if (! $this->managesEveryDomain($user) && (int) $domain->user_id !== (int) $user->id) {
                    $skipped++;

                    continue;
                }

                $resolvedIds[$domain->id] = true;
            }
        }

        return [
            'ids' => array_map(static fn (int|string $id): int => (int) $id, array_keys($resolvedIds)),
            'not_found' => $notFound,
            'skipped' => $skipped,
        ];
    }

    private function transferResultMessage(
        int $transferred,
        int $alreadyInTarget,
        int $notFoundCount,
        int $skipped,
        string $targetLabel,
    ): string {
        $parts = [];

        if ($transferred > 0) {
            $parts[] = $transferred === 1
                ? '1 domain transferred.'
                : "{$transferred} domains transferred.";
        }

        if ($alreadyInTarget > 0) {
            $parts[] = $alreadyInTarget === 1
                ? "1 already in that {$targetLabel}."
                : "{$alreadyInTarget} already in that {$targetLabel}.";
        }

        if ($notFoundCount > 0) {
            $parts[] = $notFoundCount === 1
                ? '1 name not found.'
                : "{$notFoundCount} names not found.";
        }

        if ($skipped > 0) {
            $parts[] = $skipped === 1
                ? '1 domain skipped.'
                : "{$skipped} domains skipped.";
        }

        if ($parts === []) {
            return 'No domains transferred.';
        }

        return implode(' ', $parts);
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function canAssign(User $user, string $model, int $id): bool
    {
        $query = $model::query()->whereKey($id);

        if (! $this->managesEveryDomain($user)) {
            $query->where(function (Builder $query) use ($user): void {
                $query->where('is_default', true)
                    ->orWhere('user_id', $user->id);
            });
        }

        return $query->exists();
    }

    /**
     * @return array{q: string, connection: string, category_id: int|null, group_id: int|null}
     */
    private function recheckFilters(Request $request): array
    {
        $filters = $this->listFilters($request);

        return [
            'q' => $filters['q'],
            'connection' => $filters['connection'],
            'category_id' => $filters['category_id'],
            'group_id' => $filters['group_id'],
        ];
    }

    private function authorizeDomain(User $user, WpDomain $domain): void
    {
        if (! $this->managesEveryDomain($user) && (int) $domain->user_id !== (int) $user->id) {
            abort(404);
        }
    }

    private function managesEveryDomain(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'admin'], true);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        return $user;
    }
}

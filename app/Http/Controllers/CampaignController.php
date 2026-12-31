<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCampaignRequest;
use App\Jobs\AutoRetryPartialCampaigns;
use App\Jobs\DeleteCampaignFromSite;
use App\Jobs\DispatchCampaignDistribution;
use App\Jobs\RemoveCampaignLinksFromSite;
use App\Jobs\RemoveCampaignSite;
use App\Jobs\UpdateCampaignLinkOnSite;
use App\Models\Campaign;
use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\CampaignLink;
use App\Models\CampaignLinkRemoval;
use App\Models\CampaignLinkUpdate;
use App\Models\CampaignSite;
use App\Models\User;
use App\Services\CampaignLinkAssignment;
use App\Services\CreateCampaign;
use App\Services\FinalizeCampaignLinkRemoval;
use App\Services\ForceAbandonCampaignLinkOperation;
use App\Services\ForceAbandonCampaignSiteRemoteDelete;
use App\Services\RecordCampaignSiteChunkResult;
use App\Services\RetryFailedCampaignSites;
use App\Services\SyncCampaignDeletionWave;
use App\Support\CampaignAutoRetryLastRun;
use App\Support\CoalesceCampaignProgressUpdates;
use App\Support\CoalesceCampaignRemoteDeleteUpdates;
use App\Support\DistributionScheduler;
use App\Support\PresentCampaignDeletionProgress;
use App\Support\PresentCampaignLinkOperations;
use App\Support\PresentCampaignRemoteDelete;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

class CampaignController extends Controller
{
    public function index(Request $request): View
    {
        $user = $this->user($request);

        return view('admin.campaigns', [
            'campaigns' => $this->campaignsFor($user),
            'domains' => $this->domainsFor($user),
            'categories' => $this->assignmentOptions($user, CampaignCategory::class),
            'groups' => $this->assignmentOptions($user, CampaignGroup::class),
            'authUserId' => (int) $user->id,
            'listensAsAdmin' => $this->managesEveryDomain($user),
            'defaultChunksize' => max(1, (int) config('ldms.default_chunksize', 100)),
            'autoRetryLastRun' => $this->managesEveryDomain($user) ? CampaignAutoRetryLastRun::get() : null,
        ]);
    }

    public function store(StoreCampaignRequest $request, CreateCampaign $createCampaign): JsonResponse
    {
        $user = $this->user($request);
        $payload = $request->payload();

        $campaign = $createCampaign->handle(
            $user,
            $payload['name'],
            $payload['chunksize'],
            $payload['links_per_site'],
            $payload['description'],
            $payload['domain_ids'],
            $payload['pairs'],
        );

        $campaign->forceFill(['started_at' => now()])->save();
        DispatchCampaignDistribution::dispatch($campaign->id);

        $campaign->load('user:id,name');

        return response()->json([
            'message' => 'Campaign created.',
            'campaign' => $this->present($campaign, $user),
        ], 201);
    }

    public function show(Request $request, Campaign $campaign): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $campaign->load(['user:id,name', 'sites.domain:id,name']);

        return response()->json([
            'campaign' => $this->present($campaign, $user),
        ]);
    }

    public function analysis(Request $request, Campaign $campaign, RetryFailedCampaignSites $retryFailed): View
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $campaign->load(['user:id,name', 'sites.domain:id,name']);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $domainRows = $this->analysisDomainRows($campaign, $filters);
        $linkRows = $this->analysisLinkRows($campaign, $linksFilters);

        $tab = (string) $request->string('tab', 'domains');

        if (! in_array($tab, ['domains', 'links'], true)) {
            $tab = 'domains';
        }

        return view('admin.campaign-analysis', [
            'campaign' => $this->present($campaign, $user),
            'domainRows' => $domainRows,
            'linkRows' => $linkRows,
            'filters' => $filters,
            'linksFilters' => $linksFilters,
            'tab' => $tab,
            'retryableFailedDomains' => $retryFailed->retryableSiteCount($campaign),
            'authUserId' => (int) $user->id,
            'listensAsAdmin' => $this->managesEveryDomain($user),
        ]);
    }

    public function analysisLinks(Request $request, Campaign $campaign): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $linksFilters = $this->analysisLinksFilters($request);
        $linkRows = $this->analysisLinkRows($campaign, $linksFilters);

        return response()->json([
            'links' => $linkRows->items(),
            'meta' => [
                'current_page' => $linkRows->currentPage(),
                'last_page' => $linkRows->lastPage(),
                'per_page' => $linkRows->perPage(),
                'total' => $linkRows->total(),
                'from' => $linkRows->firstItem(),
                'to' => $linkRows->lastItem(),
                'q' => $linksFilters['q'],
                'prev_page_url' => $linkRows->previousPageUrl(),
                'next_page_url' => $linkRows->nextPageUrl(),
            ],
        ]);
    }

    public function analysisDomains(Request $request, Campaign $campaign): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $filters = $this->analysisFilters($request);
        $domainRows = $this->analysisDomainRows($campaign, $filters);

        return response()->json([
            'domains' => $domainRows->items(),
            'meta' => [
                'current_page' => $domainRows->currentPage(),
                'last_page' => $domainRows->lastPage(),
                'per_page' => $domainRows->perPage(),
                'total' => $domainRows->total(),
                'from' => $domainRows->firstItem(),
                'to' => $domainRows->lastItem(),
                'q' => $filters['q'],
                'status' => $filters['status'],
                'prev_page_url' => $domainRows->previousPageUrl(),
                'next_page_url' => $domainRows->nextPageUrl(),
            ],
        ]);
    }

    public function pause(Request $request, Campaign $campaign): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        if ($campaign->completed_at !== null) {
            return response()->json([
                'message' => 'Completed campaigns cannot be paused.',
            ], 422);
        }

        if ($campaign->hasActiveDeletionWork()) {
            return response()->json([
                'message' => 'Finish or cancel deletion work before pausing distribution.',
                'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
            ], 422);
        }

        if ($campaign->isPaused()) {
            return response()->json([
                'message' => 'This campaign is already paused.',
                'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
            ], 422);
        }

        $campaign->forceFill(['paused_at' => now()])->save();
        $this->notifyProgress((int) $campaign->id);

        return response()->json([
            'message' => 'Distribution paused.',
            'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
        ]);
    }

    public function resume(Request $request, Campaign $campaign): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        if ($campaign->completed_at !== null) {
            return response()->json([
                'message' => 'Completed campaigns cannot be resumed.',
            ], 422);
        }

        if ($campaign->hasActiveDeletionWork()) {
            return response()->json([
                'message' => 'Finish or cancel deletion work before resuming distribution.',
                'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
            ], 422);
        }

        if (! $campaign->isPaused()) {
            return response()->json([
                'message' => 'This campaign is not paused.',
                'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
            ], 422);
        }

        $campaign->forceFill(['paused_at' => null])->save();

        if ($campaign->started_at === null) {
            DispatchCampaignDistribution::dispatch((int) $campaign->id);
        } else {
            DistributionScheduler::forCampaigns()->fillForParent((int) $campaign->id);
        }

        $this->notifyProgress((int) $campaign->id);

        return response()->json([
            'message' => 'Distribution resumed.',
            'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
        ]);
    }

    public function retryFailed(Request $request, Campaign $campaign, RetryFailedCampaignSites $retryFailed): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'domains');
        $analysisParams = $this->analysisQueryParams($campaign, $filters, $linksFilters, $tab);
        $wantsJson = $request->expectsJson();

        if ($campaign->isPaused()) {
            $message = 'Resume distribution before retrying failed domains.';

            if ($wantsJson) {
                return response()->json([
                    'message' => $message,
                    'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
                ], 422);
            }

            return redirect()
                ->route('admin.campaigns.analysis', $analysisParams)
                ->with('toast', [
                    'message' => $message,
                    'type' => 'warning',
                ]);
        }

        if ($campaign->hasActiveDeletionWork()) {
            $message = 'Finish or cancel deletion work before retrying distribution.';

            if ($wantsJson) {
                return response()->json([
                    'message' => $message,
                    'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
                ], 422);
            }

            return redirect()
                ->route('admin.campaigns.analysis', $analysisParams)
                ->with('toast', [
                    'message' => $message,
                    'type' => 'warning',
                ]);
        }

        $count = $retryFailed->handle($campaign);

        if ($count > 0) {
            $this->notifyProgress((int) $campaign->id);
        }

        $message = $count === 0
            ? 'No failed domains to retry.'
            : 'Queued retry for '.$count.' failed domain(s).';
        $type = $count === 0 ? 'warning' : 'success';

        if ($wantsJson) {
            $campaign->refresh()->load(['user:id,name', 'sites.domain:id,name']);

            return response()->json([
                'message' => $message,
                'type' => $type,
                'campaign' => $this->present($campaign, $user),
            ]);
        }

        return redirect()
            ->route('admin.campaigns.analysis', $analysisParams)
            ->with('toast', [
                'message' => $message,
                'type' => $type,
            ]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function campaignsFor(User $user): Collection
    {
        $query = Campaign::query()
            ->with('sites.domain:id,name')
            ->orderByDesc('id');

        if ($this->managesEveryDomain($user)) {
            $query->with('user:id,name');
        } else {
            $query->where('user_id', $user->id);
        }

        return $query->get()
            ->map(fn (Campaign $campaign): array => $this->present($campaign, $user))
            ->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function domainsFor(User $user): Collection
    {
        $query = CampaignDomain::query()
            ->with(['category:id,name', 'group:id,name'])
            ->orderByDesc('id');

        if (! $this->managesEveryDomain($user)) {
            $query->where('user_id', $user->id);
        }

        return $query->get()
            ->map(fn (CampaignDomain $domain): array => [
                'id' => $domain->id,
                'name' => $domain->name,
                'category_id' => (int) $domain->campaign_category_id,
                'category' => $domain->category?->name ?? '',
                'group_id' => (int) $domain->campaign_group_id,
                'group' => $domain->group?->name ?? '',
                ...$domain->connectionState(),
            ])
            ->values();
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
    private function present(Campaign $campaign, User $viewer): array
    {
        $totalLinks = (int) $campaign->total_links;
        $totalDomains = (int) $campaign->total_domains;
        $deliveryTotal = $this->assignedDeliveryTotal($campaign);
        $processed = (int) $campaign->processed_count;
        $success = (int) $campaign->success_count;
        $failed = (int) $campaign->failed_count;
        $remaining = max(0, $deliveryTotal - $processed);
        $retryableFailedDomains = app(RetryFailedCampaignSites::class)->retryableSiteCount($campaign);

        $item = [
            'id' => $campaign->id,
            'name' => $campaign->name,
            'slug' => $campaign->slug,
            'description' => $campaign->description,
            'chunksize' => (int) $campaign->chunksize,
            'links_per_site' => (int) $campaign->links_per_site,
            'total_links' => $totalLinks,
            'total_domains' => $totalDomains,
            'delivery_total' => $deliveryTotal,
            'processed_count' => $processed,
            'success_count' => $success,
            'failed_count' => $failed,
            'remaining_count' => $remaining,
            'status' => $this->statusLabel($campaign, $deliveryTotal, $processed, $failed),
            'paused_at' => $campaign->paused_at?->clone()->utc()->toIso8601String(),
            'is_paused' => $campaign->isPaused(),
            'can_pause' => $campaign->canPause(),
            'can_resume' => $campaign->canResume(),
            'completed_at' => $campaign->completed_at?->clone()->utc()->toIso8601String(),
            'deletion_status' => $campaign->deletion_status,
            'has_active_remote_delete' => $campaign->hasActiveRemoteDelete(),
            'has_active_domain_removal' => $campaign->hasActiveDomainRemoval(),
            'has_active_link_removal' => $campaign->hasActiveLinkRemoval(),
            'has_active_link_update' => $campaign->hasActiveLinkUpdate(),
            'has_active_deletion_work' => $campaign->hasActiveDeletionWork(),
            'can_remove_domains' => ! $campaign->hasActiveDeletionWork(),
            'can_remove_links' => $campaign->completed_at !== null && ! $campaign->hasActiveDeletionWork(),
            'can_update_links' => $campaign->completed_at !== null && ! $campaign->hasActiveDeletionWork(),
            'retryable_failed_domains' => $retryableFailedDomains,
            'can_retry_failed' => $retryableFailedDomains > 0
                && ! $campaign->isPaused()
                && ! $campaign->hasActiveDeletionWork(),
            'has_distributed_links' => $success > 0,
            'sites' => $this->presentSitesSummary($campaign),
            'created_at' => $campaign->created_at?->clone()->utc()->toIso8601String(),
            'updated_at' => $campaign->updated_at?->clone()->utc()->toIso8601String(),
            'remote_delete' => $this->presentRemoteDelete($campaign),
            'link_removal' => $this->presentLinkRemoval($campaign),
            'link_update' => $this->presentLinkUpdate($campaign),
            'deletion_progress' => PresentCampaignDeletionProgress::from($campaign),
        ];

        if ($this->managesEveryDomain($viewer)) {
            $item['owner'] = $campaign->user?->name ?? $viewer->name;
        }

        return $item;
    }

    private function assignedDeliveryTotal(Campaign $campaign): int
    {
        if ($campaign->relationLoaded('sites')) {
            return (int) $campaign->sites->sum('total_links');
        }

        return (int) CampaignSite::query()->where('campaign_id', $campaign->id)->sum('total_links');
    }

    /**
     * @return array{finished: int, failed: int, queued: int, processing: int, total: int}
     */
    private function presentSitesSummary(Campaign $campaign): array
    {
        $finished = 0;
        $failed = 0;
        $queued = 0;
        $processing = 0;

        $rows = $campaign->relationLoaded('sites')
            ? $campaign->sites
            : CampaignSite::query()
                ->where('campaign_id', $campaign->id)
                ->get(['completed_at', 'completed_links', 'failed_links', 'total_links']);

        foreach ($rows as $site) {
            $completedLinks = (int) $site->completed_links;
            $failedLinks = (int) $site->failed_links;
            $totalLinks = (int) $site->total_links;
            $isFinished = $site->completed_at !== null;

            if (! $isFinished) {
                if (($completedLinks + $failedLinks) === 0) {
                    $queued++;
                } else {
                    $processing++;
                }

                continue;
            }

            if ($totalLinks > 0 && $failedLinks === $totalLinks) {
                $failed++;

                continue;
            }

            $finished++;
        }

        return [
            'finished' => $finished,
            'failed' => $failed,
            'queued' => $queued,
            'processing' => $processing,
            'total' => $finished + $failed + $queued + $processing,
        ];
    }

    private function statusLabel(Campaign $campaign, int $deliveryTotal, int $processed, int $failed): string
    {
        if ($campaign->isPaused()) {
            return 'Paused';
        }

        if ($processed === 0) {
            return $campaign->started_at !== null ? 'Processing' : 'Queued';
        }

        if ($processed < $deliveryTotal) {
            return 'Processing';
        }

        if ($failed === 0) {
            return 'Completed';
        }

        if ($failed === $deliveryTotal) {
            return 'Failed';
        }

        return 'Completed with failures';
    }

    private function notifyProgress(int $campaignId): void
    {
        app(CoalesceCampaignProgressUpdates::class)->push($campaignId);
    }

    /**
     * @return array{q: string, status: string, per_page: int}
     */
    private function analysisFilters(Request $request): array
    {
        $status = (string) $request->string('status', 'all');
        $allowedStatuses = [
            'all',
            'queued',
            'processing',
            'completed',
            'failed',
            'completed_with_failures',
            'links_deleted',
            'deleting_links',
            'delete_failed',
        ];

        if (! in_array($status, $allowedStatuses, true)) {
            $status = 'all';
        }

        $perPage = (int) $request->integer('per_page', 25);

        if (! in_array($perPage, [10, 25, 50], true)) {
            $perPage = 25;
        }

        return [
            'q' => trim((string) $request->string('q')),
            'status' => $status,
            'per_page' => $perPage,
        ];
    }

    /**
     * @return array{q: string, per_page: int}
     */
    private function analysisLinksFilters(Request $request): array
    {
        $perPage = (int) $request->integer('links_per_page', 25);

        if (! in_array($perPage, [10, 25, 50], true)) {
            $perPage = 25;
        }

        return [
            'q' => trim((string) $request->string('links_q')),
            'per_page' => $perPage,
        ];
    }

    /**
     * @param  array{q: string, status: string, per_page: int}  $filters
     * @param  array{q: string, per_page: int}  $linksFilters
     * @return array{campaign: Campaign, q: string, status: string, per_page: int, links_q: string, links_per_page: int, tab?: string}
     */
    private function analysisQueryParams(Campaign $campaign, array $filters, array $linksFilters, string $tab = 'domains'): array
    {
        return [
            'campaign' => $campaign,
            'q' => $filters['q'],
            'status' => $filters['status'],
            'per_page' => $filters['per_page'],
            'links_q' => $linksFilters['q'],
            'links_per_page' => $linksFilters['per_page'],
            'tab' => $tab,
        ];
    }

    /**
     * @param  array{q: string, per_page: int}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function analysisLinkRows(Campaign $campaign, array $filters): LengthAwarePaginator
    {
        $query = CampaignLink::query()
            ->where('campaign_id', $campaign->id)
            ->orderBy('id')
            ->select(['id', 'keyword', 'link', 'nofollow']);

        if ($filters['q'] !== '') {
            $search = $filters['q'];

            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('keyword', 'ilike', '%'.$search.'%')
                    ->orWhere('link', 'ilike', '%'.$search.'%');
            });
        }

        /** @var LengthAwarePaginator<int, CampaignLink> $paginator */
        $paginator = $query
            ->paginate($filters['per_page'], ['*'], 'links_page')
            ->withQueryString();

        $from = (int) ($paginator->firstItem() ?? 1);

        $paginator->setCollection(
            $paginator->getCollection()->values()->map(function (CampaignLink $link, int $index) use ($from): array {
                return [
                    'serial' => $from + $index,
                    'id' => (int) $link->id,
                    'keyword' => (string) $link->keyword,
                    'url' => (string) $link->link,
                    'nofollow' => (bool) $link->nofollow,
                ];
            }),
        );

        return $paginator;
    }

    /**
     * @param  array{q: string, status: string, per_page: int}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function analysisDomainRows(Campaign $campaign, array $filters): LengthAwarePaginator
    {
        $query = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->with('domain:id,name')
            ->orderBy('id');

        if ($filters['q'] !== '') {
            $search = $filters['q'];

            $query->where(function (Builder $builder) use ($search): void {
                $builder->whereHas('domain', function (Builder $domainQuery) use ($search): void {
                    $domainQuery->where('name', 'ilike', '%'.$search.'%');
                });

                if (ctype_digit($search)) {
                    $builder->orWhere('campaign_domain_id', (int) $search);
                }
            });
        }

        $this->applyDomainStatusFilter($query, $filters['status']);

        /** @var LengthAwarePaginator<int, CampaignSite> $paginator */
        $paginator = $query->paginate($filters['per_page'])->withQueryString();

        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (CampaignSite $site): array => $this->presentCampaignSite($campaign, $site),
            ),
        );

        return $paginator;
    }

    /**
     * @param  Builder<CampaignSite>  $query
     */
    private function applyDomainStatusFilter(Builder $query, string $status): void
    {
        match ($status) {
            'queued' => $query
                ->whereNull('completed_at')
                ->whereRaw('(completed_links + failed_links) = 0'),
            'processing' => $query
                ->whereNull('completed_at')
                ->whereRaw('(completed_links + failed_links) > 0'),
            'failed' => $query
                ->whereNotNull('completed_at')
                ->where('total_links', '>', 0)
                ->whereColumn('failed_links', 'total_links'),
            'completed_with_failures' => $query
                ->whereNotNull('completed_at')
                ->where('failed_links', '>', 0)
                ->where(function (Builder $builder): void {
                    $builder->where('total_links', '=', 0)
                        ->orWhereColumn('failed_links', '<', 'total_links');
                }),
            'completed' => $query
                ->whereNotNull('completed_at')
                ->where('failed_links', 0),
            'links_deleted' => $query->where('remote_delete_status', 'succeeded'),
            'deleting_links' => $query->whereIn('remote_delete_status', ['pending', 'running']),
            'delete_failed' => $query->where('remote_delete_status', 'failed'),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function presentCampaignSite(Campaign $campaign, CampaignSite $site): array
    {
        $totalLinks = (int) $site->total_links;
        $completedLinks = (int) $site->completed_links;
        $failedLinks = (int) $site->failed_links;
        $distributionStatus = $this->domainStatusLabel(
            $site->completed_at !== null,
            $completedLinks,
            $failedLinks,
            $totalLinks,
        );
        $status = $this->domainRemoteDeleteStatusLabel($site) ?? $distributionStatus;
        $error = $this->domainErrorMessage($site);
        $remoteError = trim((string) ($site->remote_delete_error ?? ''));

        if ($site->remote_delete_status !== null && $remoteError !== '') {
            $error = $remoteError;
        }

        $remoteDeleteExpected = max(0, (int) $site->remote_delete_expected);
        $remoteDeletedRaw = (int) $site->remote_deleted_count;
        $remoteDeletedCount = $remoteDeleteExpected > 0
            ? min($remoteDeletedRaw, $remoteDeleteExpected)
            : 0;
        $canRetry = $this->canRetryDomainRemoteDelete($site);

        return [
            'id' => (int) $site->campaign_domain_id,
            'name' => $site->domain?->name ?: 'domain-'.$site->campaign_domain_id,
            'completed_links' => $completedLinks,
            'failed_links' => $failedLinks,
            'total_links' => $totalLinks,
            'completed_chunks' => (int) $site->completed_chunks,
            'failed_chunks' => (int) $site->failed_chunks,
            'total_chunks' => (int) $site->total_chunks,
            'attempts' => (int) $site->attempts,
            'remote_delete_attempts' => (int) $site->remote_delete_attempts,
            'remote_delete_expected' => $remoteDeleteExpected,
            'remote_deleted_count' => $remoteDeletedCount,
            'completed_at' => $site->completed_at?->clone()->utc()->toIso8601String(),
            'status' => $status,
            'distribution_status' => $distributionStatus,
            'error' => $error,
            'can_retry_remote_delete' => $canRetry,
            'can_force_abandon_remote_delete' => $this->canForceAbandonDomainRemoteDelete($campaign, $site),
            'next_attempt_at' => $site->next_attempt_at?->clone()->utc()->toIso8601String(),
            'next_attempt_label' => $this->nextAttemptLabel($site, $status, $error, $canRetry),
        ];
    }

    private function domainRemoteDeleteStatusLabel(CampaignSite $site): ?string
    {
        return match ($site->remote_delete_status) {
            'succeeded' => 'Links deleted',
            'pending', 'running' => 'Deleting links',
            'failed' => 'Delete failed',
            default => null,
        };
    }

    private function canRetryDomainRemoteDelete(CampaignSite $site): bool
    {
        $status = $site->remote_delete_status;

        if ($status === 'failed') {
            return true;
        }

        return in_array($status, ['pending', 'running'], true)
            && (int) $site->remote_delete_attempts > 0;
    }

    private function canForceAbandonDomainRemoteDelete(Campaign $campaign, CampaignSite $site): bool
    {
        if (! $campaign->hasActiveDomainRemoval() && ! $campaign->hasActiveRemoteDelete()) {
            return false;
        }

        $status = $site->remote_delete_status;
        $maxAttempts = (int) config('campaign_deletion.max_send_attempts', 5);
        $attempts = (int) $site->remote_delete_attempts;

        if ($status === 'failed') {
            return true;
        }

        return in_array($status, ['pending', 'running'], true) && $attempts >= $maxAttempts;
    }

    private function domainErrorMessage(CampaignSite $site): ?string
    {
        $lastError = trim((string) ($site->last_error ?? ''));

        if ($lastError !== '') {
            return $lastError;
        }

        $failedData = $site->failed_links_chunks_data ?? [];

        if (! is_array($failedData) || $failedData === []) {
            return null;
        }

        foreach (array_reverse($failedData, true) as $detail) {
            if (! is_array($detail)) {
                continue;
            }

            $reason = trim((string) ($detail['reason'] ?? ''));

            if ($reason !== '') {
                return $reason;
            }
        }

        return null;
    }

    private function nextAttemptLabel(CampaignSite $site, string $status, ?string $error, bool $canRetry): ?string
    {
        if ($site->next_attempt_at !== null && $site->next_attempt_at->isFuture()) {
            $seconds = max(1, $site->next_attempt_at->getTimestamp() - now()->getTimestamp());

            if ($seconds >= 60) {
                $minutes = (int) ceil($seconds / 60);

                return 'in '.$minutes.' '.($minutes === 1 ? 'minute' : 'minutes');
            }

            return 'in '.$seconds.' '.($seconds === 1 ? 'second' : 'seconds');
        }

        if ($canRetry) {
            return null;
        }

        if (($status === 'Failed' || $status === 'Delete failed') && $error !== null) {
            return 'No more retries';
        }

        return null;
    }

    private function domainStatusLabel(bool $finished, int $completedLinks, int $failedLinks, int $totalLinks): string
    {
        if (! $finished) {
            return ($completedLinks + $failedLinks) === 0 ? 'Queued' : 'Processing';
        }

        if ($failedLinks === $totalLinks && $totalLinks > 0) {
            return 'Failed';
        }

        if ($failedLinks > 0) {
            return 'Completed with failures';
        }

        return 'Completed';
    }

    private function authorizeCampaign(User $user, Campaign $campaign): void
    {
        if (! $this->managesEveryDomain($user) && (int) $campaign->user_id !== (int) $user->id) {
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

    public function autoRetryPartial(Request $request): RedirectResponse
    {
        $user = $this->user($request);

        if (! $this->managesEveryDomain($user)) {
            abort(403);
        }

        if (Cache::get('campaign_auto_retry.running') === true) {
            return redirect()
                ->route('admin.campaigns.index')
                ->with('toast', [
                    'message' => 'Auto-retry is already running.',
                    'type' => 'warning',
                ]);
        }

        AutoRetryPartialCampaigns::dispatch(true);

        $message = 'Auto-retry started.';
        $type = 'success';

        if (config('queue.default') === 'sync') {
            $summary = CampaignAutoRetryLastRun::get();
            $status = is_array($summary) ? (string) ($summary['status'] ?? 'started') : 'started';
            $message = is_array($summary) ? (string) ($summary['message'] ?? $message) : $message;
            $type = $status === 'started' ? 'success' : 'warning';
        }

        return redirect()
            ->route('admin.campaigns.index')
            ->with('toast', [
                'message' => $message,
                'type' => $type,
            ]);
    }

    /**
     * Per-site detail page for the active link-remove or URL-update wave.
     * Rows come from PresentCampaignLinkOperations.
     */
    public function linkOperations(Request $request, Campaign $campaign): View
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $campaign->load('user:id,name');
        $filters = PresentCampaignLinkOperations::filtersFromRequest(
            (string) $request->string('status', 'all'),
            (int) $request->integer('per_page', 50),
        );
        $wave = PresentCampaignLinkOperations::waveType($campaign);
        $rows = $wave === null
            ? null
            : PresentCampaignLinkOperations::paginate($campaign, $wave, $filters);
        $presented = $this->present($campaign, $user);

        return view('admin.campaign-link-operations', [
            'campaign' => $presented,
            'wave' => $wave,
            'filters' => $filters,
            'rows' => $rows,
            'summary' => $wave === PresentCampaignLinkOperations::WAVE_UPDATE
                ? ($presented['link_update'] ?? null)
                : ($presented['link_removal'] ?? null),
            'authUserId' => (int) $user->id,
            'listensAsAdmin' => $this->managesEveryDomain($user),
        ]);
    }

    /** JSON page of link-op rows (filters: status, per_page). */
    public function linkOperationsRows(Request $request, Campaign $campaign): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $filters = PresentCampaignLinkOperations::filtersFromRequest(
            (string) $request->string('status', 'all'),
            (int) $request->integer('per_page', 50),
        );
        $wave = PresentCampaignLinkOperations::waveType($campaign);
        $presented = $this->present($campaign, $user);

        if ($wave === null) {
            return response()->json([
                'wave' => null,
                'rows' => [],
                'summary' => null,
                'deletion_status' => $campaign->deletion_status,
                'has_active_link_removal' => (bool) ($presented['has_active_link_removal'] ?? false),
                'has_active_link_update' => (bool) ($presented['has_active_link_update'] ?? false),
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $filters['per_page'],
                    'total' => 0,
                    'from' => null,
                    'to' => null,
                    'status' => $filters['status'],
                    'prev_page_url' => null,
                    'next_page_url' => null,
                ],
            ]);
        }

        $rows = PresentCampaignLinkOperations::paginate($campaign, $wave, $filters);
        $summary = $wave === PresentCampaignLinkOperations::WAVE_UPDATE
            ? ($presented['link_update'] ?? null)
            : ($presented['link_removal'] ?? null);

        return response()->json([
            'wave' => $wave,
            'rows' => $rows->items(),
            'summary' => $summary,
            'deletion_status' => $campaign->deletion_status,
            'has_active_link_removal' => (bool) ($presented['has_active_link_removal'] ?? false),
            'has_active_link_update' => (bool) ($presented['has_active_link_update'] ?? false),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
                'from' => $rows->firstItem(),
                'to' => $rows->lastItem(),
                'status' => $filters['status'],
                'prev_page_url' => $rows->previousPageUrl(),
                'next_page_url' => $rows->nextPageUrl(),
            ],
        ]);
    }

    public function destroy(Request $request, Campaign $campaign): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $validated = $request->validate([
            'mode' => ['required', Rule::in(['local', 'remote'])],
        ]);

        $mode = $validated['mode'];

        if ($mode === 'local') {
            if ($campaign->hasActiveDeletionWork()) {
                return response()->json([
                    'message' => 'Cancel deletion work before deleting this campaign locally.',
                ], 422);
            }

            $campaign->delete();

            return response()->json([
                'message' => 'Campaign deleted.',
            ]);
        }

        if ($campaign->hasActiveDeletionWork()) {
            return response()->json([
                'message' => 'Deletion work is already in progress for this campaign.',
                'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
            ], 422);
        }

        if ($campaign->isPaused()) {
            return response()->json([
                'message' => 'Resume or finish distribution before deleting from remote sites.',
            ], 422);
        }

        if ($campaign->completed_at === null) {
            return response()->json([
                'message' => 'Wait for distribution to finish before deleting from remote sites.',
            ], 422);
        }

        $campaign->load('sites.domain:id,name');

        if ($campaign->sites->isEmpty()) {
            $campaign->delete();

            return response()->json([
                'message' => 'Campaign deleted.',
            ]);
        }

        $this->startRemoteDelete($campaign);

        if (! Campaign::query()->whereKey($campaign->id)->exists()) {
            return response()->json([
                'message' => 'Campaign deleted.',
            ]);
        }

        $campaign->load(['user:id,name', 'sites.domain:id,name']);

        return response()->json([
            'message' => 'Remote deletion started.',
            'campaign' => $this->present($campaign, $user),
        ]);
    }

    /** Re-queue failed full-batch remote wipe domains. */
    public function retryRemoteDelete(Request $request, Campaign $campaign): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        if (! $campaign->hasActiveRemoteDelete()) {
            return response()->json([
                'message' => 'Remote deletion is not active for this campaign.',
            ], 422);
        }

        $failed = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->where('remote_delete_status', 'failed')
            ->get();

        if ($failed->isEmpty()) {
            return response()->json([
                'message' => 'No failed remote deletions to retry.',
                'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
            ], 422);
        }

        $campaign->forceFill(['deletion_status' => 'deleting_remote'])->save();

        foreach ($failed as $site) {
            $site->forceFill([
                'remote_delete_status' => 'pending',
                'remote_delete_attempts' => 0,
                'remote_delete_error' => null,
                'next_attempt_at' => null,
            ])->save();

            DeleteCampaignFromSite::dispatch((int) $campaign->id, (int) $site->campaign_domain_id);
        }

        $this->notifyRemoteDelete((int) $campaign->id);

        return response()->json([
            'message' => 'Queued retry for '.$failed->count().' remote site(s).',
            'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
        ]);
    }

    /**
     * Detach domains (local) or wipe-then-detach (RemoveCampaignSite).
     * Stops unfinished distribution chunks first via RecordCampaignSiteChunkResult.
     */
    public function removeDomains(
        Request $request,
        Campaign $campaign,
        RecordCampaignSiteChunkResult $recorder,
        SyncCampaignDeletionWave $sync,
    ): RedirectResponse {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'domains');
        $redirect = redirect()->route(
            'admin.campaigns.analysis',
            $this->analysisQueryParams($campaign, $filters, $linksFilters, $tab),
        );

        $validated = $request->validate([
            'domain_ids' => ['required', 'array', 'min:1'],
            'domain_ids.*' => ['integer', 'distinct'],
            'removal_mode' => ['sometimes', 'string', Rule::in(['wipe', 'local'])],
        ]);

        /** @var list<int> $campaignDomainIds */
        $campaignDomainIds = array_values(array_map('intval', $validated['domain_ids']));
        $removalMode = (string) ($validated['removal_mode'] ?? 'wipe');

        if ($campaign->hasActiveDeletionWork()) {
            return $redirect->with('toast', [
                'message' => 'Finish or cancel the current deletion work before removing domains.',
                'type' => 'warning',
            ]);
        }

        $sites = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('campaign_domain_id', $campaignDomainIds)
            ->get();

        if ($sites->count() !== count($campaignDomainIds)) {
            return $redirect->with('toast', [
                'message' => 'One or more selected domains are not part of this campaign.',
                'type' => 'warning',
            ]);
        }

        foreach ($sites as $site) {
            if ($site->completed_at === null) {
                $recorder->failRemainingChunks(
                    $site,
                    'Removed from campaign before distribution finished.',
                );
            }
        }

        $sites = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('campaign_domain_id', $campaignDomainIds)
            ->get();

        if ($removalMode === 'local') {
            $campaignDeleted = $sync->detachDomainsLocally(
                (int) $campaign->id,
                $sites->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            );

            if ($campaignDeleted) {
                return redirect()->route('admin.campaigns.index')->with('toast', [
                    'message' => 'Detached '.$sites->count().' domain(s) locally (no remote wipe). Campaign deleted.',
                    'type' => 'success',
                ]);
            }

            return $redirect->with('toast', [
                'message' => 'Detached '.$sites->count().' domain(s) locally (no remote wipe).',
                'type' => 'success',
            ]);
        }

        $campaign->beginDeletionWave('removing_domains', $sites->count());

        foreach ($sites as $site) {
            $expected = (int) $site->completed_links;

            $site->forceFill([
                'remote_delete_status' => 'pending',
                'remote_delete_expected' => $expected,
                'remote_deleted_count' => 0,
                'remote_delete_attempts' => 0,
                'remote_delete_error' => null,
                'remote_deleted_at' => null,
                'next_attempt_at' => null,
            ])->save();

            RemoveCampaignSite::dispatch((int) $campaign->id, (int) $site->campaign_domain_id);
        }

        $this->notifyRemoteDelete((int) $campaign->id);

        return $redirect->with('toast', [
            'message' => 'Queued remote wipe and detach for '.$sites->count().' domain(s).',
            'type' => 'success',
        ]);
    }

    /**
     * Selected-link wipe wave: CampaignLinkRemoval rows + RemoveCampaignLinksFromSite jobs.
     */
    public function removeLinks(
        Request $request,
        Campaign $campaign,
        FinalizeCampaignLinkRemoval $finalize,
        CampaignLinkAssignment $assignment,
    ): RedirectResponse {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'links');
        $redirect = redirect()->route(
            'admin.campaigns.analysis',
            $this->analysisQueryParams($campaign, $filters, $linksFilters, $tab),
        );

        $validated = $request->validate([
            'link_ids' => ['required', 'array', 'min:1'],
            'link_ids.*' => ['integer', 'distinct'],
        ]);

        /** @var list<int> $linkIds */
        $linkIds = array_values(array_map('intval', $validated['link_ids']));

        if ($campaign->completed_at === null) {
            return $redirect->with('toast', [
                'message' => 'Wait for distribution to finish before removing links.',
                'type' => 'warning',
            ]);
        }

        if ($campaign->hasActiveDeletionWork()) {
            return $redirect->with('toast', [
                'message' => 'Finish or cancel the current deletion work before removing links.',
                'type' => 'warning',
            ]);
        }

        $links = CampaignLink::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('id', $linkIds)
            ->get(['id', 'link', 'campaign_id', 'assigned_sites']);

        if ($links->count() !== count($linkIds)) {
            return $redirect->with('toast', [
                'message' => 'One or more selected links are not part of this campaign.',
                'type' => 'warning',
            ]);
        }

        $assignedDomainIds = $assignment->domainIdsForSiteIds(
            (int) $campaign->id,
            $assignment->siteIdsForLinks($links),
        );

        $publishedAssignedDomainIds = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('campaign_domain_id', $assignedDomainIds === [] ? [0] : $assignedDomainIds)
            ->where('completed_links', '>', 0)
            ->orderBy('id')
            ->pluck('campaign_domain_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $waveDomainIds = [];

        foreach ($links as $link) {
            $siteDomainIds = $assignment->domainIdsForLink($link, $publishedAssignedDomainIds);

            foreach ($siteDomainIds as $campaignDomainId) {
                $waveDomainIds[$campaignDomainId] = $campaignDomainId;
            }
        }

        $campaignDomainIds = array_values($waveDomainIds);

        if ($campaignDomainIds === []) {
            $result = $finalize->deleteLinksLocally($campaign, $links);

            if ($result['batch_deleted']) {
                return redirect()->route('admin.campaigns.index')->with('toast', [
                    'message' => 'Removed '.$result['deleted'].' link(s) locally (no assigned sites had successful publishes). Campaign deleted.',
                    'type' => 'success',
                ]);
            }

            return $redirect->with('toast', [
                'message' => 'Removed '.$result['deleted'].' link(s) locally (no assigned sites had successful publishes).',
                'type' => 'success',
            ]);
        }

        $campaign->beginDeletionWave('removing_links', count($campaignDomainIds));

        foreach ($links as $link) {
            $siteDomainIds = $assignment->domainIdsForLink($link, $campaignDomainIds);

            foreach ($siteDomainIds as $campaignDomainId) {
                CampaignLinkRemoval::query()->updateOrCreate(
                    [
                        'campaign_link_id' => $link->id,
                        'campaign_domain_id' => $campaignDomainId,
                    ],
                    [
                        'campaign_id' => $campaign->id,
                        'status' => 'pending',
                        'attempts' => 0,
                        'last_error' => null,
                    ],
                );
            }
        }

        foreach ($campaignDomainIds as $campaignDomainId) {
            RemoveCampaignLinksFromSite::dispatch((int) $campaign->id, $campaignDomainId);
        }

        $this->notifyRemoteDelete((int) $campaign->id);

        return $redirect->with('toast', [
            'message' => 'Queued remote wipe for '.$links->count().' link(s) across '.count($campaignDomainIds).' site(s).',
            'type' => 'success',
        ]);
    }

    /** Reset unfinished link-removal rows and re-dispatch RemoveCampaignLinksFromSite. */
    public function retryLinkRemovals(Request $request, Campaign $campaign): RedirectResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $redirect = $this->redirectAfterLinkOperationAction($request, $campaign);

        if (! $campaign->hasActiveLinkRemoval()) {
            return $redirect->with('toast', [
                'message' => 'Link removal is not active for this campaign.',
                'type' => 'warning',
            ]);
        }

        $unfinished = CampaignLinkRemoval::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('status', ['pending', 'running', 'failed'])
            ->get();

        if ($unfinished->isEmpty()) {
            return $redirect->with('toast', [
                'message' => 'No unfinished link removals to retry.',
                'type' => 'warning',
            ]);
        }

        $campaignDomainIds = $unfinished->pluck('campaign_domain_id')->unique()->values()->all();

        foreach ($unfinished as $row) {
            $row->forceFill([
                'status' => 'pending',
                'attempts' => 0,
                'last_error' => null,
                'next_attempt_at' => null,
            ])->save();
        }

        $campaign->forceFill(['deletion_status' => 'removing_links'])->save();

        foreach ($campaignDomainIds as $campaignDomainId) {
            RemoveCampaignLinksFromSite::dispatch((int) $campaign->id, (int) $campaignDomainId);
        }

        $this->notifyRemoteDelete((int) $campaign->id);

        return $redirect->with('toast', [
            'message' => 'Queued retry for '.$unfinished->count().' unfinished site link removal(s).',
            'type' => 'success',
        ]);
    }

    /**
     * Selected-link URL update wave: CampaignLinkUpdate rows + UpdateCampaignLinkOnSite.
     */
    public function updateLink(Request $request, Campaign $campaign, CampaignLinkAssignment $assignment): RedirectResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'links');
        $redirect = redirect()->route(
            'admin.campaigns.analysis',
            $this->analysisQueryParams($campaign, $filters, $linksFilters, $tab),
        );

        $validated = $request->validate([
            'link_id' => ['required', 'integer'],
            'updated_url' => ['required', 'string', 'max:1000', 'url'],
        ]);

        $updatedUrl = trim((string) $validated['updated_url']);
        $linkId = (int) $validated['link_id'];

        if ($campaign->completed_at === null) {
            return $redirect->with('toast', [
                'message' => 'Wait for distribution to finish before updating links.',
                'type' => 'warning',
            ]);
        }

        if ($campaign->hasActiveDeletionWork()) {
            return $redirect->with('toast', [
                'message' => 'Finish or cancel the current deletion/update work before updating links.',
                'type' => 'warning',
            ]);
        }

        if (CampaignLinkUpdate::query()->where('campaign_id', $campaign->id)->exists()) {
            return $redirect->with('toast', [
                'message' => 'A link URL update is already in progress for this campaign.',
                'type' => 'warning',
            ]);
        }

        $link = CampaignLink::query()
            ->where('campaign_id', $campaign->id)
            ->whereKey($linkId)
            ->first();

        if ($link === null) {
            return $redirect->with('toast', [
                'message' => 'The selected link is not part of this campaign.',
                'type' => 'warning',
            ]);
        }

        $fromUrl = trim((string) $link->link);

        if ($updatedUrl === $fromUrl) {
            return $redirect->with('toast', [
                'message' => 'The new URL must be different from the current URL.',
                'type' => 'warning',
            ]);
        }

        $duplicate = CampaignLink::query()
            ->where('campaign_id', $campaign->id)
            ->where('link', $updatedUrl)
            ->whereKeyNot($link->id)
            ->exists();

        if ($duplicate) {
            return $redirect->with('toast', [
                'message' => 'Another link in this campaign already uses that URL.',
                'type' => 'warning',
            ]);
        }

        $assignedDomainIds = $assignment->domainIdsForLink($link);

        $campaignDomainIds = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('campaign_domain_id', $assignedDomainIds === [] ? [0] : $assignedDomainIds)
            ->where('completed_links', '>', 0)
            ->orderBy('id')
            ->pluck('campaign_domain_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($campaignDomainIds === []) {
            $link->forceFill(['link' => $updatedUrl])->save();

            return $redirect->with('toast', [
                'message' => 'Updated link URL locally (no assigned sites had successful publishes).',
                'type' => 'success',
            ]);
        }

        $campaign->beginDeletionWave('updating_links', count($campaignDomainIds));

        foreach ($campaignDomainIds as $campaignDomainId) {
            CampaignLinkUpdate::query()->updateOrCreate(
                [
                    'campaign_link_id' => $link->id,
                    'campaign_domain_id' => $campaignDomainId,
                ],
                [
                    'campaign_id' => $campaign->id,
                    'from_url' => $fromUrl,
                    'to_url' => $updatedUrl,
                    'status' => 'pending',
                    'attempts' => 0,
                    'last_error' => null,
                ],
            );
        }

        foreach ($campaignDomainIds as $campaignDomainId) {
            UpdateCampaignLinkOnSite::dispatch((int) $campaign->id, $campaignDomainId);
        }

        $this->notifyRemoteDelete((int) $campaign->id);

        return $redirect->with('toast', [
            'message' => 'Queued URL update across '.count($campaignDomainIds).' site(s).',
            'type' => 'success',
        ]);
    }

    /** Reset unfinished link-update rows and re-dispatch UpdateCampaignLinkOnSite. */
    public function retryLinkUpdates(Request $request, Campaign $campaign): RedirectResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $redirect = $this->redirectAfterLinkOperationAction($request, $campaign);

        if (! $campaign->hasActiveLinkUpdate()) {
            return $redirect->with('toast', [
                'message' => 'Link URL update is not active for this campaign.',
                'type' => 'warning',
            ]);
        }

        $unfinished = CampaignLinkUpdate::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('status', ['pending', 'running', 'failed'])
            ->get();

        if ($unfinished->isEmpty()) {
            return $redirect->with('toast', [
                'message' => 'No unfinished link URL updates to retry.',
                'type' => 'warning',
            ]);
        }

        $campaignDomainIds = $unfinished->pluck('campaign_domain_id')->unique()->values()->all();

        foreach ($unfinished as $row) {
            $row->forceFill([
                'status' => 'pending',
                'attempts' => 0,
                'last_error' => null,
                'next_attempt_at' => null,
            ])->save();
        }

        $campaign->forceFill(['deletion_status' => 'updating_links'])->save();

        foreach ($campaignDomainIds as $campaignDomainId) {
            UpdateCampaignLinkOnSite::dispatch((int) $campaign->id, (int) $campaignDomainId);
        }

        $this->notifyRemoteDelete((int) $campaign->id);

        return $redirect->with('toast', [
            'message' => 'Queued retry for '.$unfinished->count().' unfinished site URL update(s).',
            'type' => 'success',
        ]);
    }

    /** Retry one domain’s wipe or domain-removal remote delete job. */
    public function retryDomainRemoteDelete(Request $request, Campaign $campaign, CampaignDomain $campaignDomain): RedirectResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'domains');

        $redirect = redirect()->route(
            'admin.campaigns.analysis',
            $this->analysisQueryParams($campaign, $filters, $linksFilters, $tab),
        );

        $removing = $campaign->hasActiveDomainRemoval();
        $wiping = $campaign->hasActiveRemoteDelete();

        if (! $removing && ! $wiping) {
            return $redirect->with('toast', [
                'message' => 'Deletion work is not active for this campaign.',
                'type' => 'warning',
            ]);
        }

        $site = CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->where('campaign_domain_id', $campaignDomain->id)
            ->first();

        if ($site === null) {
            abort(404);
        }

        if (! $this->canRetryDomainRemoteDelete($site)) {
            return $redirect->with('toast', [
                'message' => 'This site is not ready for a remote-delete retry.',
                'type' => 'warning',
            ]);
        }

        if ($removing) {
            $campaign->forceFill(['deletion_status' => 'removing_domains'])->save();
            $site->forceFill([
                'remote_delete_status' => 'pending',
                'remote_delete_attempts' => 0,
                'remote_delete_error' => null,
                'next_attempt_at' => null,
            ])->save();

            RemoveCampaignSite::dispatch((int) $campaign->id, (int) $campaignDomain->id);

            $this->notifyRemoteDelete((int) $campaign->id);

            return $redirect->with('toast', [
                'message' => 'Queued domain removal retry for '.$campaignDomain->name.'.',
                'type' => 'success',
            ]);
        }

        $campaign->forceFill(['deletion_status' => 'deleting_remote'])->save();
        $site->forceFill([
            'remote_delete_status' => 'pending',
            'remote_delete_attempts' => 0,
            'remote_delete_error' => null,
            'next_attempt_at' => null,
        ])->save();

        DeleteCampaignFromSite::dispatch((int) $campaign->id, (int) $campaignDomain->id);

        $this->notifyRemoteDelete((int) $campaign->id);

        return $redirect->with('toast', [
            'message' => 'Queued remote delete retry for '.$campaignDomain->name.'.',
            'type' => 'success',
        ]);
    }

    /**
     * Operator escape hatch: locally abandon stuck wipe/removal for one domain (no remote call).
     */
    public function forceAbandonDomainRemoteDelete(
        Request $request,
        Campaign $campaign,
        CampaignDomain $campaignDomain,
        ForceAbandonCampaignSiteRemoteDelete $abandon,
    ): RedirectResponse {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'domains');

        $redirect = redirect()->route(
            'admin.campaigns.analysis',
            $this->analysisQueryParams($campaign, $filters, $linksFilters, $tab),
        );

        try {
            $result = $abandon->handle($campaign, $campaignDomain);
        } catch (RuntimeException $exception) {
            return $redirect->with('toast', [
                'message' => $exception->getMessage(),
                'type' => 'warning',
            ]);
        }

        $message = 'Abandoned wipe for '.$result['domain_name'].'. Remote links on that site are not wiped.';

        if ($result['batch_deleted']) {
            return redirect()->route('admin.campaigns.index')->with('toast', [
                'message' => $message.' Campaign deleted.',
                'type' => 'success',
            ]);
        }

        return $redirect->with('toast', [
            'message' => $message,
            'type' => 'success',
        ]);
    }

    /**
     * Operator escape hatch: fail pending/running link-op rows for one domain (no remote call).
     */
    public function forceAbandonLinkOperation(
        Request $request,
        Campaign $campaign,
        CampaignDomain $campaignDomain,
        ForceAbandonCampaignLinkOperation $abandon,
    ): RedirectResponse {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        $redirect = $this->redirectAfterLinkOperationAction($request, $campaign);

        try {
            $result = $abandon->handle($campaign->fresh() ?? $campaign, $campaignDomain);
        } catch (RuntimeException $exception) {
            return $redirect->with('toast', [
                'message' => $exception->getMessage(),
                'type' => 'warning',
            ]);
        }

        $label = $result['mode'] === 'update' ? 'link URL update' : 'link removal';

        return $redirect->with('toast', [
            'message' => 'Abandoned '.$label.' for '.$result['domain_name'].' ('.$result['abandoned'].' row(s)). Remote changes are not rolled back.',
            'type' => 'success',
        ]);
    }

    /**
     * Cancel the active deletion wave (wipe, domain removal, link remove, or link update).
     * Clears local wave state; remotes already changed are not rolled back.
     */
    public function cancelRemoteDelete(Request $request, Campaign $campaign): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeCampaign($user, $campaign);

        if ($campaign->hasActiveLinkRemoval()) {
            $campaign->forceFill($campaign->clearedDeletionWave())->save();

            CampaignLinkRemoval::query()
                ->where('campaign_id', $campaign->id)
                ->whereIn('status', ['pending', 'running', 'failed', 'succeeded'])
                ->delete();

            $this->notifyRemoteDelete((int) $campaign->id);

            return response()->json([
                'message' => 'Link removal cancelled. Already-wiped remote sites are not restored.',
                'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
            ]);
        }

        if ($campaign->hasActiveLinkUpdate()) {
            $rows = CampaignLinkUpdate::query()
                ->where('campaign_id', $campaign->id)
                ->get();

            $succeeded = $rows->where('status', 'succeeded');
            $localUpdated = false;

            if ($succeeded->isNotEmpty()) {
                $byLink = $succeeded->groupBy('campaign_link_id');

                foreach ($byLink as $linkId => $linkRows) {
                    /** @var CampaignLinkUpdate $sample */
                    $sample = $linkRows->first();
                    $link = CampaignLink::query()
                        ->where('campaign_id', $campaign->id)
                        ->whereKey((int) $linkId)
                        ->first();

                    if ($link !== null) {
                        $link->forceFill(['link' => (string) $sample->to_url])->save();
                        $localUpdated = true;
                    }
                }
            }

            CampaignLinkUpdate::query()->where('campaign_id', $campaign->id)->delete();
            $campaign->forceFill($campaign->clearedDeletionWave())->save();
            $this->notifyRemoteDelete((int) $campaign->id);

            $message = $localUpdated
                ? 'Link URL update cancelled. Local URL set to the new value where remotes already succeeded; some sites may still have the old URL.'
                : 'Link URL update cancelled. Local URL unchanged.';

            return response()->json([
                'message' => $message,
                'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
                'reload_links' => true,
            ]);
        }

        if ($campaign->hasActiveDomainRemoval()) {
            $campaign->forceFill($campaign->clearedDeletionWave())->save();

            CampaignSite::query()
                ->where('campaign_id', $campaign->id)
                ->whereIn('remote_delete_status', ['pending', 'running', 'failed'])
                ->update([
                    'remote_delete_status' => null,
                    'remote_delete_expected' => 0,
                    'remote_deleted_count' => 0,
                    'remote_delete_attempts' => 0,
                    'remote_delete_error' => null,
                    'remote_deleted_at' => null,
                    'next_attempt_at' => null,
                ]);

            $this->notifyRemoteDelete((int) $campaign->id);

            return response()->json([
                'message' => 'Domain removal cancelled.',
                'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
            ]);
        }

        if (! $campaign->hasActiveRemoteDelete()) {
            return response()->json([
                'message' => 'Remote deletion is not active for this campaign.',
            ], 422);
        }

        $campaign->forceFill($campaign->clearedDeletionWave())->save();

        CampaignSite::query()
            ->where('campaign_id', $campaign->id)
            ->update([
                'remote_delete_status' => null,
                'remote_delete_expected' => 0,
                'remote_deleted_count' => 0,
                'remote_delete_attempts' => 0,
                'remote_delete_error' => null,
                'remote_deleted_at' => null,
                'next_attempt_at' => null,
            ]);

        $this->notifyRemoteDelete((int) $campaign->id);

        return response()->json([
            'message' => 'Remote deletion cancelled.',
            'campaign' => $this->present($campaign->load(['user:id,name', 'sites.domain:id,name']), $user),
        ]);
    }

    /** Seed remote_delete_* on batch_domains and dispatch DeleteCampaignFromSite. */
    private function startRemoteDelete(Campaign $campaign): void
    {
        $campaignId = (int) $campaign->id;
        $userId = (int) $campaign->user_id;

        $campaign->beginDeletionWave('deleting_remote', $campaign->sites->count());

        foreach ($campaign->sites as $site) {
            $expected = (int) $site->completed_links;

            $site->forceFill([
                'remote_delete_status' => $expected === 0 ? 'succeeded' : 'pending',
                'remote_delete_expected' => $expected,
                'remote_deleted_count' => 0,
                'remote_delete_attempts' => 0,
                'remote_delete_error' => null,
                'remote_deleted_at' => $expected === 0 ? now() : null,
            ])->save();

            if ($expected > 0) {
                DeleteCampaignFromSite::dispatch($campaignId, (int) $site->campaign_domain_id);
            }
        }

        $pending = CampaignSite::query()
            ->where('campaign_id', $campaignId)
            ->where(function (Builder $query): void {
                $query->whereNull('remote_delete_status')
                    ->orWhere('remote_delete_status', '!=', 'succeeded');
            })
            ->exists();

        if (! $pending) {
            $campaign->delete();
            app(CoalesceCampaignRemoteDeleteUpdates::class)->pushRemoved($campaignId, $userId);

            return;
        }

        $this->notifyRemoteDelete($campaignId);
    }

    private function notifyRemoteDelete(int $campaignId): void
    {
        app(CoalesceCampaignRemoteDeleteUpdates::class)->push($campaignId);
    }

    /**
     * @return array{pending: int, running: int, succeeded: int, failed: int, total: int, link_count: int}|null
     */
    private function presentLinkRemoval(Campaign $campaign): ?array
    {
        return PresentCampaignRemoteDelete::linkRemovalSummary($campaign);
    }

    private function presentLinkUpdate(Campaign $campaign): ?array
    {
        return PresentCampaignRemoteDelete::linkUpdateSummary($campaign);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function presentRemoteDelete(Campaign $campaign): ?array
    {
        return PresentCampaignRemoteDelete::remoteDeleteSummary($campaign);
    }

    private function redirectAfterLinkOperationAction(Request $request, Campaign $campaign): RedirectResponse
    {
        if ((string) $request->string('return') === 'link-operations') {
            $filters = PresentCampaignLinkOperations::filtersFromRequest(
                (string) $request->string('ops_status', 'all'),
                (int) $request->integer('ops_per_page', 50),
            );

            return redirect()->route('admin.campaigns.link-operations', [
                'campaign' => $campaign,
                'status' => $filters['status'],
                'per_page' => $filters['per_page'],
            ]);
        }

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'links');

        return redirect()->route(
            'admin.campaigns.analysis',
            $this->analysisQueryParams($campaign, $filters, $linksFilters, $tab),
        );
    }
}

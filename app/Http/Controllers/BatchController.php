<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreBatchRequest;
use App\Jobs\AutoRetryPartialBatches;
use App\Jobs\DeleteBatchFromDomain;
use App\Jobs\DispatchBatchDistribution;
use App\Jobs\RemoveBatchDomain;
use App\Jobs\RemoveBatchLinksFromDomain;
use App\Jobs\UpdateBatchLinkOnDomain;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\BatchLinkRemoval;
use App\Models\BatchLinkUpdate;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\Link;
use App\Models\User;
use App\Services\CreateBatch;
use App\Services\FinalizeBatchLinkRemoval;
use App\Services\ForceAbandonBatchDomainRemoteDelete;
use App\Services\ForceAbandonBatchLinkOperation;
use App\Services\RecordBatchDomainChunkResult;
use App\Services\RetryFailedBatchDomains;
use App\Services\SyncBatchDeletionWave;
use App\Support\AutoRetryLastRun;
use App\Support\CoalesceBatchProgressUpdates;
use App\Support\CoalesceBatchRemoteDeleteUpdates;
use App\Support\DistributionScheduler;
use App\Support\PresentBatchDeletionProgress;
use App\Support\PresentBatchLinkOperations;
use App\Support\PresentBatchRemoteDelete;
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

/**
 * HTTP entry for link batches: create/distribute, analysis UI, remote wipe,
 * domain/link removal, URL update waves, retries, and operator abandon.
 *
 * Call shape: authorize → mutate status / rows → Service and/or Job::dispatch.
 * Presentation for wipe/link-ops summaries uses PresentBatchRemoteDelete /
 * PresentBatchLinkOperations (see ARCHITECTURE.md).
 */
class BatchController extends Controller
{
    /** Batches list workspace (Alpine bootstrap). */
    public function index(Request $request): View
    {
        $user = $this->user($request);

        return view('admin.batches', [
            'batches' => $this->batchesFor($user),
            'domains' => $this->domainsFor($user),
            'categories' => $this->assignmentOptions($user, Category::class),
            'groups' => $this->assignmentOptions($user, Group::class),
            'authUserId' => (int) $user->id,
            'listensAsAdmin' => $this->managesEveryDomain($user),
            'defaultChunksize' => max(1, (int) config('ldms.default_chunksize', 100)),
            'autoRetryLastRun' => $this->managesEveryDomain($user) ? AutoRetryLastRun::get() : null,
        ]);
    }

    public function autoRetryPartial(Request $request): RedirectResponse
    {
        $user = $this->user($request);

        if (! $this->managesEveryDomain($user)) {
            abort(403);
        }

        if (Cache::get('auto_retry.running') === true) {
            return redirect()
                ->route('admin.batches.index')
                ->with('toast', [
                    'message' => 'Auto-retry is already running.',
                    'type' => 'warning',
                ]);
        }

        AutoRetryPartialBatches::dispatch(true);

        $message = 'Auto-retry started.';
        $type = 'success';

        if (config('queue.default') === 'sync') {
            $summary = AutoRetryLastRun::get();
            $status = is_array($summary) ? (string) ($summary['status'] ?? 'started') : 'started';
            $message = is_array($summary) ? (string) ($summary['message'] ?? $message) : $message;
            $type = $status === 'started' ? 'success' : 'warning';
        }

        return redirect()
            ->route('admin.batches.index')
            ->with('toast', [
                'message' => $message,
                'type' => $type,
            ]);
    }

    /**
     * Create batch rows then fan out distribution via DispatchBatchDistribution.
     */
    public function store(StoreBatchRequest $request, CreateBatch $createBatch): JsonResponse
    {
        $user = $this->user($request);
        $payload = $request->payload();

        $batch = $createBatch->handle(
            $user,
            $payload['name'],
            $payload['chunksize'],
            $payload['description'],
            $payload['domain_ids'],
            $payload['pairs'],
        );

        // Mark start and fan out domain jobs after create (one dispatcher job keeps the request light).
        $batch->forceFill(['started_at' => now()])->save();
        DispatchBatchDistribution::dispatch($batch->id);

        $batch->load('user:id,name');

        return response()->json([
            'message' => 'Batch created.',
            'batch' => $this->present($batch, $user),
        ], 201);
    }

    /** JSON batch summary for drawers / live clients (includes wipe + link-op summaries). */
    public function show(Request $request, Batch $batch): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $batch->load(['user:id,name', 'batchDomains.domain:id,name']);

        return response()->json([
            'batch' => $this->present($batch, $user),
        ]);
    }

    /** Full analysis page: domains + links tabs, wipe/link-op banners. */
    public function analysis(Request $request, Batch $batch, RetryFailedBatchDomains $retryFailed): View
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $batch->load(['user:id,name', 'batchDomains.domain:id,name']);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $domainRows = $this->analysisDomainRows($batch, $filters);
        $linkRows = $this->analysisLinkRows($batch, $linksFilters);

        $tab = (string) $request->string('tab', 'domains');

        if (! in_array($tab, ['domains', 'links'], true)) {
            $tab = 'domains';
        }

        return view('admin.batch-analysis', [
            'batch' => $this->present($batch, $user),
            'domainRows' => $domainRows,
            'linkRows' => $linkRows,
            'filters' => $filters,
            'linksFilters' => $linksFilters,
            'tab' => $tab,
            'retryableFailedDomains' => $retryFailed->retryableDomainCount($batch),
            'authUserId' => (int) $user->id,
            'listensAsAdmin' => $this->managesEveryDomain($user),
        ]);
    }

    /** Paginated links JSON for the analysis Links tab. */
    public function analysisLinks(Request $request, Batch $batch): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $linksFilters = $this->analysisLinksFilters($request);
        $linkRows = $this->analysisLinkRows($batch, $linksFilters);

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

    /** Paginated domain JSON for live analysis refresh. */
    public function analysisDomains(Request $request, Batch $batch): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $filters = $this->analysisFilters($request);
        $domainRows = $this->analysisDomainRows($batch, $filters);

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

    /**
     * Per-site detail page for the active link-remove or URL-update wave.
     * Rows come from PresentBatchLinkOperations.
     */
    public function linkOperations(Request $request, Batch $batch): View
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $batch->load('user:id,name');
        $filters = PresentBatchLinkOperations::filtersFromRequest(
            (string) $request->string('status', 'all'),
            (int) $request->integer('per_page', 50),
        );
        $wave = PresentBatchLinkOperations::waveType($batch);
        $rows = $wave === null
            ? null
            : PresentBatchLinkOperations::paginate($batch, $wave, $filters);
        $presented = $this->present($batch, $user);

        return view('admin.batch-link-operations', [
            'batch' => $presented,
            'wave' => $wave,
            'filters' => $filters,
            'rows' => $rows,
            'summary' => $wave === PresentBatchLinkOperations::WAVE_UPDATE
                ? ($presented['link_update'] ?? null)
                : ($presented['link_removal'] ?? null),
            'authUserId' => (int) $user->id,
            'listensAsAdmin' => $this->managesEveryDomain($user),
        ]);
    }

    /** JSON page of link-op rows (filters: status, per_page). */
    public function linkOperationsRows(Request $request, Batch $batch): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $filters = PresentBatchLinkOperations::filtersFromRequest(
            (string) $request->string('status', 'all'),
            (int) $request->integer('per_page', 50),
        );
        $wave = PresentBatchLinkOperations::waveType($batch);
        $presented = $this->present($batch, $user);

        if ($wave === null) {
            return response()->json([
                'wave' => null,
                'rows' => [],
                'summary' => null,
                'deletion_status' => $batch->deletion_status,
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

        $rows = PresentBatchLinkOperations::paginate($batch, $wave, $filters);
        $summary = $wave === PresentBatchLinkOperations::WAVE_UPDATE
            ? ($presented['link_update'] ?? null)
            : ($presented['link_removal'] ?? null);

        return response()->json([
            'wave' => $wave,
            'rows' => $rows->items(),
            'summary' => $summary,
            'deletion_status' => $batch->deletion_status,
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

    /** Pause distribution; workers no-op while paused_at is set. */
    public function pause(Request $request, Batch $batch): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        if ($batch->completed_at !== null) {
            return response()->json([
                'message' => 'Completed batches cannot be paused.',
            ], 422);
        }

        if ($batch->hasActiveDeletionWork()) {
            return response()->json([
                'message' => 'Finish or cancel deletion work before pausing distribution.',
                'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
            ], 422);
        }

        if ($batch->isPaused()) {
            return response()->json([
                'message' => 'This batch is already paused.',
                'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
            ], 422);
        }

        $batch->forceFill(['paused_at' => now()])->save();
        $this->notifyProgress((int) $batch->id);

        return response()->json([
            'message' => 'Distribution paused.',
            'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
        ]);
    }

    /** Clear pause and re-dispatch distribute jobs for unfinished domains. */
    public function resume(Request $request, Batch $batch): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        if ($batch->completed_at !== null) {
            return response()->json([
                'message' => 'Completed batches cannot be resumed.',
            ], 422);
        }

        if ($batch->hasActiveDeletionWork()) {
            return response()->json([
                'message' => 'Finish or cancel deletion work before resuming distribution.',
                'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
            ], 422);
        }

        if (! $batch->isPaused()) {
            return response()->json([
                'message' => 'This batch is not paused.',
                'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
            ], 422);
        }

        $batch->forceFill(['paused_at' => null])->save();

        if ($batch->started_at === null) {
            DispatchBatchDistribution::dispatch((int) $batch->id);
        } else {
            DistributionScheduler::forBatches()->fillForParent((int) $batch->id);
        }

        $this->notifyProgress((int) $batch->id);

        return response()->json([
            'message' => 'Distribution resumed.',
            'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
        ]);
    }

    /** Manual retry of hard-failed distribution domains (RetryFailedBatchDomains). */
    public function retryFailed(Request $request, Batch $batch, RetryFailedBatchDomains $retryFailed): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'domains');
        $analysisParams = $this->analysisQueryParams($batch, $filters, $linksFilters, $tab);
        $wantsJson = $request->expectsJson();

        if ($batch->isPaused()) {
            $message = 'Resume distribution before retrying failed domains.';

            if ($wantsJson) {
                return response()->json([
                    'message' => $message,
                    'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
                ], 422);
            }

            return redirect()
                ->route('admin.batches.analysis', $analysisParams)
                ->with('toast', [
                    'message' => $message,
                    'type' => 'warning',
                ]);
        }

        if ($batch->hasActiveDeletionWork()) {
            $message = 'Finish or cancel deletion work before retrying distribution.';

            if ($wantsJson) {
                return response()->json([
                    'message' => $message,
                    'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
                ], 422);
            }

            return redirect()
                ->route('admin.batches.analysis', $analysisParams)
                ->with('toast', [
                    'message' => $message,
                    'type' => 'warning',
                ]);
        }

        $count = $retryFailed->handle($batch);

        if ($count > 0) {
            $this->notifyProgress((int) $batch->id);
        }

        $message = $count === 0
            ? 'No failed domains to retry.'
            : 'Queued retry for '.$count.' failed domain(s).';
        $type = $count === 0 ? 'warning' : 'success';

        if ($wantsJson) {
            $batch->refresh()->load(['user:id,name', 'batchDomains.domain:id,name']);

            return response()->json([
                'message' => $message,
                'type' => $type,
                'batch' => $this->present($batch, $user),
            ]);
        }

        return redirect()
            ->route('admin.batches.analysis', $analysisParams)
            ->with('toast', [
                'message' => $message,
                'type' => $type,
            ]);
    }

    /**
     * Delete batch locally, or start remote wipe (mode=remote → DeleteBatchFromDomain).
     */
    public function destroy(Request $request, Batch $batch): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $validated = $request->validate([
            'mode' => ['required', Rule::in(['local', 'remote'])],
        ]);

        $mode = $validated['mode'];

        if ($mode === 'local') {
            if ($batch->hasActiveDeletionWork()) {
                return response()->json([
                    'message' => 'Cancel deletion work before deleting this batch locally.',
                ], 422);
            }

            $batch->delete();

            return response()->json([
                'message' => 'Batch deleted.',
            ]);
        }

        if ($batch->hasActiveDeletionWork()) {
            return response()->json([
                'message' => 'Deletion work is already in progress for this batch.',
                'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
            ], 422);
        }

        if ($batch->isPaused()) {
            return response()->json([
                'message' => 'Resume or finish distribution before deleting from remote sites.',
            ], 422);
        }

        if ($batch->completed_at === null) {
            return response()->json([
                'message' => 'Wait for distribution to finish before deleting from remote sites.',
            ], 422);
        }

        $batch->load('batchDomains.domain:id,name');

        if ($batch->batchDomains->isEmpty()) {
            $batch->delete();

            return response()->json([
                'message' => 'Batch deleted.',
            ]);
        }

        $this->startRemoteDelete($batch);

        if (! Batch::query()->whereKey($batch->id)->exists()) {
            return response()->json([
                'message' => 'Batch deleted.',
            ]);
        }

        $batch->load(['user:id,name', 'batchDomains.domain:id,name']);

        return response()->json([
            'message' => 'Remote deletion started.',
            'batch' => $this->present($batch, $user),
        ]);
    }

    /** Re-queue failed full-batch remote wipe domains. */
    public function retryRemoteDelete(Request $request, Batch $batch): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        if (! $batch->hasActiveRemoteDelete()) {
            return response()->json([
                'message' => 'Remote deletion is not active for this batch.',
            ], 422);
        }

        $failed = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('remote_delete_status', 'failed')
            ->get();

        if ($failed->isEmpty()) {
            return response()->json([
                'message' => 'No failed remote deletions to retry.',
                'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
            ], 422);
        }

        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();

        foreach ($failed as $batchDomain) {
            $batchDomain->forceFill([
                'remote_delete_status' => 'pending',
                'remote_delete_error' => null,
                'next_attempt_at' => null,
            ])->save();

            DeleteBatchFromDomain::dispatch((int) $batch->id, (int) $batchDomain->domain_id);
        }

        $this->notifyRemoteDelete((int) $batch->id);

        return response()->json([
            'message' => 'Queued retry for '.$failed->count().' remote site(s).',
            'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
        ]);
    }

    /**
     * Detach domains (local) or wipe-then-detach (RemoveBatchDomain).
     * Stops unfinished distribution chunks first via RecordBatchDomainChunkResult.
     */
    public function removeDomains(
        Request $request,
        Batch $batch,
        RecordBatchDomainChunkResult $recorder,
        SyncBatchDeletionWave $sync,
    ): RedirectResponse {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'domains');
        $redirect = redirect()->route(
            'admin.batches.analysis',
            $this->analysisQueryParams($batch, $filters, $linksFilters, $tab),
        );

        $validated = $request->validate([
            'domain_ids' => ['required', 'array', 'min:1'],
            'domain_ids.*' => ['integer', 'distinct'],
            'removal_mode' => ['sometimes', 'string', Rule::in(['wipe', 'local'])],
        ]);

        /** @var list<int> $domainIds */
        $domainIds = array_values(array_map('intval', $validated['domain_ids']));
        $removalMode = (string) ($validated['removal_mode'] ?? 'wipe');

        if ($batch->hasActiveDeletionWork()) {
            return $redirect->with('toast', [
                'message' => 'Finish or cancel the current deletion work before removing domains.',
                'type' => 'warning',
            ]);
        }

        $batchDomains = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->whereIn('domain_id', $domainIds)
            ->get();

        if ($batchDomains->count() !== count($domainIds)) {
            return $redirect->with('toast', [
                'message' => 'One or more selected domains are not part of this batch.',
                'type' => 'warning',
            ]);
        }

        foreach ($batchDomains as $batchDomain) {
            if ($batchDomain->completed_at === null) {
                $recorder->failRemainingChunks(
                    $batchDomain,
                    'Removed from batch before distribution finished.',
                );
            }
        }

        $batchDomains = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->whereIn('domain_id', $domainIds)
            ->get();

        if ($removalMode === 'local') {
            $batchDeleted = $sync->detachDomainsLocally(
                (int) $batch->id,
                $batchDomains->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            );

            if ($batchDeleted) {
                return redirect()->route('admin.batches.index')->with('toast', [
                    'message' => 'Detached '.$batchDomains->count().' domain(s) locally (no remote wipe). Batch deleted.',
                    'type' => 'success',
                ]);
            }

            return $redirect->with('toast', [
                'message' => 'Detached '.$batchDomains->count().' domain(s) locally (no remote wipe).',
                'type' => 'success',
            ]);
        }

        $batch->beginDeletionWave('removing_domains', $batchDomains->count());

        foreach ($batchDomains as $batchDomain) {
            $expected = (int) $batchDomain->completed_links;

            $batchDomain->forceFill([
                'remote_delete_status' => 'pending',
                'remote_delete_expected' => $expected,
                'remote_deleted_count' => 0,
                'remote_delete_attempts' => 0,
                'remote_delete_error' => null,
                'remote_deleted_at' => null,
                'next_attempt_at' => null,
            ])->save();

            RemoveBatchDomain::dispatch((int) $batch->id, (int) $batchDomain->domain_id);
        }

        $this->notifyRemoteDelete((int) $batch->id);

        return $redirect->with('toast', [
            'message' => 'Queued remote wipe and detach for '.$batchDomains->count().' domain(s).',
            'type' => 'success',
        ]);
    }

    /**
     * Selected-link wipe wave: BatchLinkRemoval rows + RemoveBatchLinksFromDomain jobs.
     */
    public function removeLinks(Request $request, Batch $batch, FinalizeBatchLinkRemoval $finalize): RedirectResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'links');
        $redirect = redirect()->route(
            'admin.batches.analysis',
            $this->analysisQueryParams($batch, $filters, $linksFilters, $tab),
        );

        $validated = $request->validate([
            'link_ids' => ['required', 'array', 'min:1'],
            'link_ids.*' => ['integer', 'distinct'],
        ]);

        /** @var list<int> $linkIds */
        $linkIds = array_values(array_map('intval', $validated['link_ids']));

        if ($batch->completed_at === null) {
            return $redirect->with('toast', [
                'message' => 'Wait for distribution to finish before removing links.',
                'type' => 'warning',
            ]);
        }

        if ($batch->hasActiveDeletionWork()) {
            return $redirect->with('toast', [
                'message' => 'Finish or cancel the current deletion work before removing links.',
                'type' => 'warning',
            ]);
        }

        $links = Link::query()
            ->where('batch_id', $batch->id)
            ->whereIn('id', $linkIds)
            ->get(['id', 'link']);

        if ($links->count() !== count($linkIds)) {
            return $redirect->with('toast', [
                'message' => 'One or more selected links are not part of this batch.',
                'type' => 'warning',
            ]);
        }

        $domainIds = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('completed_links', '>', 0)
            ->orderBy('id')
            ->pluck('domain_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($domainIds === []) {
            $result = $finalize->deleteLinksLocally($batch, $links);

            if ($result['batch_deleted']) {
                return redirect()->route('admin.batches.index')->with('toast', [
                    'message' => 'Removed '.$result['deleted'].' link(s) locally (no sites had successful publishes). Batch deleted.',
                    'type' => 'success',
                ]);
            }

            return $redirect->with('toast', [
                'message' => 'Removed '.$result['deleted'].' link(s) locally (no sites had successful publishes).',
                'type' => 'success',
            ]);
        }

        $batch->beginDeletionWave('removing_links', count($domainIds));

        foreach ($links as $link) {
            foreach ($domainIds as $domainId) {
                BatchLinkRemoval::query()->updateOrCreate(
                    [
                        'link_id' => $link->id,
                        'domain_id' => $domainId,
                    ],
                    [
                        'batch_id' => $batch->id,
                        'status' => 'pending',
                        'attempts' => 0,
                        'last_error' => null,
                    ],
                );
            }
        }

        foreach ($domainIds as $domainId) {
            RemoveBatchLinksFromDomain::dispatch((int) $batch->id, $domainId);
        }

        $this->notifyRemoteDelete((int) $batch->id);

        return $redirect->with('toast', [
            'message' => 'Queued remote wipe for '.$links->count().' link(s) across '.count($domainIds).' site(s).',
            'type' => 'success',
        ]);
    }

    /** Reset unfinished link-removal rows and re-dispatch RemoveBatchLinksFromDomain. */
    public function retryLinkRemovals(Request $request, Batch $batch): RedirectResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $redirect = $this->redirectAfterLinkOperationAction($request, $batch);

        if (! $batch->hasActiveLinkRemoval()) {
            return $redirect->with('toast', [
                'message' => 'Link removal is not active for this batch.',
                'type' => 'warning',
            ]);
        }

        $unfinished = BatchLinkRemoval::query()
            ->where('batch_id', $batch->id)
            ->whereIn('status', ['pending', 'running', 'failed'])
            ->get();

        if ($unfinished->isEmpty()) {
            return $redirect->with('toast', [
                'message' => 'No unfinished link removals to retry.',
                'type' => 'warning',
            ]);
        }

        $domainIds = $unfinished->pluck('domain_id')->unique()->values()->all();

        foreach ($unfinished as $row) {
            $row->forceFill([
                'status' => 'pending',
                'attempts' => 0,
                'last_error' => null,
                'next_attempt_at' => null,
            ])->save();
        }

        $batch->forceFill(['deletion_status' => 'removing_links'])->save();

        foreach ($domainIds as $domainId) {
            RemoveBatchLinksFromDomain::dispatch((int) $batch->id, (int) $domainId);
        }

        $this->notifyRemoteDelete((int) $batch->id);

        return $redirect->with('toast', [
            'message' => 'Queued retry for '.$unfinished->count().' unfinished site link removal(s).',
            'type' => 'success',
        ]);
    }

    /**
     * Selected-link URL update wave: BatchLinkUpdate rows + UpdateBatchLinkOnDomain.
     */
    public function updateLink(Request $request, Batch $batch): RedirectResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'links');
        $redirect = redirect()->route(
            'admin.batches.analysis',
            $this->analysisQueryParams($batch, $filters, $linksFilters, $tab),
        );

        $validated = $request->validate([
            'link_id' => ['required', 'integer'],
            'updated_url' => ['required', 'string', 'max:2048', 'url'],
        ]);

        $updatedUrl = trim((string) $validated['updated_url']);
        $linkId = (int) $validated['link_id'];

        if ($batch->completed_at === null) {
            return $redirect->with('toast', [
                'message' => 'Wait for distribution to finish before updating links.',
                'type' => 'warning',
            ]);
        }

        if ($batch->hasActiveDeletionWork()) {
            return $redirect->with('toast', [
                'message' => 'Finish or cancel the current deletion/update work before updating links.',
                'type' => 'warning',
            ]);
        }

        if (BatchLinkUpdate::query()->where('batch_id', $batch->id)->exists()) {
            return $redirect->with('toast', [
                'message' => 'A link URL update is already in progress for this batch.',
                'type' => 'warning',
            ]);
        }

        $link = Link::query()
            ->where('batch_id', $batch->id)
            ->whereKey($linkId)
            ->first();

        if ($link === null) {
            return $redirect->with('toast', [
                'message' => 'The selected link is not part of this batch.',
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

        $duplicate = Link::query()
            ->where('batch_id', $batch->id)
            ->where('link', $updatedUrl)
            ->whereKeyNot($link->id)
            ->exists();

        if ($duplicate) {
            return $redirect->with('toast', [
                'message' => 'Another link in this batch already uses that URL.',
                'type' => 'warning',
            ]);
        }

        $domainIds = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('completed_links', '>', 0)
            ->orderBy('id')
            ->pluck('domain_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($domainIds === []) {
            $link->forceFill(['link' => $updatedUrl])->save();

            return $redirect->with('toast', [
                'message' => 'Updated link URL locally (no sites had successful publishes).',
                'type' => 'success',
            ]);
        }

        $batch->beginDeletionWave('updating_links', count($domainIds));

        foreach ($domainIds as $domainId) {
            BatchLinkUpdate::query()->updateOrCreate(
                [
                    'link_id' => $link->id,
                    'domain_id' => $domainId,
                ],
                [
                    'batch_id' => $batch->id,
                    'from_url' => $fromUrl,
                    'to_url' => $updatedUrl,
                    'status' => 'pending',
                    'attempts' => 0,
                    'last_error' => null,
                ],
            );
        }

        foreach ($domainIds as $domainId) {
            UpdateBatchLinkOnDomain::dispatch((int) $batch->id, $domainId);
        }

        $this->notifyRemoteDelete((int) $batch->id);

        return $redirect->with('toast', [
            'message' => 'Queued URL update across '.count($domainIds).' site(s).',
            'type' => 'success',
        ]);
    }

    /** Reset unfinished link-update rows and re-dispatch UpdateBatchLinkOnDomain. */
    public function retryLinkUpdates(Request $request, Batch $batch): RedirectResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $redirect = $this->redirectAfterLinkOperationAction($request, $batch);

        if (! $batch->hasActiveLinkUpdate()) {
            return $redirect->with('toast', [
                'message' => 'Link URL update is not active for this batch.',
                'type' => 'warning',
            ]);
        }

        $unfinished = BatchLinkUpdate::query()
            ->where('batch_id', $batch->id)
            ->whereIn('status', ['pending', 'running', 'failed'])
            ->get();

        if ($unfinished->isEmpty()) {
            return $redirect->with('toast', [
                'message' => 'No unfinished link URL updates to retry.',
                'type' => 'warning',
            ]);
        }

        $domainIds = $unfinished->pluck('domain_id')->unique()->values()->all();

        foreach ($unfinished as $row) {
            $row->forceFill([
                'status' => 'pending',
                'attempts' => 0,
                'last_error' => null,
                'next_attempt_at' => null,
            ])->save();
        }

        $batch->forceFill(['deletion_status' => 'updating_links'])->save();

        foreach ($domainIds as $domainId) {
            UpdateBatchLinkOnDomain::dispatch((int) $batch->id, (int) $domainId);
        }

        $this->notifyRemoteDelete((int) $batch->id);

        return $redirect->with('toast', [
            'message' => 'Queued retry for '.$unfinished->count().' unfinished site URL update(s).',
            'type' => 'success',
        ]);
    }

    /** Retry one domain’s wipe or domain-removal remote delete job. */
    public function retryDomainRemoteDelete(Request $request, Batch $batch, Domain $domain): RedirectResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'domains');

        $redirect = redirect()->route(
            'admin.batches.analysis',
            $this->analysisQueryParams($batch, $filters, $linksFilters, $tab),
        );

        $removing = $batch->hasActiveDomainRemoval();
        $wiping = $batch->hasActiveRemoteDelete();

        if (! $removing && ! $wiping) {
            return $redirect->with('toast', [
                'message' => 'Deletion work is not active for this batch.',
                'type' => 'warning',
            ]);
        }

        $batchDomain = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domain->id)
            ->first();

        if ($batchDomain === null) {
            abort(404);
        }

        if (! $this->canRetryDomainRemoteDelete($batchDomain)) {
            return $redirect->with('toast', [
                'message' => 'This site is not ready for a remote-delete retry.',
                'type' => 'warning',
            ]);
        }

        if ($removing) {
            $batch->forceFill(['deletion_status' => 'removing_domains'])->save();
            $batchDomain->forceFill([
                'remote_delete_status' => 'pending',
                'remote_delete_attempts' => 0,
                'remote_delete_error' => null,
                'next_attempt_at' => null,
            ])->save();

            RemoveBatchDomain::dispatch((int) $batch->id, (int) $domain->id);

            $this->notifyRemoteDelete((int) $batch->id);

            return $redirect->with('toast', [
                'message' => 'Queued domain removal retry for '.$domain->name.'.',
                'type' => 'success',
            ]);
        }

        $batch->forceFill(['deletion_status' => 'deleting_remote'])->save();
        $batchDomain->forceFill([
            'remote_delete_status' => 'pending',
            'remote_delete_attempts' => 0,
            'remote_delete_error' => null,
            'next_attempt_at' => null,
        ])->save();

        DeleteBatchFromDomain::dispatch((int) $batch->id, (int) $domain->id);

        $this->notifyRemoteDelete((int) $batch->id);

        return $redirect->with('toast', [
            'message' => 'Queued remote delete retry for '.$domain->name.'.',
            'type' => 'success',
        ]);
    }

    /**
     * Operator escape hatch: locally abandon stuck wipe/removal for one domain (no remote call).
     */
    public function forceAbandonDomainRemoteDelete(
        Request $request,
        Batch $batch,
        Domain $domain,
        ForceAbandonBatchDomainRemoteDelete $abandon,
    ): RedirectResponse {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'domains');

        $redirect = redirect()->route(
            'admin.batches.analysis',
            $this->analysisQueryParams($batch, $filters, $linksFilters, $tab),
        );

        try {
            $result = $abandon->handle($batch, $domain);
        } catch (RuntimeException $exception) {
            return $redirect->with('toast', [
                'message' => $exception->getMessage(),
                'type' => 'warning',
            ]);
        }

        $message = 'Abandoned wipe for '.$result['domain_name'].'. Remote links on that site are not wiped.';

        if ($result['batch_deleted']) {
            return redirect()->route('admin.batches.index')->with('toast', [
                'message' => $message.' Batch deleted.',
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
        Batch $batch,
        Domain $domain,
        ForceAbandonBatchLinkOperation $abandon,
    ): RedirectResponse {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        $redirect = $this->redirectAfterLinkOperationAction($request, $batch);

        try {
            $result = $abandon->handle($batch->fresh() ?? $batch, $domain);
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
    public function cancelRemoteDelete(Request $request, Batch $batch): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeBatch($user, $batch);

        if ($batch->hasActiveLinkRemoval()) {
            $batch->forceFill($batch->clearedDeletionWave())->save();

            BatchLinkRemoval::query()
                ->where('batch_id', $batch->id)
                ->whereIn('status', ['pending', 'running', 'failed', 'succeeded'])
                ->delete();

            $this->notifyRemoteDelete((int) $batch->id);

            return response()->json([
                'message' => 'Link removal cancelled. Already-wiped remote sites are not restored.',
                'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
            ]);
        }

        if ($batch->hasActiveLinkUpdate()) {
            $rows = BatchLinkUpdate::query()
                ->where('batch_id', $batch->id)
                ->get();

            $succeeded = $rows->where('status', 'succeeded');
            $localUpdated = false;

            if ($succeeded->isNotEmpty()) {
                $byLink = $succeeded->groupBy('link_id');

                foreach ($byLink as $linkId => $linkRows) {
                    /** @var BatchLinkUpdate $sample */
                    $sample = $linkRows->first();
                    $link = Link::query()
                        ->where('batch_id', $batch->id)
                        ->whereKey((int) $linkId)
                        ->first();

                    if ($link !== null) {
                        $link->forceFill(['link' => (string) $sample->to_url])->save();
                        $localUpdated = true;
                    }
                }
            }

            BatchLinkUpdate::query()->where('batch_id', $batch->id)->delete();
            $batch->forceFill($batch->clearedDeletionWave())->save();
            $this->notifyRemoteDelete((int) $batch->id);

            $message = $localUpdated
                ? 'Link URL update cancelled. Local URL set to the new value where remotes already succeeded; some sites may still have the old URL.'
                : 'Link URL update cancelled. Local URL unchanged.';

            return response()->json([
                'message' => $message,
                'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
                'reload_links' => true,
            ]);
        }

        if ($batch->hasActiveDomainRemoval()) {
            $batch->forceFill($batch->clearedDeletionWave())->save();

            BatchDomain::query()
                ->where('batch_id', $batch->id)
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

            $this->notifyRemoteDelete((int) $batch->id);

            return response()->json([
                'message' => 'Domain removal cancelled.',
                'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
            ]);
        }

        if (! $batch->hasActiveRemoteDelete()) {
            return response()->json([
                'message' => 'Remote deletion is not active for this batch.',
            ], 422);
        }

        $batch->forceFill($batch->clearedDeletionWave())->save();

        $this->notifyRemoteDelete((int) $batch->id);

        return response()->json([
            'message' => 'Remote deletion cancelled.',
            'batch' => $this->present($batch->load(['user:id,name', 'batchDomains.domain:id,name']), $user),
        ]);
    }

    /** Seed remote_delete_* on batch_domains and dispatch DeleteBatchFromDomain. */
    private function startRemoteDelete(Batch $batch): void
    {
        $batchId = (int) $batch->id;
        $userId = (int) $batch->user_id;

        $batch->beginDeletionWave('deleting_remote', $batch->batchDomains->count());

        foreach ($batch->batchDomains as $batchDomain) {
            $expected = (int) $batchDomain->completed_links;

            $batchDomain->forceFill([
                'remote_delete_status' => $expected === 0 ? 'succeeded' : 'pending',
                'remote_delete_expected' => $expected,
                'remote_deleted_count' => 0,
                'remote_delete_attempts' => 0,
                'remote_delete_error' => null,
                'remote_deleted_at' => $expected === 0 ? now() : null,
            ])->save();

            if ($expected > 0) {
                DeleteBatchFromDomain::dispatch($batchId, (int) $batchDomain->domain_id);
            }
        }

        $pending = BatchDomain::query()
            ->where('batch_id', $batchId)
            ->where(function (Builder $query): void {
                $query->whereNull('remote_delete_status')
                    ->orWhere('remote_delete_status', '!=', 'succeeded');
            })
            ->exists();

        if (! $pending) {
            $batch->delete();
            app(CoalesceBatchRemoteDeleteUpdates::class)->pushRemoved($batchId, $userId);

            return;
        }

        $this->notifyRemoteDelete($batchId);
    }

    private function notifyRemoteDelete(int $batchId): void
    {
        app(CoalesceBatchRemoteDeleteUpdates::class)->push($batchId);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function batchesFor(User $user): Collection
    {
        $query = Batch::query()
            ->with('batchDomains.domain:id,name')
            ->orderByDesc('id');

        if ($this->managesEveryDomain($user)) {
            $query->with('user:id,name');
        } else {
            $query->where('user_id', $user->id);
        }

        return $query->get()
            ->map(fn (Batch $batch): array => $this->present($batch, $user))
            ->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function domainsFor(User $user): Collection
    {
        $query = Domain::query()
            ->with(['category:id,name', 'group:id,name'])
            ->orderByDesc('id');

        if (! $this->managesEveryDomain($user)) {
            $query->where('user_id', $user->id);
        }

        return $query->get()
            ->map(fn (Domain $domain): array => [
                'id' => $domain->id,
                'name' => $domain->name,
                'category_id' => (int) $domain->category_id,
                'category' => $domain->category?->name ?? '',
                'group_id' => (int) $domain->group_id,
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
    /**
     * Shared batch DTO for list/show/analysis (counters, flags, wipe/link-op summaries).
     *
     * @return array<string, mixed>
     */
    private function present(Batch $batch, User $viewer): array
    {
        $totalLinks = (int) $batch->total_links;
        $totalDomains = (int) $batch->total_domains;
        // Each link is posted once per domain, so progress is over link×domain deliveries.
        $deliveryTotal = $totalLinks * max(1, $totalDomains);
        $processed = (int) $batch->processed_count;
        $success = (int) $batch->success_count;
        $failed = (int) $batch->failed_count;
        $remaining = max(0, $deliveryTotal - $processed);
        $retryableFailedDomains = $this->retryableFailedDomainCount($batch);

        $item = [
            'id' => $batch->id,
            'name' => $batch->name,
            'slug' => $batch->slug,
            'description' => $batch->description,
            'chunksize' => (int) $batch->chunksize,
            'total_links' => $totalLinks,
            'total_domains' => $totalDomains,
            'delivery_total' => $deliveryTotal,
            'processed_count' => $processed,
            'success_count' => $success,
            'failed_count' => $failed,
            'remaining_count' => $remaining,
            'status' => $this->statusLabel($batch, $deliveryTotal, $processed, $failed),
            'paused_at' => $batch->paused_at?->clone()->utc()->toIso8601String(),
            'is_paused' => $batch->isPaused(),
            'can_pause' => $batch->canPause(),
            'can_resume' => $batch->canResume(),
            'completed_at' => $batch->completed_at?->clone()->utc()->toIso8601String(),
            'deletion_status' => $batch->deletion_status,
            'has_active_remote_delete' => $batch->hasActiveRemoteDelete(),
            'has_active_domain_removal' => $batch->hasActiveDomainRemoval(),
            'has_active_link_removal' => $batch->hasActiveLinkRemoval(),
            'has_active_link_update' => $batch->hasActiveLinkUpdate(),
            'has_active_deletion_work' => $batch->hasActiveDeletionWork(),
            'can_remove_domains' => ! $batch->hasActiveDeletionWork(),
            'can_remove_links' => $batch->completed_at !== null && ! $batch->hasActiveDeletionWork(),
            'can_update_links' => $batch->completed_at !== null && ! $batch->hasActiveDeletionWork(),
            'retryable_failed_domains' => $retryableFailedDomains,
            'can_retry_failed' => $retryableFailedDomains > 0
                && ! $batch->isPaused()
                && ! $batch->hasActiveDeletionWork(),
            'has_distributed_links' => $this->batchHasDistributedLinks($batch),
            'sites' => $this->presentSitesSummary($batch),
            'created_at' => $batch->created_at?->clone()->utc()->toIso8601String(),
            'updated_at' => $batch->updated_at?->clone()->utc()->toIso8601String(),
            'remote_delete' => $this->presentRemoteDelete($batch),
            'link_removal' => $this->presentLinkRemoval($batch),
            'link_update' => $this->presentLinkUpdate($batch),
            'deletion_progress' => PresentBatchDeletionProgress::from($batch),
        ];

        if ($this->managesEveryDomain($viewer)) {
            $item['owner'] = $batch->user?->name ?? $viewer->name;
        }

        return $item;
    }

    /**
     * Distribution site buckets (not deliveries, not remote wipe).
     *
     * @return array{finished: int, failed: int, queued: int, processing: int, total: int}
     */
    private function presentSitesSummary(Batch $batch): array
    {
        $finished = 0;
        $failed = 0;
        $queued = 0;
        $processing = 0;

        $rows = $batch->relationLoaded('batchDomains')
            ? $batch->batchDomains
            : BatchDomain::query()
                ->where('batch_id', $batch->id)
                ->get(['completed_at', 'completed_links', 'failed_links', 'total_links']);

        foreach ($rows as $batchDomain) {
            $completedLinks = (int) $batchDomain->completed_links;
            $failedLinks = (int) $batchDomain->failed_links;
            $totalLinks = (int) $batchDomain->total_links;
            $isFinished = $batchDomain->completed_at !== null;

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

    private function batchHasDistributedLinks(Batch $batch): bool
    {
        if ($batch->relationLoaded('batchDomains')) {
            return $batch->batchDomains->contains(
                fn (BatchDomain $row): bool => (int) $row->completed_links > 0,
            );
        }

        return (int) $batch->success_count > 0;
    }

    /**
     * @return array{pending: int, running: int, succeeded: int, failed: int, total: int, link_count: int}|null
     */
    private function presentLinkRemoval(Batch $batch): ?array
    {
        return PresentBatchRemoteDelete::linkRemovalSummary($batch);
    }

    private function presentLinkUpdate(Batch $batch): ?array
    {
        return PresentBatchRemoteDelete::linkUpdateSummary($batch);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function presentRemoteDelete(Batch $batch): ?array
    {
        return PresentBatchRemoteDelete::remoteDeleteSummary($batch);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentBatchDomain(Batch $batch, BatchDomain $batchDomain): array
    {
        $totalLinks = (int) $batchDomain->total_links;
        $completedLinks = (int) $batchDomain->completed_links;
        $failedLinks = (int) $batchDomain->failed_links;
        $distributionStatus = $this->domainStatusLabel(
            $batchDomain->completed_at !== null,
            $completedLinks,
            $failedLinks,
            $totalLinks,
        );
        $status = $this->domainRemoteDeleteStatusLabel($batchDomain) ?? $distributionStatus;
        $error = $this->domainErrorMessage($batchDomain);
        $remoteError = trim((string) ($batchDomain->remote_delete_error ?? ''));

        if ($batchDomain->remote_delete_status !== null && $remoteError !== '') {
            $error = $remoteError;
        }

        $remoteDeleteExpected = max(0, (int) $batchDomain->remote_delete_expected);
        $remoteDeletedRaw = (int) $batchDomain->remote_deleted_count;
        $remoteDeletedCount = $remoteDeleteExpected > 0
            ? min($remoteDeletedRaw, $remoteDeleteExpected)
            : 0;
        $canRetry = $this->canRetryDomainRemoteDelete($batchDomain);

        return [
            'id' => (int) $batchDomain->domain_id,
            'name' => $batchDomain->domain?->name ?: 'domain-'.$batchDomain->domain_id,
            'completed_links' => $completedLinks,
            'failed_links' => $failedLinks,
            'total_links' => $totalLinks,
            'completed_chunks' => (int) $batchDomain->completed_chunks,
            'failed_chunks' => (int) $batchDomain->failed_chunks,
            'total_chunks' => (int) $batchDomain->total_chunks,
            'attempts' => (int) $batchDomain->attempts,
            'remote_delete_attempts' => (int) $batchDomain->remote_delete_attempts,
            'remote_delete_expected' => $remoteDeleteExpected,
            'remote_deleted_count' => $remoteDeletedCount,
            'completed_at' => $batchDomain->completed_at?->clone()->utc()->toIso8601String(),
            'status' => $status,
            'distribution_status' => $distributionStatus,
            'error' => $error,
            'can_retry_remote_delete' => $canRetry,
            'can_force_abandon_remote_delete' => $this->canForceAbandonDomainRemoteDelete($batch, $batchDomain),
            'next_attempt_at' => $batchDomain->next_attempt_at?->clone()->utc()->toIso8601String(),
            'next_attempt_label' => $this->nextAttemptLabel($batchDomain, $status, $error, $canRetry),
        ];
    }

    private function domainRemoteDeleteStatusLabel(BatchDomain $batchDomain): ?string
    {
        return match ($batchDomain->remote_delete_status) {
            'succeeded' => 'Links deleted',
            'pending', 'running' => 'Deleting links',
            'failed' => 'Delete failed',
            default => null,
        };
    }

    private function canRetryDomainRemoteDelete(BatchDomain $batchDomain): bool
    {
        $status = $batchDomain->remote_delete_status;

        if ($status === 'failed') {
            return true;
        }

        return in_array($status, ['pending', 'running'], true)
            && (int) $batchDomain->remote_delete_attempts > 0;
    }

    private function canForceAbandonDomainRemoteDelete(Batch $batch, BatchDomain $batchDomain): bool
    {
        if (! $batch->hasActiveDomainRemoval() && ! $batch->hasActiveRemoteDelete()) {
            return false;
        }

        $status = $batchDomain->remote_delete_status;
        $maxAttempts = (int) config('batch_deletion.max_send_attempts', 5);
        $attempts = (int) $batchDomain->remote_delete_attempts;

        if ($status === 'failed') {
            return true;
        }

        return in_array($status, ['pending', 'running'], true) && $attempts >= $maxAttempts;
    }

    private function domainErrorMessage(BatchDomain $batchDomain): ?string
    {
        $lastError = trim((string) ($batchDomain->last_error ?? ''));

        if ($lastError !== '') {
            return $lastError;
        }

        $failedData = $batchDomain->failed_links_chunks_data ?? [];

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

    private function nextAttemptLabel(BatchDomain $batchDomain, string $status, ?string $error, bool $canRetry): ?string
    {
        if ($batchDomain->next_attempt_at !== null && $batchDomain->next_attempt_at->isFuture()) {
            $seconds = max(1, $batchDomain->next_attempt_at->getTimestamp() - now()->getTimestamp());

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

    private function statusLabel(Batch $batch, int $deliveryTotal, int $processed, int $failed): string
    {
        if ($batch->isPaused()) {
            return 'Paused';
        }

        if ($processed === 0) {
            return $batch->started_at !== null ? 'Processing' : 'Queued';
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

    private function notifyProgress(int $batchId): void
    {
        app(CoalesceBatchProgressUpdates::class)->push($batchId);
    }

    private function retryableFailedDomainCount(Batch $batch): int
    {
        return app(RetryFailedBatchDomains::class)->retryableDomainCount($batch);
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
     * @return array{batch: Batch, q: string, status: string, per_page: int, links_q: string, links_per_page: int, tab?: string}
     */
    private function analysisQueryParams(Batch $batch, array $filters, array $linksFilters, string $tab = 'domains'): array
    {
        return [
            'batch' => $batch,
            'q' => $filters['q'],
            'status' => $filters['status'],
            'per_page' => $filters['per_page'],
            'links_q' => $linksFilters['q'],
            'links_per_page' => $linksFilters['per_page'],
            'tab' => $tab,
        ];
    }

    private function redirectAfterLinkOperationAction(Request $request, Batch $batch): RedirectResponse
    {
        if ((string) $request->string('return') === 'link-operations') {
            $filters = PresentBatchLinkOperations::filtersFromRequest(
                (string) $request->string('ops_status', 'all'),
                (int) $request->integer('ops_per_page', 50),
            );

            return redirect()->route('admin.batches.link-operations', [
                'batch' => $batch,
                'status' => $filters['status'],
                'per_page' => $filters['per_page'],
            ]);
        }

        $filters = $this->analysisFilters($request);
        $linksFilters = $this->analysisLinksFilters($request);
        $tab = (string) $request->string('tab', 'links');

        return redirect()->route(
            'admin.batches.analysis',
            $this->analysisQueryParams($batch, $filters, $linksFilters, $tab),
        );
    }

    /**
     * @param  array{q: string, per_page: int}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function analysisLinkRows(Batch $batch, array $filters): LengthAwarePaginator
    {
        $query = Link::query()
            ->where('batch_id', $batch->id)
            ->orderBy('id')
            ->select(['id', 'keyword', 'link', 'chunk_id', 'nofollow']);

        if ($filters['q'] !== '') {
            $search = $filters['q'];

            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('keyword', 'ilike', '%'.$search.'%')
                    ->orWhere('link', 'ilike', '%'.$search.'%');
            });
        }

        /** @var LengthAwarePaginator<int, Link> $paginator */
        $paginator = $query
            ->paginate($filters['per_page'], ['*'], 'links_page')
            ->withQueryString();

        $from = (int) ($paginator->firstItem() ?? 1);

        $paginator->setCollection(
            $paginator->getCollection()->values()->map(function (Link $link, int $index) use ($from): array {
                return [
                    'serial' => $from + $index,
                    'id' => (int) $link->id,
                    'keyword' => (string) $link->keyword,
                    'url' => (string) $link->link,
                    'chunk_id' => (int) $link->chunk_id,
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
    private function analysisDomainRows(Batch $batch, array $filters): LengthAwarePaginator
    {
        $query = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->with('domain:id,name')
            ->orderBy('id');

        if ($filters['q'] !== '') {
            $search = $filters['q'];

            $query->where(function (Builder $builder) use ($search): void {
                $builder->whereHas('domain', function (Builder $domainQuery) use ($search): void {
                    $domainQuery->where('name', 'ilike', '%'.$search.'%');
                });

                if (ctype_digit($search)) {
                    $builder->orWhere('domain_id', (int) $search);
                }
            });
        }

        $this->applyDomainStatusFilter($query, $filters['status']);

        /** @var LengthAwarePaginator<int, BatchDomain> $paginator */
        $paginator = $query->paginate($filters['per_page'])->withQueryString();

        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (BatchDomain $batchDomain): array => $this->presentBatchDomain($batch, $batchDomain),
            ),
        );

        return $paginator;
    }

    /**
     * Mirror domainStatusLabel() with SQL so we never load all rows to filter.
     *
     * @param  Builder<BatchDomain>  $query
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
                ->where('failed_links', '=', 0),
            'links_deleted' => $query->where('remote_delete_status', 'succeeded'),
            'deleting_links' => $query->whereIn('remote_delete_status', ['pending', 'running']),
            'delete_failed' => $query->where('remote_delete_status', 'failed'),
            default => null,
        };
    }

    private function authorizeBatch(User $user, Batch $batch): void
    {
        if (! $this->managesEveryDomain($user) && (int) $batch->user_id !== (int) $user->id) {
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

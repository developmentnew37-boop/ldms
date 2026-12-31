# LDMS architecture (batches / wipe / link-ops)

This document explains how **link batches** move through the app: HTTP → services → support helpers → queue jobs → remote HTTP.  
Scope: batches distribution, remote wipe, domain remove, selected-link remove/update. Other areas (domains, auth, webhooks) follow the same folder roles but are not fully mapped here.

**Rule of thumb:** Controllers authorize and orchestrate. Services own business steps and remote I/O. Support classes present data or classify outcomes (no HTTP). Jobs run async work and call services again.

```text
Request / JSON
    → BatchController (auth, validate, set deletion_status, dispatch)
        → Service::handle / ::delete / ::update  (DB + remote HTTP)
            → Support::*  (present, classify, coalesce broadcasts)
        → Job::dispatch
            → Job::handle → Service → Support → (Continue* job on soft retry)
```

---

## Folder roles

| Path | Role |
|------|------|
| `app/Http/Controllers` | HTTP entry (`BatchController`). Auth, validation, status flags, job dispatch. |
| `app/Http/Requests` | Form requests (e.g. `StoreBatchRequest`). |
| `app/Services` | Create / finalize / sync / retry / abandon + remote API clients. |
| `app/Support` | Presenters, HTTP outcome classification, broadcast coalescing. |
| `app/Jobs` | Queue workers + `Continue*` delayed re-dispatch bridges. |
| `app/Models` | Eloquent: `Batch`, `BatchDomain`, `BatchLinkRemoval`, `BatchLinkUpdate`, `Link`. |
| `app/Events` | Realtime payloads (flushed via broadcast jobs). |
| `config/batch_distribution.php` | Distribution timeouts, attempts, backoff. |
| `config/batch_deletion.php` | Deletion queue name, link-ops attempts, wipe backoff. |
| `resources/views/admin` | Analysis + link-operations Blade. |
| `resources/js/batches` | Alpine UI (`analysis.js`, `link-operations.js`, workspace). |

---

## Queues

| Queue | Typical jobs |
|-------|----------------|
| `batch-distribution` | `DispatchBatchDistribution`, `DistributeBatchToDomain`, `ContinueDistributeBatchToDomain`, `DispatchFailedBatchDomainRetries` |
| `batch-deletion` | Wipe / remove-domain / remove-links / update-link + their `Continue*` |
| `broadcasts` | `FlushBatchProgressBroadcasts`, `FlushBatchRemoteDeleteBroadcasts` |
| `domain-connections` / `domain-imports` | Domain health / import (outside this map) |

Local queues and cache now use Redis (`QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`). Failed jobs stay in the database.

---

## Continue job pattern (soft retry)

Unique workers (`ShouldBeUnique`) must not call `$this->release()` for soft/host-pressure waits — that burns Laravel `$tries` and leaves `RELEASED` jobs.

Instead the worker **finishes successfully** and schedules a delayed, **non-unique** `Continue*` job that re-dispatches the unique worker:

| Unique worker | Continue bridge |
|---------------|-----------------|
| `DistributeBatchToDomain` | `ContinueDistributeBatchToDomain` |
| `DeleteBatchFromDomain` | `ContinueDeleteBatchFromDomain` |
| `RemoveBatchDomain` | `ContinueRemoveBatchDomain` |
| `RemoveBatchLinksFromDomain` | `ContinueRemoveBatchLinksFromDomain` |
| `UpdateBatchLinkOnDomain` | `ContinueUpdateBatchLinkOnDomain` |

Shared remote outcome rules live in `ClassifyRemoteBatchLinkOutcome` (success / permanent / soft / host_pressure).

---

## Major flows

### 1. Create batch + distribute

```
BatchController::store
  → CreateBatch::handle                 (Batch + batch_domains + links)
  → started_at = now()
  → DispatchBatchDistribution
       → DistributeBatchToDomain (per domain)
            → RecordBatchDomainChunkResult
            → CoalesceBatchProgressUpdates::push
            → soft wait → ContinueDistributeBatchToDomain
```

### 2. Destroy campaign (remote wipe)

```
BatchController::destroy (mode=remote)
  → startRemoteDelete
       → deletion_status = deleting_remote
       → deletion_started_at + deletion_sites_total (first wave start only)
       → DeleteBatchFromDomain::dispatch

DeleteBatchFromDomain::handle
  → DeleteRemoteBatchLinks::delete
       → ClassifyRemoteBatchLinkOutcome::fromResponse
  → SyncBatchDeletionWave::syncRemoteWipe
  → CoalesceBatchRemoteDeleteUpdates::push
  → soft → ContinueDeleteBatchFromDomain
```

Local destroy only deletes the batch row (no remote).

### 3. Remove domains from batch

```
BatchController::removeDomains
  → RecordBatchDomainChunkResult::failRemainingChunks  (stop open distribution)
  → mode=local → SyncBatchDeletionWave::detachDomainsLocally
  → mode=wipe  → RemoveBatchDomain::dispatch

RemoveBatchDomain::handle
  → DeleteRemoteBatchLinks::delete
  → success → detach BatchDomain + SyncBatchDeletionWave::syncDomainRemoval
  → soft → ContinueRemoveBatchDomain
```

### 4. Remove selected links

```
BatchController::removeLinks
  → BatchLinkRemoval rows (pending) + deletion_status = removing_links
  → RemoveBatchLinksFromDomain::dispatch

RemoveBatchLinksFromDomain::handle
  → DeleteRemoteBatchLinkByUrl::delete
       → ClassifyRemoteBatchLinkOutcome::fromResponse
  → FinalizeBatchLinkRemoval::afterAllDomainsSucceeded | syncWaveStatus
  → soft/budget → ContinueRemoveBatchLinksFromDomain
```

### 5. Update selected link URL

```
BatchController::updateLink
  → BatchLinkUpdate rows + deletion_status = updating_links
  → UpdateBatchLinkOnDomain::dispatch

UpdateBatchLinkOnDomain::handle
  → UpdateRemoteBatchLinkUrl::update
       → ClassifyRemoteBatchLinkOutcome::fromResponse
  → FinalizeBatchLinkUpdate::afterAllDomainsSucceeded | syncWaveStatus
  → soft/budget → ContinueUpdateBatchLinkOnDomain
```

### 6. Analysis + link-operations UI (read path)

```
BatchController::analysis
  → present() → PresentBatchRemoteDelete::{remoteDeleteSummary, linkRemovalSummary, linkUpdateSummary}
  → analysisDomainRows / analysisLinkRows

BatchController::linkOperations | linkOperationsRows
  → PresentBatchLinkOperations::{waveType, filtersFromRequest, paginate}
  → same PresentBatchRemoteDelete summaries for wave counters
```

### 7. Retry / abandon / cancel

| Entry | Downstream |
|-------|------------|
| `retryFailed` | `RetryFailedBatchDomains` → `DispatchFailedBatchDomainRetries` → `DistributeBatchToDomain` |
| `retryRemoteDelete` | reset domain wipe rows → `DeleteBatchFromDomain` |
| `retryDomainRemoteDelete` | `RemoveBatchDomain` or `DeleteBatchFromDomain` |
| `retryLinkRemovals` | reset `BatchLinkRemoval` → `RemoveBatchLinksFromDomain` |
| `retryLinkUpdates` | reset `BatchLinkUpdate` → `UpdateBatchLinkOnDomain` |
| `forceAbandonDomainRemoteDelete` | `ForceAbandonBatchDomainRemoteDelete` (local only) |
| `forceAbandonLinkOperation` | `ForceAbandonBatchLinkOperation` → Finalize*::syncWaveStatus |
| `cancelRemoteDelete` | Controller clears wave rows/status (no Service class) |

### 8. Pause / resume distribution

```
pause  → paused_at = now(); workers no-op while paused
resume → clear paused_at; re-dispatch DispatchBatchDistribution or DistributeBatchToDomain
```

---

## Key files (one line)

| File | Purpose |
|------|---------|
| `BatchController.php` | HTTP surface for batches, waves, retries, analysis |
| `CreateBatch.php` | Transactional create |
| `RecordBatchDomainChunkResult.php` | Chunk success/fail + progress coalesce |
| `RetryFailedBatchDomains.php` | Manual retry of hard-failed distribution domains |
| `DeleteRemoteBatchLinks.php` | Remote DELETE by batch id |
| `DeleteRemoteBatchLinkByUrl.php` | Remote DELETE by URL list |
| `UpdateRemoteBatchLinkUrl.php` | Remote update-url |
| `SyncBatchDeletionWave.php` | Wipe / domain-removal wave sync + local detach |
| `FinalizeBatchLinkRemoval.php` | Local link delete + removal-wave status |
| `FinalizeBatchLinkUpdate.php` | Apply local URL after all sites succeed |
| `ForceAbandonBatchDomainRemoteDelete.php` | Abandon stuck wipe/removal domain |
| `ForceAbandonBatchLinkOperation.php` | Abandon stuck link-op rows (pending/running) |
| `ClassifyRemoteBatchLinkOutcome.php` | HTTP → success/permanent/soft/host_pressure |
| `PresentBatchRemoteDelete.php` | Wipe / link-op summary DTOs |
| `PresentBatchDeletionProgress.php` | Deletion start time and leftover-site buckets |
| `PresentBatchLinkOperations.php` | Paginated link-ops rows |
| `CoalesceBatchProgressUpdates.php` | Debounce distribution broadcasts |
| `CoalesceBatchRemoteDeleteUpdates.php` | Debounce wipe/link-op broadcasts |
| `DistributeBatchToDomain.php` | Chunked distribute (unique) |
| `DeleteBatchFromDomain.php` | Full wipe per domain (unique) |
| `RemoveBatchDomain.php` | Wipe then detach domain (unique) |
| `RemoveBatchLinksFromDomain.php` | Selected-link wipe (unique) |
| `UpdateBatchLinkOnDomain.php` | Selected-link URL update (unique) |

---

## How to read a new feature

1. Find the **route** in `routes/web.php` → `BatchController` method.  
2. Note which **Service** is injected or `app()`’d.  
3. If async, find the **Job** `::dispatch` and open `handle()`.  
4. Remote calls go through `DeleteRemote*` / `UpdateRemote*` → `ClassifyRemoteBatchLinkOutcome`.  
5. UI payloads come from `PresentBatch*` Support classes.  
6. Soft failures schedule a **`Continue*`** job, not `release()`.

---

## Out of this document

- Redis / Horizon operations beyond the current queue+cache cutover  
- Domains / categories / groups / webhooks / auth OTP  
- Full PHPDoc inventory (class docs live on the PHP files themselves)

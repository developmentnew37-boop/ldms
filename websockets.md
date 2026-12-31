# WebSockets (Laravel Reverb)

Real-time updates for async queue work. **Do not** use WebSockets for categories/groups CRUD, toasts, the Domains 1s clock, or full table dumps.

## Run locally

These must run together (or use `php artisan dev` / `composer run dev`, which registers Reverb + a `broadcasts` queue listener):

1. App (`php artisan serve` or your usual host)
2. Work queues (e.g. `domain-connections`, `domain-imports`, `batch-distribution`, `batch-deletion`, …)
3. **`php artisan queue:listen --queue=broadcasts`**
4. **`php artisan reverb:start`** (leave this process running; do not keep restarting it)
5. Vite (`npm run dev`) if you change JS

**`queue:work` vs code changes:** long-lived `queue:work` processes keep old PHP in memory. After pulling WebSocket emit-site changes, run `php artisan queue:restart` and start the workers again so they load coalesce hooks. Until then, work still runs but the UI will not get live updates. Hard-refresh the page after JS changes so Echo subscribes.

Env (see `.env.example`):

- `BROADCAST_CONNECTION=reverb`
- `REVERB_*` and `VITE_REVERB_*`
- `QUEUE_CONNECTION=redis` and `CACHE_STORE=redis`
- Local uses `ws://` (`REVERB_SCHEME=http`). Production should use **WSS** (`wss://`, `REVERB_SCHEME=https`) behind HTTPS.
- Local Redis lives in WSL Ubuntu. Keep that distro running, otherwise queues, cache locks, and live updates fail.

## Flow (Phase 1 — domain connections)

```text
CheckDomainConnection / queueConnectionCheck
  -> CoalesceDomainConnectionUpdates (cache buffer, ~750ms)
  -> FlushDomainConnectionBroadcasts on queue `broadcasts`
  -> DomainConnectionsUpdated (ShouldBroadcastNow)
  -> Reverb
  -> Echo (resources/js/echo.js)
  -> domains/workspace.js patches rows
```

Heavy job queues never carry broadcast jobs. Coalesce merges many domain updates (bulk recheck / ~2000 domains) into chunked events (max 100 domains per message).

## Flow (Phase 2 — batch distribution progress)

```text
RecordBatchDomainChunkResult (after DB commit)
  -> CoalesceBatchProgressUpdates (cache buffer of batch IDs, ~1s)
  -> FlushBatchProgressBroadcasts on queue `broadcasts`
  -> BatchProgressUpdated (ShouldBroadcastNow)
  -> Reverb
  -> Echo
  -> batches/workspace.js patches list + detail progress
```

Flush reloads counters from the database so clients always get the latest rollup, not a stale mid-buffer snapshot. User channel payloads omit `owner`; admin channel includes it.

## Flow (Phase 3 — batch remote delete / wipe)

```text
DeleteBatchFromDomain / SyncBatchDeletionWave / wipe controller actions
  -> CoalesceBatchRemoteDeleteUpdates (living IDs + removed tombstones, ~1s)
  -> FlushBatchRemoteDeleteBroadcasts on queue `broadcasts`
  -> BatchRemoteDeleteUpdated (ShouldBroadcastNow)
  -> Reverb
  -> Echo
  -> batches/workspace.js patches wipe fields or removes the row
```

Same batch private channels as Phase 2. Payload includes `deletion_status`, `remote_delete`, active flags, or `{ id, removed: true }` when the batch is gone. The Batches page no longer polls every 2s for wipe status.

## Flow (Phase 4 — imports + link/domain removal)

### Domain imports

```text
ProcessDomainImport / DomainImportController::store
  -> CoalesceDomainImportUpdates (import IDs, ~1s)
  -> FlushDomainImportBroadcasts on queue `broadcasts`
  -> DomainImportsUpdated (ShouldBroadcastNow)
  -> Reverb
  -> Echo
  -> domains/workspace.js patches import rows (and refreshes domains on success)
```

Uses the same domain private channels as Phase 1. Domains page no longer polls imports every 3s.

### Link removal / domain removal

```text
RemoveBatchLinksFromDomain / RemoveBatchDomain / SyncBatchDeletionWave::syncDomainRemoval
  -> CoalesceBatchRemoteDeleteUpdates (same as Phase 3)
  -> FlushBatchRemoteDeleteBroadcasts
  -> BatchRemoteDeleteUpdated
  -> batches/workspace.js patches deletion_status, remote_delete, link_removal
```

Payload also includes `link_removal` counters and per-domain wipe fields (`next_attempt_at`, `can_retry_remote_delete`, `can_force_abandon_remote_delete`). Coalesce is ~1s.

Batches list and Analysis both listen. Analysis patches Remote wipe / Removing links summaries and **current-page** domain wipe fields in place (status, Remote wiped, error, next attempt, retry/abandon visibility). Cancel applies the JSON `present(batch)` the same way — no full reload. `{ removed: true }` redirects to Batches after a short toast delay. If Echo is unavailable, Analysis shows “Live updates unavailable — use Refresh”. Summary counters are whole-batch; the table only shows the current page.

## File map

| Area | Path |
|------|------|
| Echo client | `resources/js/echo.js` (imported from `resources/js/app.js`) |
| Channel auth | `routes/channels.php` |
| Broadcasting config | `config/broadcasting.php`, `config/reverb.php` |
| Bootstrap channels | `bootstrap/app.php` (`channels:`) |
| Dev processes | `app/Providers/AppServiceProvider.php` (`reverb`, `broadcasts` queue) |
| Domain connection DTO | `app/Support/PresentDomainConnection.php` |
| Domain connection coalesce | `app/Support/CoalesceDomainConnectionUpdates.php` |
| Domain connection flush | `app/Jobs/FlushDomainConnectionBroadcasts.php` |
| Domain connection event | `app/Events/DomainConnectionsUpdated.php` |
| Domain import DTO | `app/Support/PresentDomainImport.php` |
| Domain import coalesce | `app/Support/CoalesceDomainImportUpdates.php` |
| Domain import flush | `app/Jobs/FlushDomainImportBroadcasts.php` |
| Domain import event | `app/Events/DomainImportsUpdated.php` |
| Domain import emit | `app/Jobs/ProcessDomainImport.php`, `DomainImportController::store` |
| Domain UI | `resources/js/domains/workspace.js`, `resources/views/admin/domains.blade.php` |
| Batch progress DTO | `app/Support/PresentBatchProgress.php` |
| Batch progress coalesce | `app/Support/CoalesceBatchProgressUpdates.php` |
| Batch progress flush | `app/Jobs/FlushBatchProgressBroadcasts.php` |
| Batch progress event | `app/Events/BatchProgressUpdated.php` |
| Batch progress emit | `app/Services/RecordBatchDomainChunkResult.php` |
| Batch deletion DTO | `app/Support/PresentBatchRemoteDelete.php` |
| Batch deletion coalesce | `app/Support/CoalesceBatchRemoteDeleteUpdates.php` |
| Batch deletion flush | `app/Jobs/FlushBatchRemoteDeleteBroadcasts.php` |
| Batch deletion event | `app/Events/BatchRemoteDeleteUpdated.php` |
| Batch deletion emit | wipe + `RemoveBatchLinksFromDomain`, `RemoveBatchDomain`, `SyncBatchDeletionWave`, `BatchController` |
| Batch UI | `resources/js/batches/workspace.js`, `resources/views/admin/batches.blade.php` |
| Batch analysis UI | `resources/js/batches/analysis.js`, `resources/views/admin/batch-analysis.blade.php` |

## Channels

| Channel | Who |
|---------|-----|
| `private-user.{id}.domains` | That user only |
| `private-admin.domains` | `admin` / `super_admin` |
| `private-user.{id}.batches` | That user only |
| `private-admin.batches` | `admin` / `super_admin` |

### Domain connections

Event name (Echo): `.DomainConnectionsUpdated`  
Payload: `{ domains: DomainConnectionDto[] }` (includes `check_generation` for stale ignore).

### Domain imports

Event name (Echo): `.DomainImportsUpdated`  
Payload: `{ imports: DomainImportDto[] }` — status/counters (plus `owner` on admin channel).

### Batch progress

Event name (Echo): `.BatchProgressUpdated`  
Payload: `{ batches: BatchProgressDto[] }` — counters, `status`, `completed_at`, `updated_at` (plus `owner` on admin channel).

### Batch deletion work

Event name (Echo): `.BatchRemoteDeleteUpdated`  
Payload: `{ batches: BatchRemoteDeleteDto[] }` — wipe / domain-removal / link-removal fields (including per-domain `next_attempt_at` + action flags), or `{ id, removed: true }`.

## Not on WebSockets yet

Dashboard 60s poll (Phase 5).

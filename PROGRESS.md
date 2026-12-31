# LDMS progress

This document records what has been built in the Links Distribution Management System up to 19 Dec 2026, what is still deferred, and which docs already cover each area.

## Current state

The app is a Laravel 13 / PHP 8.3 admin system for distributing keyword + URL pairs to remote WordPress-style sites.

Operators can:

- Sign in with email verification and OTP
- Manage categories, groups, and domains
- Import, export, transfer, and recheck domains
- Create link batches and distribute them in chunks
- Pause and resume distribution
- Wipe a campaign remotely, remove domains, remove selected links, or update selected link URLs
- Retry failed work by campaign or by site
- Let scheduled auto-retry recover settled failed campaigns after sites come back
- Watch live progress over Reverb websockets

Local runtime today:

- `QUEUE_CONNECTION=redis`
- `CACHE_STORE=redis`
- `APP_TIMEZONE=UTC`
- Redis runs in WSL Ubuntu; PHP uses the `phpredis` extension

## Completed work

### Redis queues and cache

- Queues and cache moved from database to Redis
- `phpredis` enabled for local PHP
- Queue `retry_after` raised to 660 seconds so it stays above the 600 second domain-recheck job
- Settings job timeout and run budget capped at 600 seconds
- Horizon is still not installed


### 1. Admin shell and accounts

- Dashboard layout, sidebar, theme, profile, and team accounts
- Roles: `super_admin`, `admin`, `editor`
- Account create / edit / deactivate / reactivate
- Auth: login, logout, email verification, OTP, password reset

Docs: [`manual.md`](manual.md), [`authentication.md`](authentication.md)

### 2. Categories, groups, and domains

- Category and group CRUD, including a default category and default group
- Domain create / edit / delete
- Connection health: checking, connected, invalid, unconfirmed, unreachable
- Bulk retry, recheck matching, category/group transfer
- CSV/Excel import and export
- Live domain list updates

### 3. Link batches and distribution

- Create a batch with name, chunk size, description, domains, keywords, and URLs
- Store links and `batch_domains`, then fan out distribution jobs
- Chunked posting with group concurrency limits, run budget, soft retry, and host-pressure retry
- Pause / resume
- Analysis page for domain and link results
- Manual **Retry failed domains** for hard-failed chunks only

Partial failures inside a chunk that already has a result stay on the existing manual-retry policy so the same chunk is not posted twice.

### 4. Remote wipe and removal waves

- Delete a campaign locally, or wipe remote links then delete
- Remove selected domains: local detach, or wipe then detach
- Remove selected links from remote sites
- Update selected link URLs
- Retry, cancel, and force-abandon stuck pending/running rows
- Shared remote outcome rules: success, permanent, soft, host pressure
- Unique wipe/link-op workers use `Continue*` jobs instead of `release()`

### 5. Deletion progress

When a deletion wave starts, the list, drawer, and analysis page show the deletion process instead of a stale “Completed / 100%” distribution view.

Shown facts include:

- Deletion start time
- Sites done / left / total
- Last site finished time while the wave is running
- Exclusive leftover buckets: failed, running, host pressure, offline, soft error, retry wait, waiting

`deletion_started_at` is set on the first wave start. Retry keeps it. Cancel clears it.

### 6. Settings

Admins can change distribution defaults and runtime knobs from **Settings**:

- Default chunk size
- Concurrency, timeouts, attempts, queue tries
- Backoff schedules
- Auto-retry on/off, time, campaign cap, and queue limits

Saving a distribution runtime setting restarts queue workers. Saving only auto-retry settings does not.

### 7. Auto-retry for partial campaigns

Settled leftover work can be retried automatically or from the admin **Retry partial campaigns** button.

In scope:

- Distribution: Failed / Completed with failures
- Remote wipe: `remote_failed`
- Domain removal: `removing_domains_failed`
- Selected link removal: `removing_links_failed`

Behavior:

- Wait until the wave has no pending/running rows
- Check queue workload before probing
- Probe each unique failed domain once
- Retry only connected sites (`HTTP 200` and JSON `status: true`)
- Skip down, invalid, unconfirmed, and permanent delete errors
- Reset wipe/domain-removal attempts to 0
- Scheduled consideration is once per campaign per calendar day
- Manual admin run ignores the once-per-day stamp
- Off stops only the scheduled run

Job: `App\Jobs\AutoRetryPartialBatches`  
Command: `batches:auto-retry-partial`  
Queue: `default`

The Settings on/off control is a proper On/Off switch.

Doc: [`AUTO_RETRY.md`](AUTO_RETRY.md)

### 8. Realtime updates

- Reverb websockets for domain checks, imports, batch distribution, and deletion waves
- Broadcast jobs run on the `broadcasts` queue

Doc: [`websockets.md`](websockets.md)

### 9. Architecture notes

Batch, wipe, and link-op flow is mapped in [`ARCHITECTURE.md`](ARCHITECTURE.md).

## Queues in this project

| Queue | Purpose |
| --- | --- |
| `default` | Auto-retry coordinator job |
| `batch-distribution` | Distribute and retry distribution |
| `batch-deletion` | Wipe, domain removal, link removal, URL update |
| `broadcasts` | Live UI updates |
| `domain-connections` | Domain health checks |
| `domain-imports` | Domain imports |

Live also needs the scheduler (`schedule:run` every minute or `schedule:work`) and `reverb:start`.

`php artisan dev` starts the default queue listener, broadcasts listener, Reverb, and `schedule:work`. Named work queues still need their own workers.

## Tests covering the recent batch work

- `tests/Feature/BatchTest.php`
- `tests/Feature/BatchDistributionTest.php`
- `tests/Feature/BatchPauseTest.php`
- `tests/Feature/BatchRemoteDeleteTest.php`
- `tests/Feature/BatchRemoveDomainsTest.php`
- `tests/Feature/BatchRemoveLinksTest.php`
- `tests/Feature/BatchUpdateLinkTest.php`
- `tests/Feature/BatchLinkOperationsTest.php`
- `tests/Feature/BatchDeletionProgressTest.php`
- `tests/Feature/AutoRetryPartialBatchesTest.php`
- `tests/Feature/AutoRetrySettingsTest.php`
- `tests/Feature/SettingsPageTest.php`
- `tests/Feature/SettingsTimeoutCapTest.php`

## Deferred / not done

- Horizon
- Changing `APP_TIMEZONE` to `Asia/Karachi`
- Auto-retry for selected link URL updates
- Auto-retry for in-progress waves
- Changing the existing per-campaign / per-site retry buttons
- Production Supervisor configs in this repo
- Git history in this workspace (the project folder is not a Git repository)

## How to read the other docs

| File | Use it for |
| --- | --- |
| [`PROGRESS.md`](PROGRESS.md) | What has been built so far |
| [`AUTO_RETRY.md`](AUTO_RETRY.md) | Auto-retry usage, purpose, and closed plan flaws |
| [`ARCHITECTURE.md`](ARCHITECTURE.md) | Batch / wipe / link-op code flow |
| [`websockets.md`](websockets.md) | Reverb and broadcast workers |
| [`authentication.md`](authentication.md) | Login, OTP, and verification files |
| [`manual.md`](manual.md) | Original dashboard shell notes |

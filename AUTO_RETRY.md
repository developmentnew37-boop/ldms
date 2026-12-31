# Auto-retry for partial campaigns

This document explains how scheduled and manual auto-retry works, what problem it solves, and which plan flaws were removed before implementation.

## What it solves

Campaigns can finish with leftover work after some sites go down:

- Distribution ends as **Failed** or **Completed with failures**
- Remote wipe ends as `remote_failed`
- Domain removal ends as `removing_domains_failed`
- Selected link removal ends as `removing_links_failed`

Those leftovers used to need a person to click retry after the sites recovered. Auto-retry waits until a wave has settled, checks the failed sites, and retries only the sites that are connected again.

It does **not** retry:

- Selected link URL updates (`updating_links_failed`)
- Waves that still have pending or running rows
- Partial failures inside a distribution chunk that already has a result
- Down, invalid, or unconfirmed sites
- Permanent delete errors such as an invalid API key or HTTP 401/403/404/422

Existing per-campaign and per-site retry buttons stay the same. Those buttons still retry immediately and do not run the live status probe.

## How to use

### 1. Turn scheduled auto-retry on or keep the defaults

Open **Settings**. The auto-retry fields are:

| Setting | Default | Meaning |
| --- | --- | --- |
| Scheduled auto-retry | On | Off stops only the scheduled run |
| Auto-retry time | `00:00` | Start of the daily window, in the application timezone |
| Auto-retry campaign cap | 10 (max 50) | Total campaigns per pass across distribution and delete waves |
| Distribution queue limit | 25 | Skip distribution auto-retry while `batch-distribution` is busier than this |
| Deletion queue limit | 25 | Skip delete auto-retry while `batch-deletion` is busier than this |

The settings page shows the active timezone. This app is currently `UTC`. Pakistan midnight needs `APP_TIMEZONE=Asia/Karachi`. Changing that timezone is outside this feature.

Saving only auto-retry settings does **not** restart queue workers. Saving a distribution runtime setting still does.

### 2. Let the scheduler run

The command `batches:auto-retry-partial` runs every minute. After the configured time, if scheduled auto-retry is on and today’s window is unfinished, it dispatches one unique job on the `default` queue.

A busy queue does not close the day. The scheduler keeps trying later the same day. A campaign is considered by the schedule at most once per calendar day. Down sites stay failed until the next day, unless someone uses a manual retry.

Local `php artisan dev` now starts `schedule:work`. Production still needs cron `schedule:run` or a dedicated `schedule:work` process, plus workers for `default`, `batch-distribution`, and `batch-deletion`.

### 3. Start a pass by hand

Admins and super admins see **Retry partial campaigns** on the Links Batch page. Editors do not.

The button:

- Works even when scheduled auto-retry is off
- Ignores the once-per-day stamp, so an admin can run again after the scheduled pass
- Still uses the unique job, live probe, and queue limits

The page shows the last auto-retry summary. Toasts cover started, already running, nothing eligible, and busy queues.

Same-day recovery can also use the existing **Retry failed domains**, **Retry remote deletion**, per-site remote-delete retry, and **Retry link removals** buttons.

### 4. What one pass does

1. Check distribution and deletion queue size with `Queue::size()`. A busy distribution queue does not block delete retries, and the reverse is also true.
2. Pick up to the campaign cap, round-robin across distribution, wipe, domain removal, and link removal.
3. Probe each unique failed domain once. Connected means HTTP 200 and JSON `status: true`.
4. Re-lock the campaign. Skip it if it was cancelled, paused, moved to another wave, or still mixed with in-flight rows.
5. Retry only connected, non-permanent sites. Wipe and domain-removal retries reset `remote_delete_attempts` to 0 so an attempts-exhausted row can run again.
6. Stamp `last_auto_retried_at` after a finished probe. Leave the stamp empty if a needed domain was still checking, the probe budget ran out, or the queue hit its cap first.

## Plan flaws that were removed

These were gaps in the earlier auto-retry plan. The implemented behavior closes them.

1. **Failed status alone was treated as settled.** One site can mark a wipe or removal wave failed while other sites are still pending or running. Auto-retry now waits until no in-flight rows remain.
2. **Batch wipe retry did not reset attempts.** Reusing the old batch retry path left `remote_delete_attempts` at max, so `DeleteBatchFromDomain` failed immediately with attempts exhausted. Auto-retry now resets attempts to 0. Attempts-exhausted rows are retryable after that reset. Permanent errors stay skipped.
3. **Distribution and delete retries could stampede a busy queue.** Workload is checked before any status probe. `Queue::size()` is used, not `pendingSize()`. Enqueueing stops when the matching queue reaches its cap, and leftover campaigns stay unstamped for a later same-day pass.
4. **A single campaign cap per kind could retry too much work.** The cap is now a total across all four kinds, taken round-robin, default 10 and max 50.
5. **Shared domains could be probed once per campaign.** Each invocation probes a unique `domain_id` once, even when that site appears in both distribution and delete work.
6. **Off was easy to read as “disable every retry”.** Off stops only the scheduled run. The admin button still works.
7. **Manual retry needed a way to run again the same day.** The global button ignores `last_auto_retried_at`. The schedule still considers a campaign at most once per day. Clearing cache does not re-select a campaign already stamped today.
8. **A missed exact minute could skip midnight.** The scheduler runs every minute and starts when the current time is at or after the configured `HH:MM`.
9. **The coordinator job could sit on a queue local `artisan dev` does not consume.** The unique job runs on `default`. `schedule:work` is registered in the local artisan dev process list.
10. **Settings storage could destroy `00:00`.** Auto-retry time is stored as an `HH:MM` string, not cast to an integer. Boolean on/off is stored as `0`/`1`.
11. **Saving auto-retry settings would restart workers for no reason.** Worker restart now happens only when a distribution runtime setting changed.
12. **Partial-in-chunk distribution failures could be retried and double-post.** Auto-retry keeps the existing hard-fail rule from **Retry failed domains**.
13. **Checking domains could be probed or stamped too early.** A domain already `checking` is skipped, and affected campaigns stay unstamped for a later pass.
14. **A campaign could change after selection.** Each campaign is locked and re-checked after the probe. Cancelled, paused, or re-waved campaigns are not retried.

## Out of scope

- Selected link URL update auto-retry
- In-progress wipe, remove, or link-op waves
- Local detach, cancel remote delete, and force-abandon
- Changing the existing per-campaign and per-site retry buttons
- Redis cutover
- Changing `APP_TIMEZONE`

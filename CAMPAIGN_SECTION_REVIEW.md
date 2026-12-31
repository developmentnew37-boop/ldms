# Campaigns section review

Review date: 27 Dec 2026

This file lists confirmed issues and useful improvements in the Campaigns workspace. It covers UI/UX, assignment logic, backend, queues, and tests. Link batches were used only as a comparison. No code was changed as part of this review.

Live browser login was not available during this pass. UI findings come from the current Blade/JS and from the Campaign Domains page (empty catalog, Hide all / Show all disabled until a domain exists).

## What is already in good shape

- Campaigns use separate tables, routes, jobs, queues, and Echo channels from Link batches.
- The same host can exist in both workspaces.
- Distribution posts only that site’s assigned links and sends the campaign id as remote `batch_id`.
- Progress totals use assigned deliveries (`sum(campaign_sites.total_links)`), not `client links × sites`.
- Collision lookup blocks campaign distribution, wipe, domain removal, link remove, and URL update when the same host already has that id from Link batches.
- Campaign pages submit to campaign routes. Campaign JS listens on `admin.campaigns` / `user.{id}.campaigns` and `*.campaign-domains`.
- Hide/show exists only on Campaign Domains. Hide all / Show all stay disabled while the catalog is empty.
- Horizon has campaign supervisors for `campaign-distribution`, `campaign-deletion`, `campaign-connections`, `campaign-imports`, `campaign-broadcasts`, and `campaign-default`.
- `campaigns:auto-retry-partial` is scheduled every minute and stays on campaign records.

## Priority 1 — fix these first

### 1. Campaign-level remote-wipe retry does not reset attempts

**Where:** `app/Http/Controllers/CampaignController.php` `retryRemoteDelete()`  
**Also:** `app/Jobs/DeleteCampaignFromSite.php` stops when `remote_delete_attempts >= max_send_attempts`.

The list/analysis “Retry remote deletion” action sets failed sites back to `pending` but leaves `remote_delete_attempts` unchanged. After the send budget is exhausted, the job immediately fails again with “Remote delete attempts exhausted.”

Per-site retry and auto-retry already reset attempts to `0`. The campaign-level retry should do the same.

This is also true of the cloned Link batches retry path. Campaigns should still fix it, because operators will hit it.

### 2. Cancelling a full remote wipe leaves site delete state behind

**Where:** `CampaignController::cancelRemoteDelete()`

Domain-removal cancel clears `pending` / `running` / `failed` site rows. Full-wipe cancel only clears campaign `deletion_status`. Site `remote_delete_status`, counts, and errors stay behind.

`PresentCampaignRemoteDelete::remoteDeleteSummary()` still builds a wipe summary when `deletion_status` is null if any site has `remote_delete_status`. After cancel, analysis can still look like a wipe is active or finished.

Fix: clear site remote-delete fields on full-wipe cancel, the same way domain-removal cancel does.

### 3. URL update accepts a longer URL than `campaign_links.link` can store

**Where:** `CampaignController::updateLink()` validates `updated_url` with `max:2048`.  
**Where:** `campaign_links.link` is `string(1000)`. Create validation already caps URLs at 1000.

A 1001–2048 character URL can be queued and applied remotely, then local finalize can fail on PostgreSQL length. The wave can stick with remotes ahead of local data.

Fix: use the same 1000-character cap as campaign create.

### 4. Campaign domain delete dialog still talks about batches

**Where:** Campaign Domains includes the shared `resources/views/components/dashboard/domain-delete-dialog.blade.php`:

> Domains used by a batch cannot be deleted.

On Campaign Domains the backend returns “This domain is in use.” The dialog should say the domain is used by a campaign, or simply “in use”.

### 5. Analysis Links tab shows an empty Chunk column

**Where:** `resources/views/admin/campaign-analysis.blade.php`  
**Where:** `CampaignController::analysisLinkRows()` returns serial, id, keyword, url, nofollow only.

Campaign chunks live on `campaign_site_links`, per site. A campaign client link does not have one chunk id. The column currently prints `link.chunk_id`, which is empty.

Fix: remove the Chunk column, or replace it with assigned-site count / per-site chunk info.

## Priority 2 — logic and correctness

### 6. Remote chunk success/fail counts are not clamped

**Where:** `DistributeCampaignToSite::classifyResponse()` and `RecordCampaignSiteChunkResult::recordSuccess()`

Remote `success` / `failed` values are only forced to `>= 0`. They are not capped to the chunk size.

- Inflated counts can break `CHECK (completed_links + failed_links <= total_links)` and abort the job mid-distribution.
- Undercounts can mark a site complete while campaign `processed_count` stays below `delivery_total`, so the campaign stays **Processing**.

Fix: clamp remote counts to the requested chunk size, and prefer counting the returned payload when it is present.

### 7. Selected-link removal can decrement the wrong site counter

**Where:** `FinalizeCampaignLinkRemoval::deleteLinkAndAdjustCounters()`

Per-assignment success/fail is not stored. Removal always decrements `completed_links` first when it is `> 0`, otherwise `failed_links`.

On a mixed site (1 success + 1 fail), removing the failed link can turn counters into `completed=0, failed=1` instead of `completed=1, failed=0`. Campaign progress then drifts.

Fix: store per-assignment result, or recompute site counters from remaining `campaign_site_links`.

### 8. Wipe / URL-update remotes do not treat “batch id already exists” like distribution

Distribution treats remote 409 / existing `batch_id` as a permanent collision. Wipe, by-url delete, and URL update go through `ClassifyRemoteBatchLinkOutcome`, which does not special-case 409.

Local host+id lookup still blocks when the other workspace row exists. If that local row is missing but the remote still has the id, a campaign wipe can DELETE by-batch-id on the shared remote site.

Fix: reuse the same remote collision classifier on campaign wipe/update jobs.

### 9. Collision is not checked at campaign create

Create stores the campaign and starts distribution. A colliding site fails later. That is acceptable, but the create response does not warn that one or more sites will fail because the host already has this id from Link batches.

Improvement: after create, surface a warning when any selected host already has the same id in the other workspace.

### 10. `removeLinks()` / `updateLink()` can race

Both check `hasActiveDeletionWork()` on an unlocked campaign row. Two concurrent requests can both pass and start overlapping waves.

Fix: lock the campaign row in a transaction before starting a deletion wave. `RetryFailedCampaignRemoteWipe` already does this.

### 11. Force-abandon can lose to an in-flight job

Force-abandon marks pending/running rows failed. An in-flight job can later write `succeeded` without re-reading status, then finalize a local delete/update.

Fix: jobs should re-read row status before recording success, or abandon should bump a generation the job checks.

### 12. Local delete is allowed while distribution is still running

`destroy` with `mode=local` blocks only active deletion work, not in-progress distribution. Jobs no-op after the campaign is gone, but remotes keep links already posted.

Improvement: block local delete until distribution is paused or finished, or require remote wipe for campaigns that already published links.

### 13. Campaign auto-retry job timeout can be too short

`AutoRetryPartialCampaigns` timeout is 120 seconds, `tries = 1`. It can probe up to 40 domains, in pools of 10, with 10s HTTP timeout and retries. Slow sites can kill the run.

Fix: raise the job timeout, or cap probe time so the job finishes inside 120 seconds.

### 14. Validation gaps on campaign create

`StoreCampaignRequest` requires `chunksize` and `links_per_site` to be at least 1, and client links at most 5000. It does not set a max for:

- `chunksize`
- `links_per_site`
- `domain_ids` count

Very large values can create huge assignment/chunk workloads.

Also, create does not require selected domains to be connected. Disconnected hosts are accepted and fail later, which may be intended. If so, the create UI should say that.

### 15. Hide all / Show all can finish out of order

Visibility unique ids include the boolean, so hide and show can both be queued for the same domain. The last remote write wins, and the stored value follows whichever job finishes last.

Improvement: unique per domain only, and ignore a stale job whose requested value is no longer the latest request.

## Priority 3 — UI/UX

### 16. Links per site is under-explained

Create drawer copy:

> Each selected site receives this many links, wrapping the list when needed.

That omits later rounds that give leftover links to earlier sites, and that assigned deliveries are not `client links × domains`.

Step 3 summary still uses batch chunk math: `ceil(client links / chunksize)`. Campaign chunks are per site from the assigned count. The summary also omits Links per site and expected deliveries.

### 17. List and detail copy still uses batch totals

- Detail drawer heading: `Distribution deliveries (link × domain)`
- Campaign list Links column shows `total_links` (client links), while progress uses assigned deliveries
- Directory copy: “split keyword and URL pairs”

Show **Client links** and **Assigned deliveries** as separate numbers.

### 18. Analysis live updates do not refresh the numbers

Analysis summary cards and domain-row counters are server-rendered. Echo progress updates change status/pause flags, not Deliveries / Distributed / Queued / Failed or per-site completed/failed counts. Users must Refresh to see the numbers move.

Retry failed domains on analysis also keeps a page-load count.

### 19. Cancel / pause responses drop link-update UI flags

`applyPresentedCampaign()` in `resources/js/campaigns/analysis.js` forwards wipe/removal fields but not `has_active_link_update`, `can_update_links`, or `link_update`. If live updates are down, cancelling a URL update can leave the update UI on screen.

Domain-removal checkboxes are server-rendered behind `can_remove_domains`. After cancel they do not return until Refresh.

### 20. Hide/show wording is vague, and labels stay stale until the job finishes

Current copy: “Hide and show apply to every hidden link on the remote site.”  
Confirm text: “Hide hidden links on example.com?”

Say clearly that this toggles every hidden link on that remote site, including links posted by Link batches if the same host exists there.

After Hide/Show, the API returns the old `show_hidden_links` because the job is only queued. The row label stays Shown/Hidden/unknown until Echo lands. Show a Queued state.

Hide all / Show all use the full catalog (`unfiltered_total`) and ignore current filters. Say that in the confirm dialog.

Hide all / Show all being greyed out on an empty catalog is expected, not a bug.

### 21. Campaign catalogs reuse the same titles as Link batches

Campaign Domains, Categories, and Groups use the same page title, H1, and sidebar labels as Distribution. Collapsed sidebar tooltips also say only “Domains”. Operators can open the wrong catalog.

Use “Campaign domains”, “Campaign categories”, and “Campaign groups” in titles, headings, and tooltips.

### 22. Deletion copy is generic or internal

Analysis and URL-update cards say “Deletion started” for wipe, link removal, and URL update. Link operations copy says “wave”. Prefer “Wipe started”, “Link removal started”, “URL update started”.

### 23. Missing confirmations

Campaigns list cancel remote delete has no confirm. Admin “Retry partial campaigns” is a full POST with no confirm. Pause/resume also have no confirm.

### 24. Create drawer Next is disabled with no reason

Next stays disabled until the current step is valid, but field errors appear only after Next/submit. Show why Next is disabled.

### 25. Layout and accessibility

- Campaigns Actions column is 6.5rem with several icon buttons. Tablet tables get cramped.
- Campaign domains use a wide table and no mobile cards. Hide/show adds two more action buttons.
- Analysis tabs have `role="tab"` but no ids / `aria-controls`.
- Chunk size is a span, not a label tied to the input.
- Some fetch/form errors have no `role="alert"`.
- Campaign workspace `destroy()` is empty and does not leave the Echo channel.

## Priority 4 — performance and maintainability

### 26. Campaigns index loads too much

`campaignsFor()` loads every campaign plus sites and domains, then presents each row. `domainsFor()` loads every campaign domain into the create form. This will slow down as catalogs grow.

Improvements:

- Paginate the campaigns list, or load a lighter index payload.
- Load create-form domains through search/pagination, the same way domain transfer options already do.
- Compute retryable counts without walking every site on every index row if the list grows large. Today sites are eager-loaded, so this is in-memory rather than N+1, but the page payload is still large.

### 27. `removeLinks()` queries assignments once per selected link

The first assignment lookup is batched. Then each selected link queries `campaign_site_links` again. Batch those lookups.

### 28. CampaignController is a large clone of BatchController

The campaign controller is about 2000 lines. Retry/cancel already diverged from auto-retry services. Future Link batch fixes will not land on campaigns automatically.

Improvement: keep extracting shared campaign services, and add campaign tests whenever a batch bug is fixed.

### 29. Leftover batch names in campaign code

These do not currently write the wrong tables, but they make later edits risky:

- Comment: “Seed remote_delete_* on batch_domains”
- Result key `batch_deleted`
- JS locals named `batch` on campaign pages
- CSS class names such as `batch-table` (not user-facing)

### 30. Broadcast coalesce is not atomic

Campaign progress/delete/domain broadcasts merge cache buffers with get/put. Concurrent workers can drop ids. Live UI can stall until the next event.

## Tests to add

Existing campaign tests cover workspace isolation, wrap examples, assigned-link posting, collision on distribution and wipe, pause/resume, visibility queueing, and auto-retry isolation.

Add tests for:

- Campaign-level remote-wipe retry after exhausted attempts
- Full-wipe cancel clearing site remote-delete state
- URL update longer than 1000 characters
- Collision on selected-link remove/update
- Inflated/deflated remote chunk counts
- Mixed success/fail link-removal counters
- Domain transfer, bulk retry, recheck-matching
- Cross-user 404 on campaign mutate, store with another user’s domains, import show/destroy
- Cancel / force-abandon flows
- Concurrent remove-links / pause

## Out of scope, but operators will notice

These were left out of the original campaign plan:

- Dashboard is still Link batches only.
- Settings still says default chunk size applies to “new batches only”, while the campaign drawer uses that default.
- Campaign auto-retry is controlled by `config/campaign_auto_retry.php` / env, not the Settings page. Batch auto-retry settings do not change campaign auto-retry.

If operators expect one Settings screen, add a clearly labeled campaign section later. Do not silently reuse batch settings unless that is an explicit product decision.

## Suggested fix order

1. Wipe retry attempt reset, wipe cancel cleanup, URL length cap.
2. Campaign domain delete copy, empty Chunk column, Links per site / assigned-delivery copy, catalog titles.
3. Clamp remote chunk counts, fix link-removal counters, lock deletion-wave starts.
4. Analysis live counters, cancel UI flags, hide/show queued state and clearer copy.
5. Pagination / lighter create-form domain loading.
6. Tests for the new failure paths.

## Review notes

- Campaign PHP does not write `batches`, `batch_domains`, `links`, or `domains`. The only production cross-read is the collision lookup.
- Shared CSS/JS names such as `batch` are not themselves user-facing bugs.
- Some defects were copied from Link batches. They still affect Campaigns and should be fixed in the campaign code.

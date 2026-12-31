@extends('layouts.dashboard')

@section('title', 'Settings')

@section('content')
    @php
        $settings = $settings ?? [];
        $old = fn (string $key) => old($key, $settings[$key] ?? '');
        $advancedOpen = $errors->hasAny([
            'run_budget_seconds',
            'job_timeout_seconds',
            'queue_tries',
            'continue_release_seconds',
            'group_slot_ttl_seconds',
            'soft_transient_backoff',
            'host_pressure_backoff',
        ]);
        $field = function (string $key, bool $invalid = false) use ($errors): string {
            return 'profile-input-shell'.($errors->has($key) || $invalid ? ' is-invalid' : '');
        };
    @endphp

    <div class="settings-workspace min-w-0" x-data="{ advancedOpen: {{ $advancedOpen ? 'true' : 'false' }} }">
        <header class="mb-7 max-w-3xl">
            <p class="text-xs font-semibold uppercase tracking-[0.14em] text-[var(--color-logo,#ff4a17)]">Workspace</p>
            <h1 class="settings-page-title mt-2 text-3xl text-ink sm:text-4xl">Settings</h1>
            <p class="mt-2 text-sm leading-relaxed text-ink-soft sm:text-[0.95rem]">
                Tune batch defaults and the distribution engine for this DiamondLinks workspace.
            </p>
        </header>

        <section class="settings-hero mb-6" aria-label="Settings summary">
            <div class="settings-hero-grid" aria-hidden="true"></div>
            <div class="relative z-10">
                <p class="settings-hero-kicker">Runtime config</p>
                <h2 class="settings-hero-title">Distribution controls</h2>
                <p class="settings-hero-copy">
                    Safe defaults cover everyday throughput. Advanced knobs control budgets, locks, and backoff schedules.
                    Saving signals queue workers to restart with the new values.
                </p>
                <div class="settings-hero-pills">
                    <span class="settings-hero-pill">Chunk default {{ $old('default_chunksize') }}</span>
                    <span class="settings-hero-pill">{{ $old('max_concurrent_per_group') }} concurrent / group</span>
                    <span class="settings-hero-pill">{{ $old('max_send_attempts') }} send attempts</span>
                </div>
            </div>
        </section>

        <div class="settings-notice mb-6" role="status">
            <span class="settings-notice-icon" aria-hidden="true"><x-icon name="triangle-alert" class="size-4" /></span>
            <p>
                Distribution settings apply to <strong class="font-semibold">new job runs</strong> after workers restart.
                Default chunk size applies to <strong class="font-semibold">new batches</strong> only.
            </p>
        </div>

        @if ($errors->any())
            <div class="mb-6 rounded-xl border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-danger-edge dark:bg-danger/10 dark:text-danger" role="alert">
                Fix the highlighted fields and try again.
            </div>
        @endif

        <form method="post" action="{{ route('admin.settings.update') }}">
            @csrf
            @method('PUT')

            <div class="settings-shell">
                <div class="settings-main min-w-0">
                    <section class="settings-card" aria-labelledby="settings-safe-heading">
                        <div class="settings-card-head">
                            <span class="settings-card-icon" aria-hidden="true"><x-icon name="check" class="size-4" /></span>
                            <div>
                                <h2 id="settings-safe-heading" class="settings-card-title">Safe defaults</h2>
                                <p class="settings-card-copy">Everyday knobs that are usually safe to adjust without stalling the engine.</p>
                            </div>
                        </div>

                        <div class="settings-card-body grid gap-5 sm:grid-cols-2">
                            <label class="profile-field" for="default_chunksize">
                                <span class="profile-field-label">Default chunk size</span>
                                <div class="{{ $field('default_chunksize') }}">
                                    <span class="profile-field-icon" aria-hidden="true"><x-icon name="link" class="size-4" /></span>
                                    <input id="default_chunksize" name="default_chunksize" type="number" min="1" value="{{ $old('default_chunksize') }}" aria-invalid="{{ $errors->has('default_chunksize') ? 'true' : 'false' }}">
                                </div>
                                <p class="profile-field-hint">Seeds the new-batch form. Links are grouped into chunks of this size.</p>
                                @error('default_chunksize')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field" for="max_concurrent_per_group">
                                <span class="profile-field-label">Max concurrent per group</span>
                                <div class="{{ $field('max_concurrent_per_group') }}">
                                    <span class="profile-field-icon" aria-hidden="true"><x-icon name="folder" class="size-4" /></span>
                                    <input id="max_concurrent_per_group" name="max_concurrent_per_group" type="number" min="1" value="{{ $old('max_concurrent_per_group') }}">
                                </div>
                                <p class="profile-field-hint">How many domains from the same group may post links at once.</p>
                                @error('max_concurrent_per_group')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field" for="max_send_attempts">
                                <span class="profile-field-label">Max send attempts</span>
                                <div class="{{ $field('max_send_attempts') }}">
                                    <span class="profile-field-icon" aria-hidden="true"><x-icon name="refresh" class="size-4" /></span>
                                    <input id="max_send_attempts" name="max_send_attempts" type="number" min="1" value="{{ $old('max_send_attempts') }}">
                                </div>
                                <p class="profile-field-hint">HTTP / host-pressure failures counted against a domain before it fails.</p>
                                @error('max_send_attempts')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field" for="http_connect_timeout_seconds">
                                <span class="profile-field-label">HTTP connect timeout (seconds)</span>
                                <div class="{{ $field('http_connect_timeout_seconds') }}">
                                    <span class="profile-field-icon" aria-hidden="true"><x-icon name="globe" class="size-4" /></span>
                                    <input id="http_connect_timeout_seconds" name="http_connect_timeout_seconds" type="number" min="1" value="{{ $old('http_connect_timeout_seconds') }}">
                                </div>
                                <p class="profile-field-hint">Time to establish a connection when posting chunks.</p>
                                @error('http_connect_timeout_seconds')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <div class="profile-field">
                                <span class="profile-field-label" id="auto_retry_enabled_label">Scheduled auto-retry</span>
                                <input type="hidden" name="auto_retry_enabled" value="0">
                                <label class="settings-switch{{ $errors->has('auto_retry_enabled') ? ' is-invalid' : '' }}" for="auto_retry_enabled">
                                    <input
                                        id="auto_retry_enabled"
                                        class="settings-switch-input"
                                        name="auto_retry_enabled"
                                        type="checkbox"
                                        role="switch"
                                        value="1"
                                        aria-labelledby="auto_retry_enabled_label"
                                        @checked((int) $old('auto_retry_enabled') === 1)
                                    >
                                    <span class="settings-switch-track" aria-hidden="true">
                                        <span class="settings-switch-thumb"></span>
                                    </span>
                                    <span class="settings-switch-copy">
                                        <span class="settings-switch-state">
                                            <span class="settings-switch-off">Off</span>
                                            <span class="settings-switch-on">On</span>
                                        </span>
                                        <span class="settings-switch-detail">Scheduled window only</span>
                                    </span>
                                </label>
                                <p class="profile-field-hint">Off stops only the scheduled run. The batches Retry partial batches button still works.</p>
                                @error('auto_retry_enabled')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <label class="profile-field" for="auto_retry_at">
                                <span class="profile-field-label">Auto-retry time</span>
                                <div class="{{ $field('auto_retry_at') }}">
                                    <input id="auto_retry_at" name="auto_retry_at" type="time" value="{{ $old('auto_retry_at') }}">
                                </div>
                                <p class="profile-field-hint">Uses the application timezone ({{ config('app.timezone') }}). Pakistan midnight needs APP_TIMEZONE=Asia/Karachi.</p>
                                @error('auto_retry_at')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field" for="auto_retry_batch_limit">
                                <span class="profile-field-label">Auto-retry batch cap</span>
                                <div class="{{ $field('auto_retry_batch_limit') }}">
                                    <input id="auto_retry_batch_limit" name="auto_retry_batch_limit" type="number" min="1" max="50" value="{{ $old('auto_retry_batch_limit') }}">
                                </div>
                                <p class="profile-field-hint">Total batches per pass across distribution and delete waves.</p>
                                @error('auto_retry_batch_limit')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field" for="auto_retry_max_pending_jobs">
                                <span class="profile-field-label">Distribution queue limit</span>
                                <div class="{{ $field('auto_retry_max_pending_jobs') }}">
                                    <input id="auto_retry_max_pending_jobs" name="auto_retry_max_pending_jobs" type="number" min="0" value="{{ $old('auto_retry_max_pending_jobs') }}">
                                </div>
                                <p class="profile-field-hint">Skip distribution auto-retry while batch-distribution jobs exceed this count.</p>
                                @error('auto_retry_max_pending_jobs')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field" for="auto_retry_max_pending_deletion_jobs">
                                <span class="profile-field-label">Deletion queue limit</span>
                                <div class="{{ $field('auto_retry_max_pending_deletion_jobs') }}">
                                    <input id="auto_retry_max_pending_deletion_jobs" name="auto_retry_max_pending_deletion_jobs" type="number" min="0" value="{{ $old('auto_retry_max_pending_deletion_jobs') }}">
                                </div>
                                <p class="profile-field-hint">Skip delete auto-retry while batch-deletion jobs exceed this count.</p>
                                @error('auto_retry_max_pending_deletion_jobs')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field" for="webhook_rotate_hours">
                                <span class="profile-field-label">Webhook rotation (hours)</span>
                                <div class="{{ $field('webhook_rotate_hours') }}">
                                    <span class="profile-field-icon" aria-hidden="true"><x-icon name="lock" class="size-4" /></span>
                                    <input id="webhook_rotate_hours" name="webhook_rotate_hours" type="number" min="1" max="8760" value="{{ $old('webhook_rotate_hours') }}">
                                </div>
                                <p class="profile-field-hint">Every user webhook secret rotates after this many hours. A leaked secret stays usable only until the next rotation plus a 1-hour grace window.</p>
                                @error('webhook_rotate_hours')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field sm:col-span-2" for="http_timeout_seconds">
                                <span class="profile-field-label">HTTP timeout (seconds)</span>
                                <div class="{{ $field('http_timeout_seconds') }} sm:max-w-md">
                                    <span class="profile-field-icon" aria-hidden="true"><x-icon name="lock" class="size-4" /></span>
                                    <input id="http_timeout_seconds" name="http_timeout_seconds" type="number" min="1" value="{{ $old('http_timeout_seconds') }}">
                                </div>
                                <p class="profile-field-hint">Overall request timeout when posting chunks. Must be at least the connect timeout.</p>
                                @error('http_timeout_seconds')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>
                        </div>
                    </section>

                    <section class="settings-card settings-card-advanced" aria-labelledby="settings-advanced-heading">
                        <button
                            type="button"
                            class="settings-card-head settings-advanced-toggle"
                            @click="advancedOpen = !advancedOpen"
                            :aria-expanded="advancedOpen.toString()"
                            aria-controls="settings-advanced-fields"
                        >
                            <span class="settings-card-icon" aria-hidden="true"><x-icon name="triangle-alert" class="size-4" /></span>
                            <div class="min-w-0 flex-1">
                                <h2 id="settings-advanced-heading" class="settings-card-title">Advanced distribution</h2>
                                <p class="settings-card-copy">Engine timing, queue tries, slot locks, and backoff schedules. Incorrect values can stall or duplicate work.</p>
                            </div>
                            <span class="settings-advanced-chevron" :class="advancedOpen && 'is-open'" aria-hidden="true">
                                <x-icon name="chevron" class="size-4" />
                            </span>
                        </button>

                        <div id="settings-advanced-fields" class="settings-card-body grid gap-5 sm:grid-cols-2" x-show="advancedOpen" x-cloak x-transition.opacity.duration.150ms>
                            <label class="profile-field" for="run_budget_seconds">
                                <span class="profile-field-label">Run budget (seconds)</span>
                                <div class="{{ $field('run_budget_seconds') }}">
                                    <input id="run_budget_seconds" name="run_budget_seconds" type="number" min="1" max="600" value="{{ $old('run_budget_seconds') }}">
                                </div>
                                <p class="profile-field-hint">Soft time budget per DistributeBatchToDomain run before re-queue.</p>
                                @error('run_budget_seconds')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field" for="job_timeout_seconds">
                                <span class="profile-field-label">Job timeout (seconds)</span>
                                <div class="{{ $field('job_timeout_seconds') }}">
                                    <input id="job_timeout_seconds" name="job_timeout_seconds" type="number" min="1" max="600" value="{{ $old('job_timeout_seconds') }}">
                                </div>
                                <p class="profile-field-hint">Worker timeout for a distribution job. Must be at least the run budget, and at most 600 seconds so the queue cannot redeliver a still-running job.</p>
                                @error('job_timeout_seconds')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field" for="queue_tries">
                                <span class="profile-field-label">Queue tries</span>
                                <div class="{{ $field('queue_tries') }}">
                                    <input id="queue_tries" name="queue_tries" type="number" min="1" value="{{ $old('queue_tries') }}">
                                </div>
                                <p class="profile-field-hint">Laravel job tries (kept high so group-slot waits do not burn send budget).</p>
                                @error('queue_tries')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field" for="group_slot_ttl_seconds">
                                <span class="profile-field-label">Group slot TTL (seconds)</span>
                                <div class="{{ $field('group_slot_ttl_seconds') }}">
                                    <input id="group_slot_ttl_seconds" name="group_slot_ttl_seconds" type="number" min="1" value="{{ $old('group_slot_ttl_seconds') }}">
                                </div>
                                <p class="profile-field-hint">Lock TTL for a group slot. Must be at least run budget + 10.</p>
                                @error('group_slot_ttl_seconds')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field" for="continue_release_seconds">
                                <span class="profile-field-label">Continue release (seconds)</span>
                                <div class="{{ $field('continue_release_seconds') }}">
                                    <input id="continue_release_seconds" name="continue_release_seconds" type="number" min="1" value="{{ $old('continue_release_seconds') }}">
                                </div>
                                <p class="profile-field-hint">Short delay before continuing a budgeted run.</p>
                                @error('continue_release_seconds')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field sm:col-span-2" for="soft_transient_backoff">
                                <span class="profile-field-label">Soft transient backoff (seconds)</span>
                                <div class="{{ $field('soft_transient_backoff') }}">
                                    <input id="soft_transient_backoff" name="soft_transient_backoff" type="text" value="{{ $old('soft_transient_backoff') }}" placeholder="60, 120, 300, 600">
                                </div>
                                <p class="profile-field-hint">Comma-separated ascending delays between soft transient send attempts.</p>
                                @error('soft_transient_backoff')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>

                            <label class="profile-field sm:col-span-2" for="host_pressure_backoff">
                                <span class="profile-field-label">Host pressure backoff (seconds)</span>
                                <div class="{{ $field('host_pressure_backoff') }}">
                                    <input id="host_pressure_backoff" name="host_pressure_backoff" type="text" value="{{ $old('host_pressure_backoff') }}" placeholder="300, 600, 1200, 1800">
                                </div>
                                <p class="profile-field-hint">Comma-separated ascending delays when a host is under pressure.</p>
                                @error('host_pressure_backoff')
                                    <p class="profile-field-error">{{ $message }}</p>
                                @enderror
                            </label>
                        </div>
                    </section>

                    <div class="settings-save-bar">
                        <button type="submit" class="domain-button domain-button-primary">
                            <x-icon name="check" class="size-4" />
                            Save settings
                        </button>
                        <p class="settings-save-note">Saving restarts queue workers so they load the new config.</p>
                    </div>
                </div>

                <aside class="settings-side">
                    <section class="settings-side-card settings-side-card-soft">
                        <div class="settings-side-head">
                            <span class="settings-side-icon" aria-hidden="true"><x-icon name="shield" class="size-4" /></span>
                            <h2 class="settings-side-title">Operator tips</h2>
                        </div>
                        <div class="settings-side-body">
                            <ul class="settings-tip-list">
                                <li><span class="settings-tip-dot" aria-hidden="true"></span><span>Keep job timeout at or above the run budget.</span></li>
                                <li><span class="settings-tip-dot" aria-hidden="true"></span><span>Group slot TTL should stay at least run budget + 10 seconds.</span></li>
                                <li><span class="settings-tip-dot" aria-hidden="true"></span><span>Backoff lists must be positive integers in ascending order.</span></li>
                                <li><span class="settings-tip-dot" aria-hidden="true"></span><span>In-flight jobs keep old values until they re-queue after restart.</span></li>
                            </ul>
                        </div>
                    </section>

                    <section class="settings-side-card">
                        <div class="settings-side-head">
                            <span class="settings-side-icon" aria-hidden="true"><x-icon name="link" class="size-4" /></span>
                            <h2 class="settings-side-title">Related</h2>
                        </div>
                        <div class="settings-side-body space-y-2">
                            <a href="{{ route('admin.batches.index') }}" class="settings-link">
                                <span class="settings-link-icon"><x-icon name="link" class="size-4" /></span>
                                <span class="settings-link-copy">
                                    <span class="settings-link-title">Link batches</span>
                                    <span class="settings-link-sub">Uses the default chunk size</span>
                                </span>
                                <x-icon name="chevron-right" class="size-4 shrink-0 text-ink-soft" />
                            </a>
                            <a href="{{ route('admin.accounts.index') }}" class="settings-link">
                                <span class="settings-link-icon"><x-icon name="users" class="size-4" /></span>
                                <span class="settings-link-copy">
                                    <span class="settings-link-title">Team accounts</span>
                                    <span class="settings-link-sub">Who can change these settings</span>
                                </span>
                                <x-icon name="chevron-right" class="size-4 shrink-0 text-ink-soft" />
                            </a>
                            <a href="{{ route('admin.profile.edit') }}" class="settings-link">
                                <span class="settings-link-icon"><x-icon name="user" class="size-4" /></span>
                                <span class="settings-link-copy">
                                    <span class="settings-link-title">My profile</span>
                                    <span class="settings-link-sub">Your personal account details</span>
                                </span>
                                <x-icon name="chevron-right" class="size-4 shrink-0 text-ink-soft" />
                            </a>
                        </div>
                    </section>
                </aside>
            </div>
        </form>
    </div>
@endsection

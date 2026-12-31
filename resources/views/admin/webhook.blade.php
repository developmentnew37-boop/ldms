@extends('layouts.dashboard')

@section('title', 'Webhook')

@section('content')
    <div
        class="webhook-workspace min-w-0"
        x-data="{
            revealed: false,
            copied: '',
            async copy(value, key) {
                try {
                    await navigator.clipboard.writeText(value);
                    this.copied = key;
                    setTimeout(() => { if (this.copied === key) this.copied = ''; }, 1600);
                } catch (error) {
                    this.copied = '';
                }
            }
        }"
    >
        <header class="mb-7 max-w-3xl">
            <p class="text-xs font-semibold uppercase tracking-[0.14em] text-[var(--color-logo,#ff4a17)]">Workspace</p>
            <h1 class="webhook-page-title mt-2 text-3xl text-ink sm:text-4xl">Webhook</h1>
            <p class="mt-2 text-sm leading-relaxed text-ink-soft sm:text-[0.95rem]">
                Remote sites can register or refresh a domain with your rotating Bearer secret.
                Secrets rotate every {{ $rotateHours }} hour{{ $rotateHours === 1 ? '' : 's' }}.
            </p>
        </header>

        <section class="settings-card mb-6" aria-labelledby="webhook-endpoint-heading">
            <div class="settings-card-head">
                <span class="settings-card-icon" aria-hidden="true"><x-icon name="lock" class="size-4" /></span>
                <div>
                    <h2 id="webhook-endpoint-heading" class="settings-card-title">Endpoint</h2>
                    <p class="settings-card-copy">Send <code>Authorization: Bearer</code> with the current secret. After rotation, the previous secret works for 1 hour.</p>
                </div>
            </div>
            <div class="settings-card-body grid gap-5">
                <div>
                    <p class="profile-field-label">Webhook URL</p>
                    <div class="mt-2 flex flex-col gap-2 sm:flex-row sm:items-center">
                        <code class="webhook-secret-value grow rounded-xl border border-[var(--color-rule)] bg-white px-3 py-2 text-sm dark:bg-raised">{{ $webhookUrl }}</code>
                        <button type="button" class="domain-button" @click="copy(@js($webhookUrl), 'url')">
                            <x-icon name="copy" class="size-4" />
                            <span x-text="copied === 'url' ? 'Copied' : 'Copy URL'"></span>
                        </button>
                    </div>
                </div>

                <div>
                    <p class="profile-field-label">Secret refresh URL</p>
                    <div class="mt-2 flex flex-col gap-2 sm:flex-row sm:items-center">
                        <code class="webhook-secret-value grow rounded-xl border border-[var(--color-rule)] bg-white px-3 py-2 text-sm dark:bg-raised">{{ $secretUrl }}</code>
                        <button type="button" class="domain-button" @click="copy(@js($secretUrl), 'secret-url')">
                            <x-icon name="copy" class="size-4" />
                            <span x-text="copied === 'secret-url' ? 'Copied' : 'Copy URL'"></span>
                        </button>
                    </div>
                    <p class="profile-field-hint mt-2">GET this URL with the current or previous Bearer secret to read the current secret.</p>
                </div>

                <div>
                    <p class="profile-field-label">Current secret</p>
                    <div class="mt-2 flex flex-col gap-2 sm:flex-row sm:items-center">
                        <code class="webhook-secret-value grow rounded-xl border border-[var(--color-rule)] bg-white px-3 py-2 text-sm dark:bg-raised" x-text="revealed ? @js($secret) : '••••••••••••••••••••••••••••••••'"></code>
                        <button type="button" class="domain-button" @click="revealed = ! revealed">
                            <x-icon name="eye" class="size-4" />
                            <span x-text="revealed ? 'Hide' : 'Reveal'"></span>
                        </button>
                        <button type="button" class="domain-button" @click="copy(@js($secret), 'secret')">
                            <x-icon name="copy" class="size-4" />
                            <span x-text="copied === 'secret' ? 'Copied' : 'Copy secret'"></span>
                        </button>
                    </div>
                    <p class="profile-field-hint mt-2">
                        Last rotated {{ $rotatedAt?->timezone(config('app.timezone'))->format('M j, Y H:i') ?? 'just now' }}.
                        Next rotation {{ $nextRotation?->timezone(config('app.timezone'))->format('M j, Y H:i') ?? 'pending' }}.
                        @if ($previousValidUntil && $previousValidUntil->isFuture())
                            Previous secret valid until {{ $previousValidUntil->timezone(config('app.timezone'))->format('M j, Y H:i') }}.
                        @endif
                    </p>
                </div>

                <form method="post" action="{{ route('admin.webhook.rotate') }}">
                    @csrf
                    <button type="submit" class="domain-button domain-button-primary">
                        <x-icon name="refresh" class="size-4" />
                        Rotate now
                    </button>
                </form>
            </div>
        </section>

        <section class="settings-card mb-6" aria-labelledby="webhook-payload-heading">
            <div class="settings-card-head">
                <span class="settings-card-icon" aria-hidden="true"><x-icon name="globe" class="size-4" /></span>
                <div>
                    <h2 id="webhook-payload-heading" class="settings-card-title">Payload</h2>
                    <p class="settings-card-copy">
                        <code>domain_type</code> accepts 1 / batch / batches / link / links, 2 / campaign / campaigns, and 3 / wp / wp_site / wp_sites.
                        Optional <code>category</code> and <code>group</code> use a slug or name. Omitted values go to Default.
                    </p>
                </div>
            </div>
            <div class="settings-card-body">
<pre class="overflow-x-auto rounded-xl border border-[var(--color-rule)] bg-white p-4 text-sm dark:bg-raised">{
  "domain": "example.com",
  "domain_type": 3,
  "api_key": "site-api-key",
  "notes": "optional"
}</pre>
                <p class="profile-field-hint mt-3">A 201 or 200 response means the domain was saved. Connection checking still runs in the queue. If the same hostname already belongs to you, the API key is updated instead of creating a second row.</p>
            </div>
        </section>

        <section class="settings-card" aria-labelledby="webhook-events-heading">
            <div class="settings-card-head">
                <span class="settings-card-icon" aria-hidden="true"><x-icon name="queue" class="size-4" /></span>
                <div>
                    <h2 id="webhook-events-heading" class="settings-card-title">Recent webhook events</h2>
                    <p class="settings-card-copy">API keys and webhook secrets are never stored in this log.</p>
                </div>
            </div>
            <div class="settings-card-body overflow-x-auto">
                @if ($events->isEmpty())
                    <p class="text-sm text-ink-soft">No webhook events yet.</p>
                @else
                    <table class="webhook-events-table">
                        <thead>
                            <tr>
                                <th>When</th>
                                <th>Action</th>
                                <th>Host</th>
                                <th>Type</th>
                                <th>Status</th>
                                <th>Message</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($events as $event)
                                <tr>
                                    <td>{{ $event->created_at?->timezone(config('app.timezone'))->format('M j, H:i') }}</td>
                                    <td>{{ $event->action }}</td>
                                    <td>{{ $event->hostname ?: '—' }}</td>
                                    <td>{{ $event->domain_type ?: '—' }}</td>
                                    <td>{{ $event->http_status }}</td>
                                    <td>{{ $event->message }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        </section>
    </div>
@endsection

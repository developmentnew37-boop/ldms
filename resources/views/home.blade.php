<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="home-document">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="Organize your domains, build link batches, and manage distribution from one DiamondLinks workspace.">
        <title>DiamondLinks &mdash; Link distribution, organized</title>
        <link rel="icon" href="{{ asset('favicon.ico') }}" type="image/x-icon">
        @fonts
        @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
            @vite(['resources/css/app.css', 'resources/js/app.js'])
        @endif
    </head>
    <body class="home-page min-h-screen font-sans antialiased" x-data="homeMotion">
        <a class="home-skip" href="#main-content">Skip to content</a>
        <div class="home-wrap">
            <header class="home-header">
                <a class="home-brand" href="{{ route('home') }}" aria-label="DiamondLinks home">
                    <span class="home-brand-mark"><img src="{{ asset('enhanced-favicon.webp') }}" alt="" width="36" height="36"></span>
                    <span>Diamond<span class="home-brand-accent">Links</span><small>Distribution workspace</small></span>
                </a>
                <nav class="home-nav" aria-label="Main navigation">
                    <a href="#how-it-works">How it works</a>
                    <a href="#batch-planner">Try the planner</a>
                </nav>
                <a class="home-button home-button-small" href="{{ route('admin.dashboard') }}">Open dashboard <x-icon name="arrow-up-right" class="home-action-icon" /></a>
            </header>

            <main id="main-content" tabindex="-1">
                <section class="home-hero" aria-labelledby="home-heading">
                    <div class="home-hero-copy">
                        <p class="home-eyebrow"><span aria-hidden="true"></span> LINK DISTRIBUTION MANAGEMENT SYSTEM</p>
                        <h1 id="home-heading">One workspace.<br>Every link.<br><em>Every domain.</em></h1>
                        <p class="home-intro">Organize your domains, build a batch, and keep every delivery in view. A clearer way to manage distribution from start to finish.</p>
                        <div class="home-hero-actions">
                            <a class="home-button" href="{{ route('admin.dashboard') }}">Go to your workspace <x-icon name="arrow-up-right" class="home-action-icon" /></a>
                            <a class="home-text-link" href="#how-it-works">See how it works <x-icon name="arrow-down" class="home-action-icon" /></a>
                        </div>
                        <p class="home-hero-note"><x-icon name="check" class="size-4" /> Your domains. Your batches. One place.</p>
                    </div>

                    <div class="home-preview" id="batch-planner" x-data="homePlanner">
                        <div class="home-preview-heading">
                            <span class="home-preview-icon"><x-icon name="distribution" class="size-5" /></span>
                            <div><p>Distribution planner</p><span>See your next batch take shape</span></div>
                            <span class="home-example-badge">Example</span>
                        </div>
                        <div class="home-preview-body">
                            <div class="home-planner-title"><h2>One batch. Every domain.</h2><p>Adjust the sample to see how delivery is divided.</p></div>
                            <fieldset class="home-planner-controls" disabled :disabled="false">
                                <legend class="sr-only">Example batch settings</legend>
                                <div class="home-slider-field">
                                    <label for="planner-links">Links per domain <output for="planner-links" x-text="links">50</output></label>
                                    <input id="planner-links" type="range" min="10" max="200" step="10" value="50" x-model.number="links" :style="{ '--range-progress': ((links - 10) / 190 * 100) + '%' }">
                                    <div class="home-range-labels" aria-hidden="true"><span>10 links</span><span>200 links</span></div>
                                </div>
                                <div class="home-planner-row">
                                    <label for="planner-domains">Selected domains
                                        <select id="planner-domains" x-model.number="domains">
                                            @foreach ([1, 3, 5, 10, 20] as $count)
                                                <option value="{{ $count }}" @selected($count === 3)>{{ $count }} {{ $count === 1 ? 'domain' : 'domains' }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label for="planner-chunk">Links per request
                                        <select id="planner-chunk" x-model.number="chunkSize">
                                            @foreach ([5, 10, 25, 50] as $size)
                                                <option value="{{ $size }}" @selected($size === 10)>{{ $size }} links</option>
                                            @endforeach
                                        </select>
                                    </label>
                                </div>
                            </fieldset>
                            <div class="home-delivery-path" aria-hidden="true">
                                <span><x-icon name="queue" class="size-5" /> One batch</span>
                                <span class="home-path-line"><span class="home-path-packet" x-ref="packet"></span></span>
                                <span class="home-path-destination"><x-icon name="globe" class="size-5" /> <span x-text="domains + (domains === 1 ? ' domain' : ' domains')">3 domains</span></span>
                            </div>
                            <div class="home-planner-result" x-ref="result" aria-live="polite" aria-atomic="true">
                                <div><strong x-text="totalRequests">15</strong><span>total requests</span></div>
                                <p><strong x-text="requestsPerDomain">5</strong> requests per domain<br><span>Each domain receives all <span x-text="links">50</span> links.</span></p>
                            </div>
                            <p class="home-example-note"><x-icon name="circle-alert" class="size-3.5 shrink-0" /> Interactive example only. No links are sent.</p>
                            <button type="button" class="home-planner-reset" @click="reset()" :disabled="isDefault" disabled><x-icon name="refresh" class="size-3.5" /> Reset example</button>
                            <noscript><p class="home-example-note">Enable JavaScript to adjust this example.</p></noscript>
                        </div>
                        <div class="home-preview-footer"><span class="home-status-dot" aria-hidden="true"></span> Set it up once. Let the queue do the rest.</div>
                    </div>
                </section>

                <section class="home-benefits" aria-label="Workspace capabilities">
                    <article data-home-reveal><span class="home-benefit-icon"><x-icon name="globe" class="size-5" /></span><div><h2>A home for every domain</h2><p>Add sites individually or import a spreadsheet.</p></div></article>
                    <article data-home-reveal><span class="home-benefit-icon"><x-icon name="folder" class="size-5" /></span><div><h2>Organized from the start</h2><p>Keep sites together with categories and groups.</p></div></article>
                    <article data-home-reveal><span class="home-benefit-icon"><x-icon name="distribution" class="size-5" /></span><div><h2>Built for batch delivery</h2><p>Send in manageable chunks, in the background.</p></div></article>
                </section>

                <section class="home-workflow" id="how-it-works" aria-labelledby="workflow-heading">
                    <div class="home-workflow-intro" data-home-reveal>
                        <p class="home-eyebrow">A SIMPLE WORKFLOW</p>
                        <h2 id="workflow-heading">From setup<br>to sent.</h2>
                        <p>Four steps to a more organized distribution process. Start with your domains; let the workspace handle the flow.</p>
                        <a class="home-text-link" href="{{ route('admin.dashboard') }}">Open your dashboard <x-icon name="arrow-up-right" class="home-action-icon" /></a>
                    </div>
                    <div class="home-steps" data-home-reveal>
                        <details class="home-workflow-step" name="workflow" open>
                            <summary><span class="home-step-number">01</span><h3>Add the domain</h3><x-icon name="plus" class="size-5" /></summary>
                            <div class="home-step-description"><p>Add the site name, API URL, and key, or bring them in with a spreadsheet. Each domain name and API URL must be unique.</p><span class="home-step-tag"><x-icon name="upload" class="size-3.5" /> Spreadsheet import available</span></div>
                        </details>
                        <details class="home-workflow-step" name="workflow">
                            <summary><span class="home-step-number">02</span><h3>Organize your sites</h3><x-icon name="plus" class="size-5" /></summary>
                            <div class="home-step-description"><p>Give every domain a category and a group. Keep related sites together and update their assignments as your workspace grows.</p></div>
                        </details>
                        <details class="home-workflow-step" name="workflow">
                            <summary><span class="home-step-number">03</span><h3>Build the batch</h3><x-icon name="plus" class="size-5" /></summary>
                            <div class="home-step-description"><p>Choose your domains, add matching keyword and link pairs, and set the number of links per request. Every URL must be valid and unique within the batch.</p><p>Fifty links at a chunk of ten means five requests for each domain.</p></div>
                        </details>
                        <details class="home-workflow-step" name="workflow">
                            <summary><span class="home-step-number">04</span><h3>Follow the delivery</h3><x-icon name="plus" class="size-5" /></summary>
                            <div class="home-step-description"><p>Saving the batch queues the work. Each selected domain receives the full link list in chunks, while processing continues in the background. Check your dashboard to follow progress.</p></div>
                        </details>
                    </div>
                </section>
            </main>

            <footer class="home-footer"><p>&copy; {{ now()->year }} DiamondLinks</p><span>Link distribution, organized.</span><a href="{{ route('admin.dashboard') }}">Open dashboard <x-icon name="arrow-up-right" class="home-action-icon" /></a></footer>
        </div>
    </body>
</html>

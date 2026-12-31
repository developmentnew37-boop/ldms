@props([
    'label',
    'icon',
    'metric' => null,
    'description' => 'No records yet',
])

<section {{ $attributes->merge(['class' => 'rounded-lg border border-neutral-200 dark:border-edge bg-white dark:bg-surface p-5']) }}>
    @if ($metric)
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-sm font-medium text-neutral-600 dark:text-muted">{{ $label }}</h2>
            <span class="overview-metric-icon" data-metric="{{ $metric }}">
                <x-icon :name="$icon" class="size-4" />
            </span>
        </div>
        <p class="mt-3 text-[2rem] leading-none font-semibold tracking-[-0.04em] text-ink tabular-nums" x-text="metric('{{ $metric }}').value">—</p>
        <p class="mt-2 text-xs text-neutral-500 dark:text-muted">{{ $description }}</p>
        <div class="mt-5 flex flex-wrap items-center gap-2 border-t border-neutral-100 dark:border-edge pt-3.5 text-[11px]">
            <span class="rounded-md px-1.5 py-0.5 font-medium tabular-nums"
                :class="metric('{{ $metric }}').direction === 0 ? 'bg-neutral-100 dark:bg-raised text-neutral-600 dark:text-muted' : (metric('{{ $metric }}').direction {{ $metric === 'failed' ? '<' : '>' }} 0 ? 'bg-teal-50 dark:bg-success-soft text-teal-800 dark:text-success' : 'bg-red-50 dark:bg-danger-soft text-red-700 dark:text-danger')"
                x-text="metric('{{ $metric }}').text">—</span>
            <span class="text-neutral-500 dark:text-muted" x-text="'vs. previous ' + days + ' days'">vs. previous 30 days</span>
        </div>
    @else
    <span class="inline-flex size-10 items-center justify-center rounded-lg bg-neutral-100 dark:bg-raised text-neutral-950 dark:text-content">
        <x-icon :name="$icon" class="size-5" />
    </span>
    <h2 class="mt-4 text-sm text-neutral-500 dark:text-muted">{{ $label }}</h2>
    <p class="mt-1 text-3xl font-semibold tracking-tight text-neutral-950 dark:text-content">—</p>
    <p class="mt-2 text-sm text-neutral-500 dark:text-muted">No records yet</p>
    @endif
</section>

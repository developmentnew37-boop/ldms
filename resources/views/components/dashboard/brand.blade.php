<x-dashboard.tooltip label="DiamondLinks · Dashboard" class="brand-tip min-w-0 flex-1">
    <a href="{{ route('admin.dashboard') }}" class="brand-button" aria-label="DiamondLinks dashboard" @click="$store.shell.closeMobile(false)">
        <span class="sidebar-brand-mark">
            <img src="{{ asset('enhanced-favicon.webp') }}" alt="" width="36" height="36" class="size-9 object-contain">
        </span>
        <span class="brand-copy">
            <span class="sidebar-wordmark">Diamond<span>Links</span></span>
            <span class="sidebar-brand-caption">Distribution workspace</span>
        </span>
    </a>
</x-dashboard.tooltip>

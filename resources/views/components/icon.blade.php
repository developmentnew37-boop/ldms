@props(['name'])

@php
    $icons = [
        'dashboard' => 'lucide-layout-grid-circles',
        'link' => 'lucide-graph-star',
        'distribution' => 'lucide-arrow-right-left',
        'reports' => 'lucide-file-chart-column',
        'panel' => 'lucide-table-2',
        'settings' => 'lucide-settings',
        'chevron' => 'lucide-chevron-down',
        'menu' => 'lucide-menu',
        'panel-left-close' => 'lucide-panel-left-close',
        'search' => 'lucide-search',
        'bell' => 'lucide-bell',
        'user' => 'lucide-circle-user',
        'users' => 'lucide-users',
        'megaphone' => 'lucide-megaphone',
        'queue' => 'lucide-list',
        'rules' => 'lucide-sliders-horizontal',
        'eye' => 'lucide-eye',
        'eye-off' => 'lucide-eye-off',
        'check' => 'lucide-check',
        'circle-alert' => 'lucide-circle-alert',
        'triangle-alert' => 'lucide-triangle-alert',
        'x' => 'lucide-x',
        'tags' => 'lucide-tags',
        'trash' => 'lucide-trash',
        'pencil' => 'lucide-pencil',
        'plus' => 'lucide-plus',
        'copy' => 'lucide-copy',
        'lock' => 'lucide-lock',
        'mail' => 'lucide-mail',
        'shield' => 'lucide-shield-check',
        'chevron-right' => 'lucide-chevron-right',
        'sort' => 'lucide-arrow-up-down',
        'folder' => 'lucide-group',
        'globe' => 'lucide-globe-lock',
        'refresh' => 'lucide-refresh-cw',
        'pause' => 'lucide-pause',
        'play' => 'lucide-play',
        'upload' => 'lucide-upload',
        'download' => 'lucide-download',
        'sun' => 'lucide-sun',
        'moon' => 'lucide-moon',
        'monitor' => 'lucide-monitor',
        'arrow-up-right' => 'lucide-arrow-up-right',
        'arrow-down' => 'lucide-arrow-down',
    ];

    if (! isset($icons[$name])) {
        throw new InvalidArgumentException("Unknown icon [{$name}].");
    }
@endphp

<x-dynamic-component
    :component="$icons[$name]"
    {{ $attributes->merge(['stroke-width' => '2', 'aria-hidden' => 'true']) }}
/>

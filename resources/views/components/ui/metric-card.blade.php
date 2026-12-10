@props([
    'label',
    'value',
    'icon',
    'href' => null,
    'tone' => 'primary',
    'meta' => null,
    'valueId' => null,
    'valueMetric' => null,
    'metaMetric' => null,
    'flat' => false,
    'active' => false,
    'valueClass' => 'tw:text-ui-2xl',
])

@php
    $tones = [
        'primary' => ['tw:text-primary', 'tw:text-primary'],
        'info' => ['tw:text-primary', 'tw:text-primary'],
        'success' => ['tw:text-success', 'tw:text-success'],
        'warning' => ['tw:text-warning-container-foreground', 'tw:text-warning-container-foreground'],
        'error' => ['tw:text-error', 'tw:text-error'],
        'neutral' => ['tw:text-on-surface-variant', 'tw:text-on-surface'],
    ];
    [$iconClasses, $valueClasses] = $tones[$tone] ?? $tones['primary'];
    $tag = $href ? 'a' : 'div';
    // Flush surface: metrics are flat cells; the active state is an inset underline plus aria-current,
    // so it is not carried by colour alone.
    $isFlushMetric = \App\Support\Ui\Surface::flush();
@endphp

<{{ $tag }}
    @if($href) href="{{ $href }}" @endif
    @if($isFlushMetric && $active) aria-current="true" @endif
    {{ $attributes->class($isFlushMetric ? [
        'ui-metric-card ui-metric-card--flush ui-motion ui-focus-ring tw:flex tw:h-full tw:items-start tw:justify-between tw:gap-4 tw:bg-surface tw:text-on-surface tw:no-underline',
        'is-active' => $active,
        'tw:hover:bg-surface-low' => (bool) $href,
    ] : [
        'ui-metric-card ui-motion ui-focus-ring tw:flex tw:h-full tw:items-start tw:justify-between tw:gap-4 tw:bg-surface tw:text-on-surface tw:no-underline',
        'tw:rounded-ui-md tw:border tw:shadow-ui-surface' => !$flat,
        'tw:border-outline' => !$flat && !$active,
        'tw:border-primary tw:ring-2 tw:ring-primary' => !$flat && $active,
        'tw:hover:border-primary' => $href && !$flat && !$active,
        'tw:hover:bg-surface-low' => $href && $flat,
    ]) }}
>
    <span class="tw:min-w-0">
        <span class="tw:block tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-on-surface-variant">{{ $label }}</span>
        <span @if($valueId) id="{{ $valueId }}" @endif @if($valueMetric) data-metric="{{ $valueMetric }}" @endif class="ui-tabular-nums tw:mt-1 tw:block {{ $valueClass }} tw:font-semibold {{ $valueClasses }}">{{ $value }}</span>
        @if($meta)<span @if($metaMetric) data-metric="{{ $metaMetric }}" @endif class="tw:mt-1 tw:block tw:text-ui-xs tw:text-on-surface-variant">{{ $meta }}</span>@endif
    </span>
    <span class="tw:inline-flex tw:shrink-0 tw:items-center tw:gap-1 {{ $iconClasses }}">
        <x-ui.icon :name="$icon" size="lg" />
        @if($href)<x-ui.icon name="arrow-up-right" size="sm" />@endif
    </span>
</{{ $tag }}>

@props([
    'title' => null,
    'description' => null,
    'variant' => 'default',
    'padding' => 'md',
])

@php
    $variants = [
        'default' => 'tw:border-outline tw:bg-surface tw:shadow-ui-surface',
        'flat' => 'tw:border-outline tw:bg-surface tw:shadow-none',
        'tonal' => 'tw:border-outline tw:bg-surface-container tw:shadow-none',
        'elevated' => 'tw:border-outline tw:bg-surface tw:shadow-ui-2',
    ];
    $paddings = ['none' => 'ui-card__body--none', 'sm' => 'ui-card__body--sm', 'md' => 'ui-card__body--md'];
    // Flush surface: a flat LN group box (heading band + body, no radius or shadow). `inset` keeps a
    // thin bordered box for grouping that is meaningful inside another section.
    $isFlushCard = \App\Support\Ui\Surface::flush();
    $rootClass = $isFlushCard
        ? ['ui-card ui-surface--flush tw:min-w-0 tw:text-on-surface', $variant === 'inset' ? 'ui-surface--inset' : 'ui-flush-edge', $variant === 'tonal' ? 'tw:bg-surface-container' : 'tw:bg-surface']
        : ['ui-card tw:min-w-0 tw:rounded-ui-md tw:border tw:text-on-surface', $variants[$variant] ?? $variants['default']];
@endphp

<section {{ $attributes->class($rootClass) }}>
    @if($title || $description || isset($header) || isset($actions))
        <header class="ui-card__header{{ $isFlushCard ? ' ui-surface__band' : '' }} tw:flex tw:flex-col tw:gap-2.5 tw:border-b tw:border-outline-variant tw:shell:flex-row tw:shell:items-center tw:shell:justify-between">
            <div class="tw:min-w-0">
                @isset($header)
                    {{ $header }}
                @else
                    @if($title)<h2 class="tw:m-0 tw:text-base tw:font-bold tw:text-on-surface">{{ $title }}</h2>@endif
                    @if($description)<p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">{{ $description }}</p>@endif
                @endisset
            </div>
            @isset($actions)<div class="tw:flex tw:shrink-0 tw:flex-wrap tw:items-center tw:gap-2">{{ $actions }}</div>@endisset
        </header>
    @endif
    <div class="ui-card__body {{ $paddings[$padding] ?? $paddings['md'] }}">{{ $slot }}</div>
    @isset($footer)<footer class="ui-card__footer tw:border-t tw:border-outline-variant tw:bg-surface-low">{{ $footer }}</footer>@endisset
</section>

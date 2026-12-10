@props([
    'title' => null,
    'description' => null,
])

@php
    // Flush surface: a flat LN group box; the body becomes an inline-size container for field grids.
    $isFlushSection = \App\Support\Ui\Surface::flush();
@endphp

<section {{ $attributes->class([$isFlushSection
    ? 'ui-form-section ui-surface--flush ui-flush-edge tw:flex tw:flex-col tw:bg-surface'
    : 'ui-form-section tw:flex tw:flex-col tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface']) }}>
    @if($title || $description || isset($actions))
        <header class="{{ $isFlushSection
            ? 'ui-form-section__header ui-surface__band tw:flex tw:flex-col tw:gap-1 tw:border-b tw:border-outline-variant tw:shell:flex-row tw:shell:items-end tw:shell:justify-between'
            : 'ui-form-section__header tw:flex tw:flex-col tw:gap-1 tw:rounded-t-ui-md tw:border-b tw:border-outline-variant tw:shell:flex-row tw:shell:items-end tw:shell:justify-between' }}">
            <div class="tw:min-w-0">
                @if($title)
                    <h2 class="ui-form-section__title tw:m-0 tw:font-bold tw:uppercase tw:tracking-wider tw:text-on-surface">{{ $title }}</h2>
                @endif
                @if($description)
                    <p class="ui-form-section__description tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">{{ $description }}</p>
                @endif
            </div>
            @isset($actions)
                <div class="tw:flex tw:shrink-0 tw:flex-wrap tw:items-center tw:gap-2">{{ $actions }}</div>
            @endisset
        </header>
    @endif
    <div class="ui-form-section__body tw:grid">
        {{ $slot }}
    </div>
</section>

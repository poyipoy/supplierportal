@props([
    'id' => 'mmt-workspace',
    'satelliteId' => null,
    'masterLabel' => '',
    'satelliteTitle' => '',
    'satelliteEmptyTitle' => '',
    'satelliteEmpty' => '',
    'masterFrameless' => false,
    'resizable' => false,
    'initialSplitRatio' => 55,
    'initialOrientation' => 'vertical',
])

@php
    $resolvedSatelliteId = $satelliteId ?: $id.'-satellite';
    $resolvedEmptyTitle = $satelliteEmptyTitle !== '' ? $satelliteEmptyTitle : ($satelliteTitle !== '' ? $satelliteTitle : __('common.states.empty'));
    $resolvedRatio = max(20, min(80, (int) $initialSplitRatio));
    $resolvedOrientation = strtolower((string) $initialOrientation) === 'horizontal' ? 'horizontal' : 'vertical';
    // SSR always renders stacked vertical split first; splitter.js switches both data-mmt-orientation
    // and separator aria-orientation together once client viewport width >= 1440px is confirmed.
    $separatorOrientation = 'horizontal';
    $masterPaneId = $id.'-master-pane';
    $satellitePaneId = $id.'-satellite-pane';
    // Flush surface: master and satellite are flat panes of one session, split by a divider
    // (or the splitter), with the satellite title on a band. The card branch is unchanged.
    $isFlushMmt = \App\Support\Ui\Surface::flush();
    $paneClass = $isFlushMmt
        ? 'ui-mmt-pane ui-surface--flush ui-flush-edge tw:bg-surface tw:overflow-hidden tw:min-w-0'
        : 'ui-card tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:overflow-hidden tw:min-w-0';
@endphp

<div
    id="{{ $id }}"
    {{ $attributes->class(['ui-mmt-workspace tw:grid', $resizable ? 'ui-mmt-workspace--resizable' : ($isFlushMmt ? '' : 'tw:gap-4'), 'ui-mmt-workspace--flush ui-flush-edge' => $isFlushMmt]) }}
    data-mmt-workspace
    data-mmt-satellite-target="#{{ $resolvedSatelliteId }}"
    @if ($resizable)
        data-mmt-resizable="true"
        data-mmt-initial-ratio="{{ $resolvedRatio }}"
        data-mmt-initial-orientation="{{ $resolvedOrientation }}"
        data-mmt-orientation="vertical"
    @endif
>
    <section
        id="{{ $masterPaneId }}"
        class="{{ $masterFrameless ? ($isFlushMmt ? 'ui-mmt-pane ui-flush-edge tw:min-w-0' : 'tw:min-w-0') : $paneClass }}"
        data-mmt-master-pane
        @if ($masterLabel !== '') aria-label="{{ $masterLabel }}" @endif
    >
        @isset($masterToolbar)
            <div class="tw:border-b tw:border-outline-variant tw:px-4 tw:py-2.5">
                {{ $masterToolbar }}
            </div>
        @endisset

        <div data-mmt-master-content>
            {{ $header ?? $slot }}
        </div>
    </section>

    @if ($resizable)
        <x-ui.splitter
            :orientation="$separatorOrientation"
            :controls="$masterPaneId.' '.$satellitePaneId"
            :label="__('table.splitter.resize_label')"
            :min="20"
            :max="80"
            :value="$resolvedRatio"
            :valuetext="__('table.splitter.ratio_value', ['ratio' => $resolvedRatio])"
            class="ui-mmt-splitter"
            data-mmt-splitter
        />
    @endif

    <section
        id="{{ $satellitePaneId }}"
        class="{{ $paneClass }}"
        data-mmt-satellite-pane-wrapper
        @if ($satelliteTitle !== '') aria-label="{{ $satelliteTitle }}" @endif
    >
        @if ($satelliteTitle !== '' || isset($satelliteHeader) || $resizable)
            <header @class(['tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-b tw:border-outline-variant tw:px-4 tw:py-2.5', 'ui-surface__band' => $isFlushMmt])>
                <div class="tw:flex tw:min-w-0 tw:items-center tw:gap-2">
                    <x-ui.icon name="layers" size="xs" class="tw:shrink-0 tw:text-primary" aria-hidden="true" />
                    @if ($satelliteTitle !== '')
                        <h2 class="tw:m-0 tw:truncate tw:text-ui-base tw:font-semibold tw:text-on-surface">{{ $satelliteTitle }}</h2>
                    @endif
                    <span
                        class="tw:hidden tw:inline-flex tw:items-center tw:rounded-ui-full tw:border tw:border-outline-variant tw:bg-surface-low tw:px-2.5 tw:py-0.5 tw:text-ui-xs tw:font-semibold tw:text-primary ui-tabular-nums"
                        data-mmt-active-ref
                        hidden
                    ></span>
                </div>
                <div class="tw:flex tw:items-center tw:gap-2">
                    @isset($satelliteHeader)
                        {{ $satelliteHeader }}
                    @endisset
                    @if ($resizable)
                        <button
                            type="button"
                            class="ui-button ui-motion ui-focus-ring ui-mmt-orientation-toggle tw:hidden tw:inline-flex tw:min-h-[28px] tw:items-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container"
                            data-mmt-orientation-toggle
                            aria-pressed="false"
                            aria-label="{{ __('table.splitter.toggle_horizontal') }}"
                            title="{{ __('table.splitter.toggle_horizontal') }}"
                            hidden
                        >
                            <x-ui.icon name="columns-2" size="xs" aria-hidden="true" />
                            <span data-mmt-orientation-label>{{ __('table.splitter.toggle_horizontal') }}</span>
                        </button>
                    @endif
                </div>
            </header>
        @else
            <div class="tw:flex tw:items-center tw:gap-2 tw:border-b tw:border-outline-variant tw:px-4 tw:py-2" data-mmt-ref-bar hidden>
                <x-ui.icon name="layers" size="xs" class="tw:shrink-0 tw:text-primary" aria-hidden="true" />
                <span
                    class="tw:hidden tw:inline-flex tw:items-center tw:rounded-ui-full tw:border tw:border-outline-variant tw:bg-surface-low tw:px-2.5 tw:py-0.5 tw:text-ui-xs tw:font-semibold tw:text-primary ui-tabular-nums"
                    data-mmt-active-ref
                    hidden
                ></span>
            </div>
        @endif

        <div
            id="{{ $resolvedSatelliteId }}"
            class="tw:p-4"
            data-server-tabs-container
            data-mmt-satellite
            aria-live="polite"
        >
            <div data-server-tabs-nav class="tw:mb-3 tw:empty:hidden">{{ $satelliteNav ?? '' }}</div>

            <div data-server-tabs-content>
                @isset($satellite)
                    {{ $satellite }}
                @elseif ($satelliteEmpty !== '')
                    <x-ui.empty-state
                        icon="mouse-pointer-click"
                        :title="$resolvedEmptyTitle"
                        :description="$satelliteEmpty"
                        class="tw:py-6"
                    />
                @endisset
            </div>
        </div>
    </section>

    @if ($resizable)
        <div
            class="tw:sr-only"
            role="status"
            aria-live="polite"
            aria-atomic="true"
            data-mmt-splitter-live
        ></div>
    @endif
</div>

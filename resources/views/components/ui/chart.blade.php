{{--
    Accessible Chart.js frame (docs/audits/CHART-A11Y-BASELINE-20261102.md).
    The canvas stays role="img" with a short name; the figcaption carries a text summary
    (written here, or computed by chart-theme.js from the chart data when `summary` is empty)
    plus the keyboard hint. Pass a `table` slot for the data-table alternative.
    `plot-class` must be a literal Tailwind height (e.g. "tw:h-64") that includes the x-axis band.
    Optional Artificial Analysis 1:1 analytical frame props (`title`, `direction`, `formulaVersion`,
    `analyticsEndpoint`, `analyticsKind`) remain strictly opt-in so existing callers stay unchanged.
--}}
@props([
    'id',
    'label',
    'fallback' => null,
    'plotClass' => 'tw:h-64',
    'summary' => null,
    'autoSummary' => true,
    'summarySrOnly' => false,
    'hint' => true,
    'describedby' => null,
    'tableLabel' => null,
    'scrollable' => false,
    'title' => null,
    'subtitle' => null,
    'direction' => null,
    'formulaVersion' => null,
    'scopeLabel' => null,
    'methodology' => null,
    'analyticsEndpoint' => null,
    'analyticsKind' => null,
    'deferred' => false,
    'exportFilename' => null,
    'showToolbar' => false,
    'emptyMessage' => null,
    'noCanvas' => false,
    'showCsvExport' => false,
])

@php
    $summaryMode = filled($summary) ? 'server' : ($autoSummary ? 'auto' : null);
    $describedBy = trim(implode(' ', array_filter([
        $describedby,
        $summaryMode ? $id.'-summary' : null,
        $hint ? $id.'-hint' : null,
    ])));
    $isAnalytical = filled($title) || filled($analyticsKind) || $showToolbar;
    $directionText = match ($direction) {
        'higher' => __('charts.direction.higher'),
        'lower' => __('charts.direction.lower'),
        default => is_string($direction) && $direction !== '' ? $direction : null,
    };
    $methodologyId = $id.'-methodology';
@endphp

<figure
    {{ $attributes->class([
        'ui-chart tw:m-0 tw:min-w-0',
        'ui-chart-aa' => $isAnalytical,
        'ui-chart-aa--deferred' => $isAnalytical && $deferred,
    ]) }}
    data-adasi-chart
    @if($isAnalytical)
        data-adasi-analytics-chart
        data-chart-title="{{ $title ?? $label }}"
        @if($subtitle) data-chart-subtitle="{{ $subtitle }}" @endif
        @if($directionText) data-chart-direction-label="{{ $directionText }}" @endif
        @if($formulaVersion) data-chart-formula-version="{{ $formulaVersion }}" @endif
        @if($analyticsEndpoint) data-analytics-endpoint="{{ $analyticsEndpoint }}" @endif
        @if($analyticsKind) data-analytics-kind="{{ $analyticsKind }}" @endif
        @if($noCanvas) data-analytics-no-canvas="true" @endif
        @if($deferred) data-adasi-chart-deferred="true" @endif
        @if($exportFilename) data-export-filename="{{ $exportFilename }}" @endif
        data-error-fallback="{{ __('charts.load_failed') }}"
    @endif
>
    @if($isAnalytical)
        <div class="ui-chart-aa__header">
            <div class="ui-chart-aa__heading-group">
                <div class="ui-chart-aa__title-row">
                    @if($title)
                        <h3 class="ui-chart-aa__title">{{ $title }}</h3>
                    @endif
                    @if($directionText)
                        <span class="ui-chart-aa__direction">{{ $directionText }}</span>
                    @endif
                </div>
                @if($subtitle || $formulaVersion)
                    <p class="ui-chart-aa__subtitle">
                        {{ implode(' · ', array_filter([$subtitle, $formulaVersion])) }}
                    </p>
                @endif
            </div>

            <div class="ui-chart-aa__controls">
                <div
                    role="toolbar"
                    focusgroup="toolbar wrap"
                    aria-label="{{ __('charts.toolbar.label', ['title' => $title ?? $label]) }}"
                    aria-controls="{{ $id }}"
                    class="ui-chart-aa__toolbar"
                >
                    @isset($toolbar)
                        <div role="group" aria-label="{{ __('charts.toolbar.view_options') }}" class="ui-chart-aa__tool-group">
                            {{ $toolbar }}
                        </div>
                        <span role="separator" aria-orientation="vertical" class="ui-chart-aa__tool-sep"></span>
                    @endisset

                    <div role="group" aria-label="{{ __('charts.toolbar.actions') }}" class="ui-chart-aa__tool-group">
                        @if($methodology)
                            <button
                                type="button"
                                class="ui-chart-aa__tool-btn"
                                interestfor="{{ $methodologyId }}"
                                popovertarget="{{ $methodologyId }}"
                                popovertargetaction="toggle"
                                aria-expanded="false"
                                aria-label="{{ __('charts.toolbar.methodology') }}"
                                title="{{ __('charts.toolbar.methodology') }}"
                            >
                                <x-ui.icon name="info" size="xs" aria-hidden="true" />
                            </button>
                            <div id="{{ $methodologyId }}" popover="hint" role="tooltip" class="ui-chart-aa__popover">
                                {{ $methodology }}
                            </div>
                        @endif

                        <button
                            type="button"
                            class="ui-chart-aa__tool-btn"
                            data-chart-action="copy-link"
                            data-feedback-ok="{{ __('charts.toolbar.link_copied') }}"
                            data-feedback-fail="{{ __('charts.toolbar.copy_failed') }}"
                            aria-label="{{ __('charts.toolbar.copy_link') }}"
                            title="{{ __('charts.toolbar.copy_link') }}"
                        >
                            <x-ui.icon name="link" size="xs" aria-hidden="true" />
                        </button>

                        @if(! $noCanvas)
                            <button
                                type="button"
                                class="ui-chart-aa__tool-btn"
                                data-chart-action="export-png"
                                data-feedback-ok="{{ __('charts.toolbar.png_exported') }}"
                                data-feedback-fail="{{ __('charts.toolbar.export_failed') }}"
                                aria-label="{{ __('charts.toolbar.export_png') }}"
                                title="{{ __('charts.toolbar.export_png') }}"
                            >
                                <x-ui.icon name="image-down" size="xs" aria-hidden="true" />
                            </button>
                        @endif

                        @if($showCsvExport)
                            <button
                                type="button"
                                class="ui-chart-aa__tool-btn"
                                data-chart-action="export-csv"
                                data-feedback-ok="{{ __('charts.toolbar.csv_exported') }}"
                                data-feedback-fail="{{ __('charts.toolbar.export_failed') }}"
                                aria-label="{{ __('charts.toolbar.export_csv') }}"
                                title="{{ __('charts.toolbar.export_csv') }}"
                            >
                                <x-ui.icon name="download" size="xs" aria-hidden="true" />
                            </button>
                        @endif

                        @isset($table)
                            <button
                                type="button"
                                class="ui-chart-aa__tool-btn"
                                data-chart-action="toggle-table"
                                aria-pressed="false"
                                aria-label="{{ $tableLabel ?? __('charts.view_table') }}"
                                title="{{ $tableLabel ?? __('charts.view_table') }}"
                            >
                                <x-ui.icon name="table" size="xs" aria-hidden="true" />
                            </button>
                        @endisset
                    </div>
                </div>

                @if($scopeLabel || isset($scope))
                    <div class="ui-chart-aa__scope" data-adasi-chart-scope>
                        {{ $scope ?? $scopeLabel }}
                    </div>
                @endif
            </div>
        </div>

        @isset($filters)
            <div class="ui-chart-aa__filter-strip">{{ $filters }}</div>
        @endisset

        @isset($legend)
            <div class="ui-chart-aa__legend-strip" data-adasi-chart-legend>{{ $legend }}</div>
        @else
            <div class="ui-chart-aa__legend-strip" data-adasi-chart-legend hidden></div>
        @endisset

        <div class="ui-chart-aa__progress" data-adasi-chart-progress hidden>
            <progress class="ui-progress tw:h-1.5 tw:w-28" aria-label="{{ __('charts.states.loading') }}"></progress>
            <span>{{ __('charts.states.loading') }}</span>
        </div>

        <div class="ui-chart-aa__state ui-chart-aa__state--error" role="alert" data-adasi-chart-error hidden>
            <span data-adasi-chart-error-text>{{ __('charts.load_failed') }}</span>
            <button type="button" class="ui-chart-aa__tool-btn" data-adasi-chart-retry>{{ __('charts.states.retry') }}</button>
        </div>

        <div class="ui-chart-aa__state" data-adasi-chart-empty hidden>
            <span>{{ $emptyMessage ?? __('charts.states.empty') }}</span>
        </div>
    @endif

    @if($noCanvas)
        <div id="{{ $id }}" data-adasi-chart-custom>
            {{ $slot }}
        </div>
        <span class="tw:sr-only" aria-live="polite" data-adasi-chart-live></span>
    @else
        @if($scrollable)<div class="tw:w-full tw:overflow-x-auto tw:pb-1" data-adasi-chart-scroll>@endif
        <div class="tw:relative tw:w-full {{ $plotClass }}" data-adasi-chart-plot>
            <canvas id="{{ $id }}" role="img" tabindex="0" aria-label="{{ $label }}"@if($describedBy !== '') aria-describedby="{{ $describedBy }}"@endif data-adasi-chart-focusable>{{ $fallback ?? $label }}</canvas>
            {{ $overlay ?? '' }}
            <span class="tw:sr-only" aria-live="polite" data-adasi-chart-live></span>
        </div>
        @if($scrollable)</div>@endif
    @endif

    @if($isAnalytical)
        <div class="ui-chart-aa__warnings" data-adasi-chart-warnings hidden></div>
    @endif

    @if($summaryMode || $hint)
        <figcaption class="tw:mt-2 tw:grid tw:gap-0.5 tw:text-ui-xs tw:text-on-surface-variant">
            @if($summaryMode)
                <span id="{{ $id }}-summary" class="{{ $summarySrOnly ? 'tw:sr-only' : 'tw:text-on-surface' }}" data-adasi-chart-summary="{{ $summaryMode }}">{{ $summary }}</span>
            @endif
            @if($hint)
                <span id="{{ $id }}-hint">{{ __('charts.keyboard_hint') }}</span>
            @endif
        </figcaption>
    @endif
    @isset($table)
        <details class="tw:mt-2" data-adasi-chart-table-disclosure>
            <summary class="ui-button ui-motion ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:cursor-pointer tw:list-none tw:items-center tw:justify-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline tw:bg-transparent tw:px-2.5 tw:py-1 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container tw:active:bg-surface-high">
                <x-ui.icon name="table" size="xs" aria-hidden="true" />
                <span>{{ $tableLabel ?? __('charts.view_table') }}</span>
            </summary>
            <div class="tw:mt-2 ui-chart-table-wrap" tabindex="0" role="region" aria-label="{{ $tableLabel ?? __('charts.view_table') }}">{{ $table }}</div>
        </details>
    @endisset
    @once('adasi-chart-i18n')
        <script type="application/json" data-adasi-chart-i18n>@json(__('charts.js'))</script>
    @endonce
</figure>

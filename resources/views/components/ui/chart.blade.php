{{--
    Accessible Chart.js frame (docs/audits/CHART-A11Y-BASELINE-20261102.md).
    The canvas stays role="img" with a short name; the figcaption carries a text summary
    (written here, or computed by chart-theme.js from the chart data when `summary` is empty)
    plus the keyboard hint. A computed summary only restates what the marks and tooltip show, so it
    is for screen readers; the hint appears when the canvas has keyboard focus. Pass a `table` slot for the data-table alternative.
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
    $hasTable = isset($table);
    $directionText = match ($direction) {
        'higher' => __('charts.direction.higher'),
        'lower' => __('charts.direction.lower'),
        default => is_string($direction) && $direction !== '' ? $direction : null,
    };
    $methodologyId = $id.'-methodology';
    $tableDialogId = $id.'-table-dialog';
    $tableDialogTitleId = $tableDialogId.'-title';
    $resolvedTableLabel = $tableLabel ?? __('charts.view_table');
    $resolvedChartTitle = filled($title) ? $title : (filled($label) ? $label : __('charts.table_dialog.default_title'));
    $tableDialogHeading = __('charts.table_dialog.title', ['title' => $resolvedChartTitle]);
    $initialTableScope = isset($scope) ? $scope : ($scopeLabel ?? $subtitle);
@endphp

<figure
    {{ $attributes->class([
        'ui-chart tw:m-0 tw:min-w-0',
        'ui-chart-aa' => $isAnalytical,
        'ui-chart-aa--deferred' => $isAnalytical && $deferred,
    ]) }}
    data-adasi-chart
    @if($isAnalytical || $hasTable)
        data-adasi-analytics-chart
        data-chart-title="{{ $resolvedChartTitle }}"
    @endif
    @if($isAnalytical)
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
                @if($subtitle)
                    <p class="ui-chart-aa__subtitle">{{ $subtitle }}</p>
                @endif
            </div>

            <div class="ui-chart-aa__controls">
                <div
                    role="toolbar"
                    focusgroup="toolbar wrap"
                    aria-label="{{ __('charts.toolbar.label', ['title' => $resolvedChartTitle]) }}"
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
                                class="ui-chart-aa__tool-btn ui-chart-aa__tool-btn--quiet"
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

                        @if($showToolbar && $hasTable)
                            <button
                                type="button"
                                class="ui-chart-aa__tool-btn ui-chart-aa__tool-btn--quiet"
                                data-chart-action="open-table"
                                data-ui-modal-open="#{{ $tableDialogId }}"
                                aria-haspopup="dialog"
                                aria-controls="{{ $tableDialogId }}"
                                aria-label="{{ $resolvedTableLabel }}"
                                title="{{ $resolvedTableLabel }}"
                            >
                                <x-ui.icon name="table" size="xs" aria-hidden="true" />
                            </button>
                        @endif

                        {{-- Occasional actions share one menu so a page with six charts does not repeat thirty icon buttons. --}}
                        <x-ui.grid-command-menu
                            :id="$id.'-more'"
                            :label="__('charts.toolbar.more')"
                            icon="ellipsis"
                            :icon-only="true"
                            align="end"
                        >
                            @if(! $noCanvas)
                                <x-ui.grid-command-item
                                    icon="image-down"
                                    data-chart-action="export-png"
                                    data-feedback-ok="{{ __('charts.toolbar.png_exported') }}"
                                    data-feedback-fail="{{ __('charts.toolbar.export_failed') }}"
                                >{{ __('charts.toolbar.export_png') }}</x-ui.grid-command-item>
                            @endif
                            @if($showCsvExport)
                                <x-ui.grid-command-item
                                    icon="download"
                                    data-chart-action="export-csv"
                                    data-feedback-ok="{{ __('charts.toolbar.csv_exported') }}"
                                    data-feedback-fail="{{ __('charts.toolbar.export_failed') }}"
                                >{{ __('charts.toolbar.export_csv') }}</x-ui.grid-command-item>
                            @endif
                            <x-ui.grid-command-item
                                icon="link"
                                data-chart-action="copy-link"
                                data-feedback-ok="{{ __('charts.toolbar.link_copied') }}"
                                data-feedback-fail="{{ __('charts.toolbar.copy_failed') }}"
                            >{{ __('charts.toolbar.copy_link') }}</x-ui.grid-command-item>
                        </x-ui.grid-command-menu>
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
                <span id="{{ $id }}-summary" class="{{ $summarySrOnly || $summaryMode === 'auto' ? 'tw:sr-only' : 'tw:text-on-surface' }}" data-adasi-chart-summary="{{ $summaryMode }}">{{ $summary }}</span>
            @endif
            @if($hint)
                <span id="{{ $id }}-hint" class="ui-chart__hint">{{ __('charts.keyboard_hint') }}</span>
            @endif
        </figcaption>
    @endif

    @if($hasTable)
        @if(! $showToolbar)
            <div class="tw:mt-2">
                <button
                    type="button"
                    class="ui-button ui-motion ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:cursor-pointer tw:items-center tw:justify-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-2.5 tw:py-1 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container tw:active:bg-surface-high"
                    data-chart-action="open-table"
                    data-ui-modal-open="#{{ $tableDialogId }}"
                    aria-haspopup="dialog"
                    aria-controls="{{ $tableDialogId }}"
                >
                    <x-ui.icon name="table" size="xs" aria-hidden="true" />
                    <span>{{ $resolvedTableLabel }}</span>
                </button>
            </div>
        @endif

        <dialog
            id="{{ $tableDialogId }}"
            class="ui-native-dialog ui-infor-dialog ui-infor-dialog--xl ui-chart-table-dialog"
            aria-labelledby="{{ $tableDialogTitleId }}"
            closedby="any"
            data-adasi-chart-table-dialog
        >
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                        <h2 id="{{ $tableDialogTitleId }}" class="modal-title tw:m-0 tw:min-w-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">
                            {{ $tableDialogHeading }}
                        </h2>
                        <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('charts.table_dialog.close')" data-ui-modal-close />
                    </div>

                    <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('charts.table_dialog.commands') }}">
                        <div class="ui-infor-dialog__commands-group">
                            <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                                <span class="ui-ag-command__label tw:font-bold">{{ __('charts.table_dialog.close') }}</span>
                            </button>
                        </div>

                        <div class="ui-infor-dialog__commands-group">
                            @if($showCsvExport)
                                <button
                                    type="button"
                                    class="ui-ag-command ui-motion ui-focus-ring"
                                    data-chart-action="export-csv"
                                    data-feedback-ok="{{ __('charts.toolbar.csv_exported') }}"
                                    data-feedback-fail="{{ __('charts.toolbar.export_failed') }}"
                                    aria-disabled="true"
                                >
                                    <x-ui.icon name="download" size="xs" aria-hidden="true" />
                                    <span class="ui-ag-command__label">{{ __('charts.table_dialog.export_csv') }}</span>
                                </button>
                            @endif

                            <button
                                type="button"
                                class="ui-ag-command ui-motion ui-focus-ring"
                                data-chart-action="copy-table"
                                data-feedback-ok="{{ __('charts.table_dialog.copied') }}"
                                data-feedback-fail="{{ __('charts.table_dialog.copy_failed') }}"
                                data-feedback-empty="{{ __('charts.table_dialog.copy_empty') }}"
                            >
                                <x-ui.icon name="copy" size="xs" aria-hidden="true" />
                                <span class="ui-ag-command__label">{{ __('charts.table_dialog.copy') }}</span>
                            </button>

                            <button
                                type="button"
                                class="ui-ag-command ui-motion ui-focus-ring"
                                data-chart-action="print-table"
                            >
                                <x-ui.icon name="printer" size="xs" aria-hidden="true" />
                                <span class="ui-ag-command__label">{{ __('charts.table_dialog.print') }}</span>
                            </button>
                        </div>
                    </div>

                    <div class="modal-body">
                        <div class="ui-chart-table-wrap ui-chart-table-wrap--dialog" data-chart-table-wrap tabindex="0" role="region" aria-label="{{ $resolvedTableLabel }}">
                            {{ $table }}
                        </div>
                        <p
                            class="ui-chart-table-dialog__empty"
                            data-chart-table-empty
                            data-loading-text="{{ __('charts.table_dialog.loading') }}"
                            data-empty-text="{{ $emptyMessage ?? __('charts.table_dialog.empty') }}"
                            data-error-text="{{ __('charts.load_failed') }}"
                            hidden
                        >{{ $emptyMessage ?? __('charts.table_dialog.empty') }}</p>
                    </div>

                    <div class="ui-infor-dialog__statusbar">
                        <div class="ui-chart-table-dialog__status-start">
                            <span
                                class="ui-tabular-nums"
                                data-chart-table-count
                                data-rows-zero="{{ __('charts.table_dialog.rows_zero') }}"
                                data-rows-one="{{ __('charts.table_dialog.rows_one') }}"
                                data-rows-other="{{ __('charts.table_dialog.rows_other') }}"
                            >{{ __('charts.table_dialog.rows_zero') }}</span>
                            <span class="ui-chart-table-dialog__feedback" role="status" aria-live="polite" data-chart-table-status></span>
                        </div>
                        <span class="ui-tabular-nums" data-chart-table-scope>{{ $initialTableScope }}</span>
                    </div>
                </div>
            </div>
        </dialog>
    @endif
    @once('adasi-chart-i18n')
        <script type="application/json" data-adasi-chart-i18n>@json(__('charts.js'))</script>
    @endonce
</figure>

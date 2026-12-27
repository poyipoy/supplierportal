{{-- Gate 1 C7: with an active PR the tab renders the quotation comparison; otherwise legacy history. --}}
@if(!empty($prMode) && $pr->hasSealedOffers())
@include('purchasing.comparison._historical_pr_sealed')
@elseif(!empty($prMode))
@include('purchasing.comparison._historical_pr_mode')
@else
@php
    $formatNumber = fn ($value, $decimals = 2) => $value !== null ? (isset($regionalFormatter) ? $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($value, $decimals), 'decimal') : \App\Support\NumberFormat::maxDecimals($value, $decimals)) : '-';
    $formatPrice = fn ($value, $decimals = 2) => $value !== null ? (isset($regionalFormatter) ? $regionalFormatter->groupedDecimal($value, $decimals, 'indonesian') : \App\Support\NumberFormat::maxDecimals($value, $decimals)) : '-';
    $formatAnalyticMoney = fn ($value) => $value === null ? '-' : ($currency === 'IDR' ? 'Rp '.$formatPrice($value, 0) : $currency.' '.$formatPrice($value, 4));

    $formatPct = function ($value) use ($formatNumber) {
        if ($value === null) return '-';

        return ($value > 0 ? '+' : '') . $formatNumber($value) . '%';
    };

    $changeBadge = function ($value) use ($formatNumber) {
        if ($value === null) {
            return '<span class="tw:text-on-surface-variant">-</span>';
        }

        if ($value > 0) {
            return '<span class="tw:font-semibold tw:text-error">+' . $formatNumber($value) . '%</span>';
        }

        if ($value < 0) {
            return '<span class="tw:font-semibold tw:text-success">&minus;' . $formatNumber(abs($value)) . '%</span>';
        }

        return '<span class="tw:font-semibold tw:text-on-surface-variant">0%</span>';
    };

    $pca = 'purchasing.comparison_analytics';
    $poDateSortDir = ($sortDir ?? 'desc') === 'asc' ? 'asc' : 'desc';
    $poDateAriaSort = $poDateSortDir === 'asc' ? 'ascending' : 'descending';
    $selectedMaterialsList = $selectedMaterials ?? [];
    $selectedMaterialKeys = $selectedMaterialKeys ?? [];
    $isMultiMaterial = count($selectedMaterialsList) > 1;
    $chartPeriodCount = count($chartData['labels'] ?? []);
    $defaultAxisMode = $isMultiMaterial ? 'material' : 'period';
    $defaultChartType = $defaultAxisMode === 'material' ? 'bar' : ($chartPeriodCount >= 3 ? 'bar' : 'line');
    $isPeriodCappedInitial = $defaultAxisMode === 'material' && $chartPeriodCount > 6;
    $chartSwitchActiveClass = 'tw:bg-primary tw:text-primary-foreground tw:hover:bg-[var(--ui-primary-hover)] tw:hover:text-primary-foreground';
    $chartSwitchInactiveClass = 'tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container tw:hover:text-on-surface';
    $chartTitleMaterial = $isMultiMaterial
        ? __($pca.'.multi_material_title', ['count' => count($selectedMaterialsList)])
        : ($selectedMaterialName ?? '');
    $seriesTokenFor = static fn (int $idx): string => 'var(--md-chart-series-'.(($idx % 6) + 1).')';
    $categoryMultiOptions = collect($categoryOptions ?? [])->map(fn (array $cat) => [
        'value' => (string) $cat['key'],
        'label' => (string) $cat['label'],
        'sublabel' => (string) ($cat['sublabel'] ?? ''),
    ])->values()->all();
    $sourceCurrencyMultiOptions = $sourceCurrencyOptions ?? array_map(
        static fn (string $code): array => ['value' => $code, 'label' => $code],
        \App\Models\ExchangeRate::CURRENCIES
    );
@endphp
@php
    // Flush: Infor LN 360 workbench (filter and key figures above the splitter, supporting grid below).
    // Card: the original stacked layout, kept as the rollback branch.
    $isFlushHistorical = \App\Support\Ui\Surface::flush();
    $historicalPlotClass = $isFlushHistorical ? 'tw:h-56 ui-chart-plot-fade' : 'tw:h-72 ui-chart-plot-fade';
@endphp

    @php
        $supplierFilterOptions = collect([
            ['value' => '', 'label' => __('purchasing.comparison_analytics.all_suppliers')],
        ])->merge(
            $suppliers->map(function ($supplier) {
                if (is_array($supplier)) {
                    return [
                        'value' => (string) ($supplier['value'] ?? ''),
                        'label' => (string) ($supplier['label'] ?? ''),
                        'sublabel' => isset($supplier['sublabel']) ? (string) $supplier['sublabel'] : null,
                    ];
                }

                return [
                    'value' => (string) $supplier->getRouteKey(),
                    'label' => trim((string) $supplier->supplier?->company_name) ?: $supplier->name,
                ];
            })
        )->values()->all();

        $materialMultiOptions = collect($materials)->map(fn (array $material) => [
            'value' => (string) ($material['key'] ?? \App\Services\Pricing\HistoricalPriceQueryService::encodeMaterialKey($material['name'], $material['shape'] ?? null)),
            'label' => (string) $material['label'],
            'sublabel' => !empty($material['shape']) ? \App\Models\PrItem::shapeLabel($material['shape']) : null,
            'dataset' => [
                'name' => (string) $material['name'],
                'shape' => (string) ($material['shape'] ?? ''),
                'keyOptions' => json_encode($material['key_options'] ?? []),
            ],
        ])->values()->all();

        $shapeFilterValues = collect(\App\Models\PrItem::SHAPES);
        $shapeFilterValue = $shapeFilterValues->contains($selectedShape ?? null) ? $selectedShape : '';
        $shapeFilterOptions = collect([
            ['value' => '', 'label' => __('purchasing.comparison_analytics.all_shapes')],
        ])->merge(
            $shapeFilterValues->map(fn ($shape) => [
                'value' => (string) $shape,
                'label' => \App\Models\PrItem::shapeLabel(\App\Models\PrItem::canonicalShape($shape) ?? $shape),
            ])
        )->values()->all();

        $rangeFilterOptions = collect($rangeOptions)->map(fn ($label, $value) => [
            'value' => (string) $value,
            'label' => (string) $label,
        ])->values()->all();

        $keyLabels = ['Flat' => __($pca.'.key_thickness'), 'Round' => __($pca.'.key_diameter'), 'Hollow' => __($pca.'.key_d_outer')];
        $keyMode = $keyDimension['mode'] ?? (($keyDimension['field'] ?? null) === 'mixed' ? 'mixed' : (($keyDimension['field'] ?? null) !== null ? 'single' : 'none'));
        $selectedKeyOptions = $keyMode === 'single' && $selectedMaterialsList !== []
            ? collect($selectedMaterialsList)
                ->flatMap(fn (array $m) => $m['key_options'] ?? [])
                ->unique()
                ->sort(fn (string $a, string $b) => bccomp($a, $b, 4))
                ->values()
                ->all()
            : [];
        $exactKey = ($keyDimension['min'] ?? null) !== null && ($keyDimension['min'] ?? null) === ($keyDimension['max'] ?? null) ? $keyDimension['min'] : null;
        $keySelectOptions = [];
        $selectedKeyOptionValue = '';
        if ($selectedMaterialsList !== [] && ($keyMode === 'mixed' || $selectedKeyOptions === [])) {
            $keySelectOptions[] = ['value' => '', 'label' => $keyMode === 'mixed' ? __($pca.'.key_option_all') : __($pca.'.key_option_none')];
        } else {
            $keySelectOptions[] = ['value' => '', 'label' => __($pca.'.key_option_all')];
            if (($keyDimension['min'] ?? null) !== null && ! in_array($exactKey, $selectedKeyOptions, true)) {
                $keySelectOptions[] = ['value' => '__custom', 'label' => __($pca.'.key_option_custom')];
                $selectedKeyOptionValue = '__custom';
            }
            foreach ($selectedKeyOptions as $value) {
                $keySelectOptions[] = [
                    'value' => (string) $value,
                    'label' => $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($value, 4), 'decimal'),
                ];
                if ($exactKey === $value) {
                    $selectedKeyOptionValue = (string) $value;
                }
            }
        }
        $keyOptionDisabled = (bool) ($selectedMaterialsList === [] || $keyMode === 'mixed' || $selectedKeyOptions === []);
        $keyRangeDisabled = (bool) ($selectedMaterialsList === [] || $keyMode === 'none');
    @endphp

        @php
            $supportingGrid = $historicalGrids['supporting'];
            $supportingPeriodFields = [
                'monthly' => \App\Support\Grid\PriceComparisonLocalGrids::SUPPORTING_MONTHLY_FIELDS,
                'yearly' => \App\Support\Grid\PriceComparisonLocalGrids::SUPPORTING_YEARLY_FIELDS,
                'reference' => \App\Support\Grid\PriceComparisonLocalGrids::COMPANY_REFERENCE_FIELDS,
            ];
            // Records window (Infor LN): server order is fixed (change % depends on it), so column sort stays off;
            // Filter Row (QBE) meta per column comes from HistoricalSupportingQbe via historicalSupportingColumns().
            $supportingColumns = $supportingGrid['columns'];
            $supportingExtraParams = collect(request()->query())->except([
                'view', 'include_grid', 'include_reference', 'history_page', 'pr_id', 'clear_pr',
                'mode', 'page', 'per_page', 'start_row', 'end_row', 'sort', 'filters', 'search',
                'categories', 'doc_search', 'pr_search', 'po_search', 'source_currencies',
                'start_date', 'end_date', 'price_min', 'price_max', 'change_direction',
            ])->all();
            $poDateSortLabel = $poDateSortDir === 'asc' ? __($pca.'.sort_po_date_asc') : __($pca.'.sort_po_date_desc');
        @endphp

{{-- Shared pieces, written once and placed by the surface branch below (ids and hooks are unchanged). --}}
@php ob_start(); @endphp
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <div
                        id="historicalChartAxisSwitch"
                        class="ui-chart-segmented tw:inline-flex tw:shrink-0 tw:rounded-ui-sm tw:border tw:border-input tw:overflow-hidden tw:bg-surface"
                        role="group"
                        aria-label="{{ __($pca.'.chart_axis_mode') }}"
                    >
                        <button
                            type="button"
                            data-historical-axis-mode="period"
                            aria-pressed="{{ $defaultAxisMode === 'period' ? 'true' : 'false' }}"
                            class="ui-chart-segmented__btn ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:gap-1.5 tw:border-0 tw:px-3 tw:text-ui-xs tw:font-semibold tw:cursor-pointer {{ $defaultAxisMode === 'period' ? $chartSwitchActiveClass : $chartSwitchInactiveClass }}"
                        >
                            <x-ui.icon name="calendar-days" size="xs" />
                            <span>{{ __($pca.'.chart_axis_period') }}</span>
                        </button>
                        <button
                            type="button"
                            data-historical-axis-mode="material"
                            aria-pressed="{{ $defaultAxisMode === 'material' ? 'true' : 'false' }}"
                            class="ui-chart-segmented__btn ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:gap-1.5 tw:border-0 tw:border-s tw:border-outline-variant tw:px-3 tw:text-ui-xs tw:font-semibold tw:cursor-pointer {{ $defaultAxisMode === 'material' ? $chartSwitchActiveClass : $chartSwitchInactiveClass }}"
                        >
                            <x-ui.icon name="package" size="xs" />
                            <span>{{ __($pca.'.chart_axis_material') }}</span>
                        </button>
                    </div>
                    <div
                        id="historicalChartTypeSwitch"
                        class="ui-chart-segmented tw:inline-flex tw:shrink-0 tw:rounded-ui-sm tw:border tw:border-input tw:overflow-hidden tw:bg-surface"
                        role="group"
                        aria-label="{{ __($pca.'.chart_type') }}"
                    >
                        <button
                            type="button"
                            data-historical-chart-type="line"
                            aria-pressed="{{ $defaultChartType === 'line' ? 'true' : 'false' }}"
                            class="ui-chart-segmented__btn ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:gap-1.5 tw:border-0 tw:px-3 tw:text-ui-xs tw:font-semibold tw:cursor-pointer {{ $defaultChartType === 'line' ? $chartSwitchActiveClass : $chartSwitchInactiveClass }}"
                        >
                            <x-ui.icon name="chart-line" size="xs" />
                            <span>{{ __($pca.'.chart_type_line') }}</span>
                        </button>
                        <button
                            type="button"
                            data-historical-chart-type="bar"
                            aria-pressed="{{ $defaultChartType === 'bar' ? 'true' : 'false' }}"
                            class="ui-chart-segmented__btn ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:gap-1.5 tw:border-0 tw:border-s tw:border-outline-variant tw:px-3 tw:text-ui-xs tw:font-semibold tw:cursor-pointer {{ $defaultChartType === 'bar' ? $chartSwitchActiveClass : $chartSwitchInactiveClass }}"
                        >
                            <x-ui.icon name="chart-column" size="xs" />
                            <span>{{ __($pca.'.chart_type_bar') }}</span>
                        </button>
                    </div>
                </div>
@php $historicalChartControls = ob_get_clean(); @endphp
@php ob_start(); @endphp
                <x-ui.chart
                    id="historicalChart"
                    :scrollable="! $isFlushHistorical"
                    :summary-sr-only="true"
                    :label="__('purchasing.copy.historical_material_price_trend')"
                    :fallback="__('purchasing.copy.historical_material_price_trend_chart')"
                    :plot-class="$historicalPlotClass"
                />
                <div id="historicalChartFooter" class="ui-chart-summary-bar" hidden>
                    <div class="ui-chart-summary-bar__top">
                        <div id="historicalChartSummaryLead" class="ui-chart-summary-bar__lead ui-tabular-nums"></div>
                        <details id="historicalChartSummaryDetails" class="ui-chart-summary-details" hidden>
                            <summary id="historicalChartSummaryToggle" class="ui-chart-summary-details__toggle ui-focus-ring">
                                <span id="historicalChartSummaryToggleText"></span>
                                <x-ui.icon name="chevron-down" size="xs" class="ui-chart-summary-details__chevron" aria-hidden="true" />
                            </summary>
                            <div id="historicalChartSummaryList" class="ui-chart-summary-grid"></div>
                        </details>
                    </div>
                    <p
                        id="historicalChartAxisCapNote"
                        role="status"
                        aria-live="polite"
                        class="ui-chart-cap-note"
                        @if(! $isPeriodCappedInitial) hidden @endif
                    >{{ $isPeriodCappedInitial ? __($pca.'.chart_axis_capped_note', ['shown' => 6, 'total' => $chartPeriodCount]) : '' }}</p>
                </div>
                @if(! empty($selectedMaterialName) && ! $isMultiMaterial)
                    @php
                        $frontierUrl = route('purchasing.analytics.comparison.historical-frontier', array_filter([
                            'material_name' => $selectedMaterialName,
                            'shape' => $selectedShape ?? null,
                            'currency' => $currency,
                            'supplier_id' => $selectedSupplierId ?? null,
                        ], static fn ($v): bool => $v !== null && $v !== ''));
                        $pricingFrontierI18n = array_merge(__('charts.pricing'), __('charts.legend'));
                    @endphp
                    <div class="tw:mt-3" data-pricing-analytics-root>
                        <script type="application/json" data-pricing-analytics-i18n>@json($pricingFrontierI18n)</script>
                        <x-ui.chart
                            id="historicalBestFrontierChart"
                            :label="__('charts.pricing.frontier_title')"
                            :title="__('charts.pricing.frontier_title')"
                            :subtitle="__('charts.pricing.frontier_subtitle')"
                            direction="lower"
                            formula-version="pricing-v1.0"
                            :methodology="__('charts.pricing.frontier_methodology')"
                            :analytics-endpoint="$frontierUrl"
                            analytics-kind="pricing-frontier"
                            export-filename="purchasing-best-price-frontier"
                            :deferred="true"
                            :show-toolbar="true"
                            :show-csv-export="true"
                            :empty-message="__('charts.pricing.empty_frontier')"
                            plot-class="tw:h-64"
                        >
                            <x-slot:scope>{{ $selectedMaterialName }} ({{ $currency }})</x-slot:scope>
                            <x-slot:table>
                                <table class="ui-table tw:w-full tw:m-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('charts.pricing.col_date') }}</th>
                                            <th scope="col">{{ __('charts.pricing.col_po') }}</th>
                                            <th scope="col">{{ __('charts.pricing.col_observed') }}</th>
                                            <th scope="col">{{ __('charts.pricing.col_frontier') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody data-adasi-chart-table-body></tbody>
                                </table>
                            </x-slot:table>
                        </x-ui.chart>
                    </div>
                @endif
@php $historicalChartFrame = ob_get_clean(); @endphp
@php ob_start(); @endphp
        <section id="historicalSupportingSection" class="tw:grid tw:min-w-0 tw:gap-2{{ $isFlushHistorical && ! $chartData ? ' tw:hidden' : '' }}" aria-labelledby="historicalSupportingTable-title" @if($isFlushHistorical) data-historical-data-part @endif>
            {{--
                One records-window AG Grid for both period views: monthly PO lines and yearly aggregates share the
                grid and swap column visibility client-side. Windows load from comparison.historical.grid-data, which
                keeps the server-side PO date order that change % depends on, with inline Filter Row (QBE) narrowing
                only the grid rows without altering the chart or KPI summary.
            --}}
            <x-ui.ag-grid
                id="historicalSupportingTable"
                variant="detail"
                mode="records"
                drill-action="detail"
                record-dialog
                command-bar
                :data-url="route('purchasing.comparison.historical.grid-data')"
                :page-size="\App\Services\Pricing\HistoricalPriceQueryService::HISTORICAL_TABLE_PER_PAGE"
                :initial-extra-params="$supportingExtraParams"
                :selectable="false"
                :title="__('purchasing.copy.supporting_data')"
                :description="__('purchasing.comparison_analytics.supporting_data_description')"
                :columns="$supportingColumns"
                height="clamp(22rem, 62dvh, 46rem)"
                data-historical-supporting-grid
                data-period-view="{{ $periodView === 'yearly' ? 'yearly' : 'monthly' }}"
                :data-period-fields="json_encode($supportingPeriodFields)"
            >
                <x-slot:tools>
                    <button
                        type="button"
                        id="historicalSortPoDateBtn"
                        class="ui-ag-command ui-motion ui-focus-ring"
                        commandfor="historicalSupportingTable"
                        command="--sort-po-date"
                        data-sort-dir="{{ $poDateSortDir }}"
                        @if($periodView === 'yearly') hidden @endif
                    >
                        <x-ui.icon name="arrow-down-up" size="sm" aria-hidden="true" />
                        <span class="ui-ag-command__label" data-sort-po-date-label>{{ __($pca.'.sort_po_date_command', ['direction' => $poDateSortLabel]) }}</span>
                    </button>
                    <button
                        type="button"
                        id="historicalCompanyRefToggle"
                        class="ui-ag-command ui-ag-command--toggle ui-motion ui-focus-ring"
                        aria-pressed="false"
                        data-company-ref-toggle
                        data-ui-tooltip="{{ __($pca.'.company_ref_toggle_hint') }}"
                    >
                        <x-ui.icon name="scale" size="sm" aria-hidden="true" />
                        <span class="ui-ag-command__label">{{ __($pca.'.company_ref_toggle') }}</span>
                    </button>
                    <x-export.grid-menu export-key="purchasing.price-history" />
                </x-slot:tools>
                <x-slot:references>
                    <x-ui.grid-command-item icon="landmark" modal="#historicalCompanyReferenceDialog" data-company-ref-open>{{ __($pca.'.company_ref_open_details') }}</x-ui.grid-command-item>
                </x-slot:references>
            </x-ui.ag-grid>
        </section>
@php $historicalSupporting = ob_get_clean(); @endphp
@php ob_start(); @endphp
        <x-export.advanced-modal
            export-key="purchasing.price-history"
            triggers="external"
            :action="route('purchasing.export.price-history')"
            :suppliers="$suppliers"
            :materials="$materialMultiOptions"
            grid-source="#historicalSupportingTable"
            :grid-map="[
                'category' => 'categories',
                'source_currency' => 'source_currencies',
                'po_number' => ['name' => 'doc_search', 'ops' => ['contains']],
                'pr_number' => ['name' => 'doc_search', 'ops' => ['contains']],
                'price_kg' => ['from' => 'price_min', 'to' => 'price_max'],
                'po_date' => ['from' => 'start_date', 'to' => 'end_date'],
                'change_pct' => 'change_direction',
                '@param:shape' => false,
                '@param:ref_rule' => false,
                '@param:material_name' => false,
            ]"
            :filter-options="[
                'materials' => $materialMultiOptions,
                'categories' => $categoryMultiOptions,
                'source_currencies' => $sourceCurrencyMultiOptions,
            ]"
            :initial-filters="[
                'currency' => $currency,
                'period_view' => $periodView,
                'range' => $range,
                'sort_dir' => $poDateSortDir,
            ]"
            :filter-selectors="[
                'supplier_id' => '#historicalSupplierSelect',
                'materials' => '#historicalMaterialSelect',
                'currency' => '#historicalFilterForm input[name=currency]',
                'period_view' => 'input[name=period_view]:checked',
                'range' => '#historicalRangeSelect',
                'key_min' => '#historicalKeyMin',
                'key_max' => '#historicalKeyMax',
                'sort_dir' => '#historicalSortDirInput',
            ]"
        />
@php $historicalExportModal = ob_get_clean(); @endphp
@php ob_start(); @endphp
    <div id="historicalNoDataAlert" class="{{ (!$chartData && $selectedMaterialsList !== []) ? '' : 'tw:hidden' }}">
        <x-ui.alert tone="warning" :title="__('purchasing.copy.no_matching_price_history')">
            <span id="historicalNoDataMessage">{{ __('purchasing.copy.no_quotation_data_was_found_for_this_supplier_and_material_combination') }}</span>
        </x-ui.alert>
    </div>

    <div id="historicalEmptyState" class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface {{ (!$chartData && $selectedMaterialsList === []) ? '' : 'tw:hidden' }}">
        <x-ui.empty-state icon="chart-no-axes-combined" :title="__('purchasing.comparison_analytics.select_material')">
            <span id="historicalEmptyMessage">{{ __('purchasing.copy.choose_the_primary_filters_above_to_review_the_historical_price_trend') }}</span>
        </x-ui.empty-state>
    </div>

    <div id="historicalErrorState" class="tw:hidden">
        <x-ui.alert tone="warning" role="alert">
            <span id="historicalErrorMessage">{{ __('purchasing.copy.comparison_failed_historical_data') }}</span>
        </x-ui.alert>
    </div>
@php $historicalStates = ob_get_clean(); @endphp

@if($isFlushHistorical)
@php
    $historicalResetUrl = route('purchasing.comparison.historical', array_filter(['currency' => request()->query('currency')], 'is_string'));
    if (\App\Support\WorkspaceShell::enabled() && auth()->check() && \App\Support\WorkspaceShell::originatedFromEmbed(request())) {
        $historicalResetUrl = \App\Support\WorkspaceShell::appendEmbedParam($historicalResetUrl);
    }
@endphp
<x-purchasing.comparison-toolbar active="historical" :title="__('purchasing.copy.historical_price_analysis')">
    <div class="ui-ag-commands__group" data-command-group="view">
        <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-open="#historicalChartDialog" data-comparison-open-chart aria-haspopup="dialog" aria-controls="historicalChartDialog" @disabled(! $chartData) aria-disabled="{{ $chartData ? 'false' : 'true' }}">
            <x-ui.icon name="maximize-2" size="sm" aria-hidden="true" />
            <span class="ui-ag-command__label">{{ __('charts.dialog.open') }}</span>
        </button>
        <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-open="#historicalMultiSummaryDialog" data-comparison-open-multi-summary aria-haspopup="dialog" aria-controls="historicalMultiSummaryDialog" @disabled(! ($chartData && $isMultiMaterial)) aria-disabled="{{ ($chartData && $isMultiMaterial) ? 'false' : 'true' }}">
            <x-ui.icon name="table-2" size="sm" aria-hidden="true" />
            <span class="ui-ag-command__label" data-multi-summary-btn-label>{{ $isMultiMaterial ? __($pca.'.open_multi_summary_count', ['count' => count($selectedMaterialsList)]) : __($pca.'.per_material_summary') }}</span>
        </button>
    </div>
    <div class="ui-ag-commands__group" data-command-group="menus">
        <x-ui.grid-command-menu id="historicalToolbarReferences" :label="__('table.toolbar.references')">
            <x-ui.grid-command-item icon="landmark" modal="#historicalCompanyReferenceDialog">{{ __($pca.'.company_ref_open_details') }}</x-ui.grid-command-item>
        </x-ui.grid-command-menu>
    </div>
</x-purchasing.comparison-toolbar>
<x-ui.workbench-360
    id="historicalWorkbench360"
    :company-bar="false"
    :default-ratio="30"
    grid-id="historicalSupportingTable"
    :splitter-label="__($pca.'.resize_panes')"
    class="ui-comparison-workbench ui-comparison-workbench--historical-compact"
>
    <x-slot:context>
        @include('purchasing.comparison._evaluation_header', ['evaluation' => $evaluation, 'route' => 'purchasing.comparison.historical'])
    </x-slot:context>
    <x-slot:overview>
        <div class="ui-workbench360__left">
            <h2 class="tw:sr-only" id="historicalFilterHeading">{{ __($pca.'.filter_heading') }}</h2>
            <search aria-labelledby="historicalFilterHeading">
                <form method="GET" action="{{ route('purchasing.comparison.historical') }}" class="ui-workbench360__filter-grid ui-comparison-filter--compact" id="historicalFilterForm" data-server-tabs-form data-managed-submit>
                    <input type="hidden" name="currency" value="{{ $currency }}">
                    <input type="hidden" name="sort_dir" id="historicalSortDirInput" value="{{ $poDateSortDir }}">
                    <div class="ui-workbench360__filter-fields">
                        <div class="ui-workbench360__field ui-comparison-filter__field--supplier">
                            <span class="ui-workbench360__field-label" aria-hidden="true">{{ __('purchasing.copy.supplier') }}</span>
                            <div class="ui-workbench360__field-control">
                                <div class="ui-comparison-zoom ui-workbench360__control--md">
                                <x-ui.searchable-select
                                    name="supplier_id"
                                    id="historicalSupplierSelect"
                                    :label="__('purchasing.copy.supplier')"
                                    label-class="tw:sr-only"
                                    size="sm"
                                    :placeholder="__('purchasing.comparison_analytics.all_suppliers')"
                                    :show-sublabel-on-trigger="false"
                                    :value="$selectedSupplierId ?? ''"
                                    :options="$supplierFilterOptions"
                                />
                                <x-ui.browse-proxy entity="historical_suppliers" for="#historicalSupplierSelect" />
                                </div>
                            </div>
                        </div>
                        <div class="ui-workbench360__field ui-comparison-filter__field--material">
                            <span class="ui-workbench360__field-label" aria-hidden="true">{{ __('purchasing.copy.material') }}</span>
                            <div class="ui-workbench360__field-control">
                                <div class="ui-comparison-zoom ui-workbench360__control--md">
                                <x-ui.multi-select
                                    name="materials[]"
                                    id="historicalMaterialSelect"
                                    :label="__('purchasing.copy.material')"
                                    label-class="tw:sr-only"
                                    size="sm"
                                    :placeholder="__('purchasing.copy.select_material')"
                                    :disabled-placeholder="__('purchasing.comparison_analytics.no_history')"
                                    :search-placeholder="__('purchasing.copy.material').'...'"
                                    :item-unit-label="__('purchasing.copy.material')"
                                    :max-selection="\App\Services\Pricing\HistoricalPriceQueryService::MAX_MULTI_MATERIALS"
                                    :value="$selectedMaterialKeys"
                                    :options="$materialMultiOptions"
                                    :disabled="$materials->isEmpty()"
                                    data-filter-name="materials"
                                />
                                <x-ui.browse-proxy
                                    entity="historical_materials"
                                    for="#historicalMaterialSelect"
                                    multiple
                                    :params-from="['supplier' => '#historicalSupplierSelect', 'shape' => '#historicalShapeFilter']"
                                />
                                </div>
                                <input type="hidden" name="shape" id="historicalShapeInput" value="{{ $selectedShape ?? '' }}">
                            </div>
                        </div>
                        <div class="ui-workbench360__field ui-comparison-filter__field--shape">
                            <span class="ui-workbench360__field-label" aria-hidden="true">{{ __('purchasing.copy.shape') }}</span>
                            <div class="ui-workbench360__field-control">
                                <x-ui.searchable-select
                                    id="historicalShapeFilter"
                                    :label="__('purchasing.copy.shape')"
                                    label-class="tw:sr-only"
                                    size="sm"
                                    :placeholder="__('purchasing.comparison_analytics.all_shapes')"
                                    :show-sublabel-on-trigger="false"
                                    :value="$shapeFilterValue"
                                    :options="$shapeFilterOptions"
                                    :select-attributes="[
                                        'aria-controls' => 'historicalMaterialSelect',
                                        'data-label-all' => __('purchasing.comparison_analytics.all_shapes'),
                                        'data-label-flat' => __('materials.shape.flat'),
                                        'data-label-round' => __('materials.shape.round'),
                                        'data-label-hollow' => __('materials.shape.hollow'),
                                    ]"
                                    class="ui-comparison-control--sm"
                                />
                            </div>
                        </div>
                        <div class="ui-workbench360__field ui-comparison-filter__field--range">
                            <span class="ui-workbench360__field-label" aria-hidden="true">{{ __('purchasing.copy.time_period') }}</span>
                            <div class="ui-workbench360__field-control">
                                <x-ui.searchable-select
                                    name="range"
                                    id="historicalRangeSelect"
                                    :label="__('purchasing.copy.time_period')"
                                    label-class="tw:sr-only"
                                    size="sm"
                                    :clearable="false"
                                    :show-sublabel-on-trigger="false"
                                    :value="$range"
                                    :options="$rangeFilterOptions"
                                    class="ui-comparison-control--sm"
                                />
                            </div>
                        </div>
                        <div class="ui-workbench360__field ui-comparison-filter__field--aggregation">
                            <span class="ui-workbench360__field-label" id="historicalAggregationLabel">{{ __('purchasing.copy.aggregation') }}</span>
                            <div class="ui-workbench360__field-control">
                                <div class="ui-comparison-control--sm tw:inline-flex tw:rounded-ui-sm tw:border tw:border-input tw:overflow-hidden tw:bg-surface" role="group" aria-labelledby="historicalAggregationLabel">
                                    <label class="tw:flex-1 tw:m-0 tw:cursor-pointer" for="periodViewMonthly">
                                        <input type="radio" class="tw:sr-only tw:peer" name="period_view" id="periodViewMonthly" value="monthly" {{ $periodView === 'monthly' ? 'checked' : '' }}>
                                        <span class="ui-focus-ring tw:flex tw:w-full tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:justify-center tw:px-3 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant tw:transition-colors tw:hover:bg-surface-container tw:hover:text-on-surface tw:peer-checked:bg-primary tw:peer-checked:text-primary-foreground tw:peer-checked:hover:bg-[var(--ui-primary-hover)] tw:peer-checked:hover:text-primary-foreground tw:peer-focus-visible:outline tw:peer-focus-visible:outline-2 tw:peer-focus-visible:outline-primary">{{ __('purchasing.copy.monthly') }}</span>
                                    </label>
                                    <label class="tw:flex-1 tw:m-0 tw:border-s tw:border-outline-variant tw:cursor-pointer" for="periodViewYearly">
                                        <input type="radio" class="tw:sr-only tw:peer" name="period_view" id="periodViewYearly" value="yearly" {{ $periodView === 'yearly' ? 'checked' : '' }}>
                                        <span class="ui-focus-ring tw:flex tw:w-full tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:justify-center tw:px-3 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant tw:transition-colors tw:hover:bg-surface-container tw:hover:text-on-surface tw:peer-checked:bg-primary tw:peer-checked:text-primary-foreground tw:peer-checked:hover:bg-[var(--ui-primary-hover)] tw:peer-checked:hover:text-primary-foreground tw:peer-focus-visible:outline tw:peer-focus-visible:outline-2 tw:peer-focus-visible:outline-primary">{{ __('purchasing.copy.yearly') }}</span>
                                    </label>
                                </div>
                            </div>
                        </div>
                        {{-- Mission 07 (decisions 17-18) & R6: shape-driven key dimension, exact or inclusive range. --}}
                        <div class="ui-workbench360__field ui-comparison-filter__field--key" id="historicalKeyDimension" role="group" aria-labelledby="historicalKeyDimensionLabel"
                             data-label-flat="{{ $keyLabels['Flat'] }}"
                             data-label-round="{{ $keyLabels['Round'] }}"
                             data-label-hollow="{{ $keyLabels['Hollow'] }}"
                             data-label-mixed="{{ __($pca.'.key_dimension_mixed') }}"
                             data-hint-default="{{ __($pca.'.key_hint') }}"
                             data-hint-mixed="{{ __($pca.'.key_dimension_mixed_hint') }}"
                             @if($keyMode === 'none' && $selectedMaterialsList !== []) hidden @endif>
                            <span class="ui-workbench360__field-label" id="historicalKeyDimensionLabel">{{ $keyMode === 'mixed' ? __($pca.'.key_dimension_mixed') : ($keyLabels[$selectedShape ?? ''] ?? $keyLabels['Flat']) }}</span>
                            <div class="ui-workbench360__field-control ui-comparison-filter__key-control">
                                {{-- Recorded values write into key_min/key_max; this control is never submitted. --}}
                                <x-ui.searchable-select
                                    id="historicalKeyOption"
                                    :label="__($pca.'.key_options')"
                                    label-class="tw:sr-only"
                                    size="sm"
                                    :allow-custom="true"
                                    :custom-option-label="__($pca.'.use_custom_dimension')"
                                    :placeholder="__($pca.'.key_option_all')"
                                    :show-sublabel-on-trigger="false"
                                    :value="$selectedKeyOptionValue"
                                    :options="$keySelectOptions"
                                    :disabled="$keyOptionDisabled"
                                    :select-attributes="[
                                        'data-label-all' => __($pca.'.key_option_all'),
                                        'data-label-custom' => __($pca.'.key_option_custom'),
                                        'data-label-none' => __($pca.'.key_option_none'),
                                    ]"
                                    class="ui-comparison-control--sm"
                                />
                                <span class="ui-comparison-range">
                                    <label class="ui-comparison-range__label" for="historicalKeyMin">{{ __('purchasing.comparison_analytics.key_from') }}</label>
                                    <input type="number" step="0.0001" min="0" name="key_min" id="historicalKeyMin" aria-describedby="historicalKeyHint" class="ui-input ui-input--sm ui-tabular-nums ui-comparison-range__input tw:min-h-[var(--ui-control-height-sm)] historical-filter-input" value="{{ $keyDimension['min'] ?? '' }}" @disabled($keyRangeDisabled)>
                                    <label class="ui-comparison-range__label" for="historicalKeyMax">{{ __('purchasing.comparison_analytics.key_to') }}</label>
                                    <input type="number" step="0.0001" min="0" name="key_max" id="historicalKeyMax" aria-describedby="historicalKeyHint" class="ui-input ui-input--sm ui-tabular-nums ui-comparison-range__input tw:min-h-[var(--ui-control-height-sm)] historical-filter-input" value="{{ $keyDimension['max'] ?? '' }}" @disabled($keyRangeDisabled)>
                                </span>
                                <p id="historicalKeyHint" class="ui-comparison-field-hint tw:sr-only">{{ $keyMode === 'mixed' ? __($pca.'.key_dimension_mixed_hint') : __($pca.'.key_hint') }}</p>
                            </div>
                        </div>
                    </div>
                    <div class="ui-workbench360__filter-actions">
                        <x-ui.button type="submit" variant="primary" size="sm" class="tw:w-full tw:justify-center tw:whitespace-nowrap" data-historical-apply>
                            <x-ui.icon name="list-filter" size="sm" aria-hidden="true" />
                            <span>{{ __('purchasing.copy.apply_filters') }}</span>
                        </x-ui.button>
                        <x-ui.button :href="$historicalResetUrl" variant="outline" size="sm" class="tw:w-full tw:justify-center tw:whitespace-nowrap" data-server-tabs-reset>
                            <x-ui.icon name="rotate-ccw" size="sm" aria-hidden="true" />
                            <span>{{ __('purchasing.copy.reset') }}</span>
                        </x-ui.button>
                    </div>
                </form>
            </search>
        </div>

        <div class="ui-workbench360__left">
            <h2 class="tw:sr-only">{{ __($pca.'.overview_heading') }}</h2>
            <p id="historicalResultsStatus" class="tw:sr-only" aria-live="polite" role="status"></p>
            <div id="historicalResults" class="tw:grid tw:gap-4" aria-busy="false">
                {{-- Permanent results shell toggled via tw:hidden; the supporting grid below the splitter is
                     toggled with it through [data-historical-data-part]. --}}
                <div id="historicalDataWrapper" class="tw:grid tw:min-w-0 tw:gap-2 {{ $chartData ? '' : 'tw:hidden' }}">
                    @php
                        $multiItems = collect($summary['per_material'] ?? []);
                        $multiBestItem = $multiItems->filter(fn ($r) => ($r['best'] ?? null) !== null)->sortBy('best')->first();
                        $multiHighItem = $multiItems->filter(fn ($r) => ($r['highest'] ?? null) !== null)->sortByDesc('highest')->first();
                        $multiMaterialTotal = count($summary['per_material'] ?? $selectedMaterialsList);
                    @endphp
                    <div id="historicalSummary" role="group" aria-label="{{ __('purchasing.copy.historical_price_summary') }}">
                        {{-- Key figures for one material; compact multi-material aggregate tiles keep height predictable while the per-material breakdown opens in a modal. --}}
                        <div id="historicalSingleSummary" class="{{ ($summary['is_multi'] ?? false) ? 'tw:hidden' : '' }}">
                            <div class="ui-workbench360__kpis ui-comparison-kpis ui-comparison-kpis--compact">
                                <div class="ui-workbench360__kpi-tile">
                                    <span class="ui-comparison-kpi-value ui-tabular-nums tw:text-on-surface" id="historicalBestPriceValue">{{ $formatAnalyticMoney($summary['best'] ?? null) }}</span>
                                    <span class="ui-workbench360__kpi-label">{{ __($pca.'.best_price') }}</span>
                                    <span class="ui-workbench360__kpi-sub ui-tabular-nums" id="historicalBestBasis">{{ __($pca.'.history_basis', ['pos' => $summary['po_count'] ?? 0, 'kg' => $formatNumber($summary['total_kg'] ?? 0)]) }}</span>
                                </div>
                                <div class="ui-workbench360__kpi-tile">
                                    <span class="ui-comparison-kpi-value ui-tabular-nums tw:text-on-surface" id="historicalWeightedAverage">{{ $formatAnalyticMoney($summary['weighted_average'] ?? null) }}</span>
                                    <span class="ui-workbench360__kpi-label">{{ __($pca.'.weighted_average') }}</span>
                                    <span class="ui-workbench360__kpi-sub ui-tabular-nums" id="historicalWeightedBasis">{{ __('purchasing.copy.highest_price') }}: {{ $formatAnalyticMoney($summary['highest'] ?? null) }}</span>
                                </div>
                                <div class="ui-workbench360__kpi-tile">
                                    <span class="ui-comparison-kpi-value ui-tabular-nums {{ ($summary['average_change_pct'] ?? null) > 0 ? 'tw:text-error' : ((($summary['average_change_pct'] ?? null) < 0) ? 'tw:text-success' : 'tw:text-on-surface-variant') }}" id="averageChangeValue">{{ $formatPct($summary['average_change_pct'] ?? null) }}</span>
                                    <span class="ui-workbench360__kpi-label">{{ __('purchasing.copy.average_change_per_period') }}</span>
                                </div>
                                <div class="ui-workbench360__kpi-tile">
                                    <span class="ui-comparison-kpi-value ui-tabular-nums {{ ($summary['total_change_pct'] ?? null) > 0 ? 'tw:text-error' : ((($summary['total_change_pct'] ?? null) < 0) ? 'tw:text-success' : 'tw:text-on-surface-variant') }}" id="totalChangeValue">{{ $formatPct($summary['total_change_pct'] ?? null) }}</span>
                                    <span class="ui-workbench360__kpi-label">{{ __('purchasing.copy.total_change_initial_to_latest') }}</span>
                                </div>
                            </div>
                            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-warning {{ ($summary['excluded']['lines'] ?? 0) > 0 ? '' : 'tw:hidden' }}" id="historicalExcludedNote">{{ ($summary['excluded']['lines'] ?? 0) > 0 ? __($pca.'.excluded_note', ['lines' => $summary['excluded']['lines'], 'kg' => $formatNumber($summary['excluded']['kg']), 'currencies' => implode(', ', $summary['excluded']['currencies'])]) : '' }}</p>
                        </div>

                        <div id="historicalMultiOverview" class="{{ ($summary['is_multi'] ?? false) ? '' : 'tw:hidden' }}">
                            <div class="ui-workbench360__kpis ui-comparison-kpis ui-comparison-kpis--compact">
                                <div class="ui-workbench360__kpi-tile">
                                    <span class="ui-comparison-kpi-value ui-tabular-nums tw:text-on-surface" id="historicalMultiCountValue">{{ $multiMaterialTotal }}</span>
                                    <span class="ui-workbench360__kpi-label">{{ __($pca.'.selected_materials_count') }}</span>
                                    <span class="ui-workbench360__kpi-sub">{{ __($pca.'.multi_summary_available_hint') }}</span>
                                </div>
                                <div class="ui-workbench360__kpi-tile">
                                    <span class="ui-comparison-kpi-value ui-tabular-nums tw:text-on-surface" id="historicalMultiTotalKgValue">{{ $formatNumber($summary['total_kg'] ?? 0) }} kg</span>
                                    <span class="ui-workbench360__kpi-label">{{ __($pca.'.volume') }}</span>
                                    <span class="ui-workbench360__kpi-sub ui-tabular-nums" id="historicalMultiVolumeBasis">{{ __($pca.'.history_basis', ['pos' => $summary['po_count'] ?? 0, 'kg' => $formatNumber($summary['total_kg'] ?? 0)]) }}</span>
                                </div>
                                <div class="ui-workbench360__kpi-tile">
                                    <span class="ui-comparison-kpi-value ui-tabular-nums tw:text-on-surface" id="historicalMultiBestPriceValue">{{ $formatAnalyticMoney($multiBestItem['best'] ?? null) }}</span>
                                    <span class="ui-workbench360__kpi-label">{{ __($pca.'.lowest_best_price') }}</span>
                                    <span class="ui-workbench360__kpi-sub tw:truncate" id="historicalMultiBestMaterial">{{ $multiBestItem['label'] ?? '-' }}</span>
                                </div>
                                <div class="ui-workbench360__kpi-tile">
                                    <span class="ui-comparison-kpi-value ui-tabular-nums tw:text-on-surface" id="historicalMultiHighestPriceValue">{{ $formatAnalyticMoney($multiHighItem['highest'] ?? null) }}</span>
                                    <span class="ui-workbench360__kpi-label">{{ __($pca.'.highest_peak_price') }}</span>
                                    <span class="ui-workbench360__kpi-sub tw:truncate" id="historicalMultiHighestMaterial">{{ $multiHighItem['label'] ?? '-' }}</span>
                                </div>
                            </div>
                            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-warning {{ ($summary['excluded']['lines'] ?? 0) > 0 ? '' : 'tw:hidden' }}" id="historicalMultiOverviewExcludedNote">{{ ($summary['excluded']['lines'] ?? 0) > 0 ? __($pca.'.excluded_note', ['lines' => $summary['excluded']['lines'], 'kg' => $formatNumber($summary['excluded']['kg']), 'currencies' => implode(', ', $summary['excluded']['currencies'])]) : '' }}</p>
                        </div>
                    </div>

                    <div class="ui-comparison-overview-bar">
                        <h3 class="ui-comparison-overview-bar__title" id="historicalChartTitle">
                            <span id="historicalChartTitleText">{{ __('common.final_review.price_trend', ['material' => $chartTitleMaterial, 'supplier' => ($payload['supplierName'] ?? null) ?: __('purchasing.comparison_analytics.all_suppliers')]) }}</span>
                        </h3>
                        <div class="ui-comparison-overview-bar__actions">
                            <x-ui.button
                                type="button"
                                variant="outline"
                                size="sm"
                                id="historicalOpenMultiSummaryBtn"
                                data-ui-modal-open="#historicalMultiSummaryDialog"
                                data-comparison-open-multi-summary
                                aria-haspopup="dialog"
                                aria-controls="historicalMultiSummaryDialog"
                                :disabled="! ($chartData && $isMultiMaterial)"
                                aria-disabled="{{ ($chartData && $isMultiMaterial) ? 'false' : 'true' }}"
                                class="ui-comparison-overview-bar__action {{ ($chartData && $isMultiMaterial) ? '' : 'tw:hidden' }}"
                                :hidden="! ($chartData && $isMultiMaterial)"
                            >
                                <x-ui.icon name="table-2" size="sm" aria-hidden="true" />
                                <span data-multi-summary-btn-label>{{ $isMultiMaterial ? __($pca.'.open_multi_summary_count', ['count' => $multiMaterialTotal]) : __($pca.'.per_material_summary') }}</span>
                            </x-ui.button>
                            <x-ui.button
                                type="button"
                                variant="outline"
                                size="sm"
                                data-ui-modal-open="#historicalChartDialog"
                                data-comparison-open-chart
                                aria-haspopup="dialog"
                                aria-controls="historicalChartDialog"
                                :disabled="! $chartData"
                                aria-disabled="{{ $chartData ? 'false' : 'true' }}"
                                class="ui-comparison-overview-bar__action"
                            >
                                <x-ui.icon name="chart-column" size="sm" aria-hidden="true" />
                                <span>{{ __($pca.'.open_chart_modal') }}</span>
                            </x-ui.button>
                        </div>
                    </div>
                </div>
                {!! $historicalStates !!}
            </div>
        </div>
    </x-slot:overview>

    {!! $historicalSupporting !!}
</x-ui.workbench-360>

{!! $historicalExportModal !!}

{{-- Enlarged Infor chart (Show Chart); the provider is registered in _scripts.blade.php. --}}
<x-ui.chart-dialog id="historicalChartDialog" />

{{-- Per-material price summary modal (Summary by Material); keeps the compact Flush overview single-height when 2+ materials are active. --}}
<dialog
    id="historicalMultiSummaryDialog"
    class="ui-native-dialog ui-lookup-modal ui-comparison-zoom-dialog ui-comparison-multi-summary-dialog"
    aria-labelledby="historicalMultiSummaryDialogHeading"
    aria-describedby="historicalMultiSummaryDialogDesc"
    closedby="any"
>
    <div class="ui-lookup-modal__shell">
        <header class="ui-lookup-modal__header">
            <div class="tw:min-w-0">
                <h2 id="historicalMultiSummaryDialogHeading" class="ui-lookup-modal__title" tabindex="-1">{{ __($pca.'.per_material_summary') }}</h2>
                <p id="historicalMultiSummaryDialogDesc" class="ui-comparison-zoom-dialog__desc">{{ __($pca.'.multi_summary_dialog_description') }}</p>
            </div>
            <button type="button" class="ui-lookup-modal__close ui-focus-ring" data-ui-modal-close aria-label="{{ __('common.actions.close') }}">
                <x-ui.icon name="x" size="sm" aria-hidden="true" />
            </button>
        </header>
        <div class="ui-lookup-modal__toolbar" role="group" aria-label="{{ __('table.lookup.toolbar_label') }}">
            <div class="ui-lookup-modal__toolbar-left">
                <button type="button" class="ui-ag-command ui-motion ui-lookup-modal__cmd--strong ui-focus-ring" data-ui-modal-close autofocus>{{ __('common.actions.close') }}</button>
            </div>
            <div class="ui-lookup-modal__toolbar-right">
                <span class="ui-status-chip ui-status-chip--info ui-tabular-nums" id="historicalMultiSummaryDialogCount">{{ __($pca.'.multi_material_title', ['count' => $multiMaterialTotal]) }}</span>
            </div>
        </div>
        <div class="ui-comparison-zoom-dialog__body ui-comparison-multi-summary-dialog__body">
            <section
                id="historicalMultiSummary"
                class="tw:grid tw:min-w-0 {{ ($summary['is_multi'] ?? false) ? '' : 'tw:hidden' }}"
                aria-labelledby="historicalMultiSummaryGrid-title"
            >
                {{-- One row per selected material; refreshed from the JSON payload (summaryGrid) without a page reload. --}}
                <x-ui.ag-grid
                    id="historicalMultiSummaryGrid"
                    variant="detail"
                    mode="local"
                    record-dialog
                    :title="__($pca.'.per_material_summary')"
                    :columns="$historicalGrids['summary']['columns']"
                    :initial-rows="$historicalGrids['summary']['rows']"
                    :local-total="$historicalGrids['summary']['total']"
                    :local-truncated="$historicalGrids['summary']['truncated']"
                    :selectable="false"
                    :qbe-open="false"
                    height="min(56dvh, 27rem)"
                />
                <p class="tw:m-0 tw:mt-2 tw:text-ui-xs tw:text-warning {{ ($summary['excluded']['lines'] ?? 0) > 0 ? '' : 'tw:hidden' }}" id="historicalMultiExcludedNote">{{ ($summary['excluded']['lines'] ?? 0) > 0 ? __($pca.'.excluded_note', ['lines' => $summary['excluded']['lines'], 'kg' => $formatNumber($summary['excluded']['kg']), 'currencies' => implode(', ', $summary['excluded']['currencies'])]) : '' }}</p>
            </section>
        </div>
    </div>
</dialog>
@else
@include('purchasing.comparison._evaluation_header', ['evaluation' => $evaluation, 'route' => 'purchasing.comparison.historical'])

<x-ui.toolbar class="tw:mb-0">
    <form method="GET" action="{{ route('purchasing.comparison.historical') }}" class="tw:grid tw:w-full tw:gap-3 tw:md:grid-cols-2 tw:xl:grid-cols-12 tw:xl:items-end" id="historicalFilterForm" data-server-tabs-form data-managed-submit>
        <input type="hidden" name="currency" value="{{ $currency }}">
        <input type="hidden" name="sort_dir" id="historicalSortDirInput" value="{{ $poDateSortDir }}">
        <div class="tw:min-w-0 tw:xl:col-span-3">
            <x-ui.searchable-select
                name="supplier_id"
                id="historicalSupplierSelect"
                :label="__('purchasing.copy.supplier')"
                label-class="ui-label tw:mb-0 tw:text-ui-xs tw:font-semibold tw:text-on-surface"
                size="sm"
                :placeholder="__('purchasing.comparison_analytics.all_suppliers')"
                :show-sublabel-on-trigger="false"
                :value="$selectedSupplierId ?? ''"
                :options="$supplierFilterOptions"
                class="tw:gap-1"
            />
        </div>
        <div class="tw:min-w-0 tw:xl:col-span-3">
            <x-ui.multi-select
                name="materials[]"
                id="historicalMaterialSelect"
                :label="__('purchasing.copy.material')"
                label-class="ui-label tw:mb-0 tw:text-ui-xs tw:font-semibold tw:text-on-surface"
                size="sm"
                :placeholder="__('purchasing.copy.select_material')"
                :disabled-placeholder="__('purchasing.comparison_analytics.no_history')"
                :search-placeholder="__('purchasing.copy.material').'...'"
                :item-unit-label="__('purchasing.copy.material')"
                :max-selection="\App\Services\Pricing\HistoricalPriceQueryService::MAX_MULTI_MATERIALS"
                :value="$selectedMaterialKeys"
                :options="$materialMultiOptions"
                :disabled="$materials->isEmpty()"
                data-filter-name="materials"
                class="tw:gap-1"
            />
            <input type="hidden" name="shape" id="historicalShapeInput" value="{{ $selectedShape ?? '' }}">
        </div>
        <div class="tw:min-w-0 tw:md:col-span-1 tw:xl:col-span-2">
            <x-ui.searchable-select
                id="historicalShapeFilter"
                :label="__('purchasing.copy.shape')"
                label-class="ui-label tw:mb-0 tw:text-ui-xs tw:font-semibold tw:text-on-surface"
                size="sm"
                :placeholder="__('purchasing.comparison_analytics.all_shapes')"
                :show-sublabel-on-trigger="false"
                :value="$shapeFilterValue"
                :options="$shapeFilterOptions"
                :select-attributes="[
                    'aria-controls' => 'historicalMaterialSelect',
                    'data-label-all' => __('purchasing.comparison_analytics.all_shapes'),
                    'data-label-flat' => __('materials.shape.flat'),
                    'data-label-round' => __('materials.shape.round'),
                    'data-label-hollow' => __('materials.shape.hollow'),
                ]"
                class="tw:gap-1"
            />
        </div>
        <div class="tw:min-w-0 tw:xl:col-span-2">
            <x-ui.searchable-select
                name="range"
                id="historicalRangeSelect"
                :label="__('purchasing.copy.time_period')"
                label-class="ui-label tw:mb-0 tw:text-ui-xs tw:font-semibold tw:text-on-surface"
                size="sm"
                :clearable="false"
                :show-sublabel-on-trigger="false"
                :value="$range"
                :options="$rangeFilterOptions"
                class="tw:gap-1"
            />
        </div>
        <fieldset class="tw:m-0 tw:min-w-0 tw:border-0 tw:p-0 tw:xl:col-span-2">
            <legend class="ui-label tw:mb-1 tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ __('purchasing.copy.aggregation') }}</legend>
            <div class="tw:inline-flex tw:w-full tw:rounded-ui-sm tw:border tw:border-input tw:overflow-hidden tw:bg-surface" role="group" aria-label="{{ __('purchasing.copy.historical_price_aggregation_interval') }}">
                <label class="tw:flex-1 tw:m-0 tw:cursor-pointer" for="periodViewMonthly">
                    <input type="radio" class="tw:sr-only tw:peer" name="period_view" id="periodViewMonthly" value="monthly" {{ $periodView === 'monthly' ? 'checked' : '' }}>
                    <span class="ui-focus-ring tw:flex tw:w-full tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:justify-center tw:px-3 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant tw:transition-colors tw:hover:bg-surface-container tw:hover:text-on-surface tw:peer-checked:bg-primary tw:peer-checked:text-primary-foreground tw:peer-checked:hover:bg-[var(--ui-primary-hover)] tw:peer-checked:hover:text-primary-foreground tw:peer-focus-visible:outline tw:peer-focus-visible:outline-2 tw:peer-focus-visible:outline-primary">{{ __('purchasing.copy.monthly') }}</span>
                </label>

                <label class="tw:flex-1 tw:m-0 tw:border-s tw:border-outline-variant tw:cursor-pointer" for="periodViewYearly">
                    <input type="radio" class="tw:sr-only tw:peer" name="period_view" id="periodViewYearly" value="yearly" {{ $periodView === 'yearly' ? 'checked' : '' }}>
                    <span class="ui-focus-ring tw:flex tw:w-full tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:justify-center tw:px-3 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant tw:transition-colors tw:hover:bg-surface-container tw:hover:text-on-surface tw:peer-checked:bg-primary tw:peer-checked:text-primary-foreground tw:peer-checked:hover:bg-[var(--ui-primary-hover)] tw:peer-checked:hover:text-primary-foreground tw:peer-focus-visible:outline tw:peer-focus-visible:outline-2 tw:peer-focus-visible:outline-primary">{{ __('purchasing.copy.yearly') }}</span>
                </label>
            </div>
        </fieldset>

        {{-- Mission 07 (decisions 17-18) & R6: shape-driven key dimension, exact or inclusive range. --}}
        <fieldset class="tw:m-0 tw:min-w-0 tw:border-0 tw:p-0 tw:md:col-span-2 tw:xl:col-span-10" id="historicalKeyDimension"
                  data-label-flat="{{ $keyLabels['Flat'] }}"
                  data-label-round="{{ $keyLabels['Round'] }}"
                  data-label-hollow="{{ $keyLabels['Hollow'] }}"
                  data-label-mixed="{{ __($pca.'.key_dimension_mixed') }}"
                  data-hint-default="{{ __($pca.'.key_hint') }}"
                  data-hint-mixed="{{ __($pca.'.key_dimension_mixed_hint') }}"
                  @if($keyMode === 'none' && $selectedMaterialsList !== []) hidden @endif>
            <legend class="ui-label tw:mb-1 tw:text-ui-xs tw:font-semibold tw:text-on-surface" id="historicalKeyDimensionLabel">
                {{ $keyMode === 'mixed' ? __($pca.'.key_dimension_mixed') : ($keyLabels[$selectedShape ?? ''] ?? $keyLabels['Flat']) }}
            </legend>
            <div class="tw:flex tw:flex-wrap tw:items-end tw:gap-2">
                {{-- Recorded values write into key_min/key_max; this control is never submitted. --}}
                <div class="tw:min-w-44">
                    <x-ui.searchable-select
                        id="historicalKeyOption"
                        :label="__($pca.'.key_options')"
                        label-class="ui-label tw:mb-0 tw:text-ui-xs tw:text-on-surface-variant"
                        size="sm"
                        :allow-custom="true"
                        :custom-option-label="__($pca.'.use_custom_dimension')"
                        :placeholder="__($pca.'.key_option_all')"
                        :show-sublabel-on-trigger="false"
                        :value="$selectedKeyOptionValue"
                        :options="$keySelectOptions"
                        :disabled="$keyOptionDisabled"
                        :select-attributes="[
                            'data-label-all' => __($pca.'.key_option_all'),
                            'data-label-custom' => __($pca.'.key_option_custom'),
                            'data-label-none' => __($pca.'.key_option_none'),
                        ]"
                        class="tw:gap-1"
                    />
                </div>
                <div>
                    <label class="ui-label tw:mb-1 tw:text-ui-xs tw:text-on-surface-variant" for="historicalKeyMin">{{ __('purchasing.comparison_analytics.key_from') }}</label>
                    <input type="number" step="0.0001" min="0" name="key_min" id="historicalKeyMin" aria-describedby="historicalKeyHint" class="ui-input ui-input--sm tw:min-h-[var(--ui-control-height-sm)] historical-filter-input" value="{{ $keyDimension['min'] ?? '' }}" @disabled($keyRangeDisabled)>
                </div>
                <div>
                    <label class="ui-label tw:mb-1 tw:text-ui-xs tw:text-on-surface-variant" for="historicalKeyMax">{{ __('purchasing.comparison_analytics.key_to') }}</label>
                    <input type="number" step="0.0001" min="0" name="key_max" id="historicalKeyMax" aria-describedby="historicalKeyHint" class="ui-input ui-input--sm tw:min-h-[var(--ui-control-height-sm)] historical-filter-input" value="{{ $keyDimension['max'] ?? '' }}" @disabled($keyRangeDisabled)>
                </div>
                <p id="historicalKeyHint" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ $keyMode === 'mixed' ? __($pca.'.key_dimension_mixed_hint') : __($pca.'.key_hint') }}</p>
            </div>
        </fieldset>

        {{-- Second row, after the filters it applies: the first row's 12 columns are full. --}}
        <div class="tw:min-w-0 tw:flex tw:md:col-span-2 tw:xl:col-span-2 tw:xl:col-start-11">
            <x-ui.button type="submit" size="sm" class="tw:w-full tw:justify-center">
                <x-slot:leading><x-ui.icon name="search" size="sm" /></x-slot:leading>
                {{ __('purchasing.copy.apply_filters') }}
            </x-ui.button>
        </div>
    </form>
</x-ui.toolbar>

<p id="historicalResultsStatus" class="tw:sr-only" aria-live="polite" role="status"></p>
<div id="historicalResults" class="tw:grid tw:gap-4" aria-busy="false">
    {{-- Permanent results shell toggled via tw:hidden so interactive export/chart controls never detach on AJAX reload. --}}
    <div id="historicalDataWrapper" class="tw:grid tw:gap-4 {{ $chartData ? '' : 'tw:hidden' }}">
        <section class="tw:overflow-hidden tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface" aria-labelledby="historicalChartTitle">
            <header class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:px-4 tw:py-3">
                <h2 class="tw:m-0 tw:flex tw:items-center tw:gap-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface" id="historicalChartTitle">
                    <x-ui.icon name="chart-no-axes-combined" class="tw:text-primary tw:shrink-0" />
                    <span id="historicalChartTitleText">{{ __('common.final_review.price_trend', ['material' => $chartTitleMaterial, 'supplier' => ($payload['supplierName'] ?? null) ?: __('purchasing.comparison_analytics.all_suppliers')]) }}</span>
                </h2>
{!! $historicalChartControls !!}
            </header>
            <div class="tw:p-4">
{!! $historicalChartFrame !!}
            </div>
        </section>

        {{-- R4 KPI Summary: 4 peer cells for single material; per-material comparison table for 2+ materials. --}}
        <div id="historicalSummary" aria-label="{{ __('purchasing.copy.historical_price_summary') }}">
            <section
                id="historicalSingleSummary"
                class="tw:grid tw:overflow-hidden tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:sm:grid-cols-2 tw:xl:grid-cols-4 tw:divide-y tw:sm:divide-y-0 tw:sm:divide-x tw:divide-outline-variant {{ ($summary['is_multi'] ?? false) ? 'tw:hidden' : '' }}"
            >
                <div class="tw:p-4">
                    <div class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-on-surface-variant">{{ __($pca.'.best_price') }}</div>
                    <div class="ui-tabular-nums tw:mt-1 tw:text-ui-2xl tw:font-semibold tw:text-success" id="historicalBestPriceValue">
                        {{ ($summary['best'] ?? null) !== null ? $currency.' '.$formatPrice($summary['best'], 4) : '-' }}
                    </div>
                    <div class="tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums" id="historicalBestBasis">
                        {{ __($pca.'.history_basis', ['pos' => $summary['po_count'] ?? 0, 'kg' => $formatNumber($summary['total_kg'] ?? 0)]) }}
                    </div>
                </div>
                <div class="tw:p-4">
                    <div class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-on-surface-variant">{{ __($pca.'.weighted_average') }}</div>
                    <div class="ui-tabular-nums tw:mt-1 tw:text-ui-2xl tw:font-semibold tw:text-primary" id="historicalWeightedAverage">
                        {{ ($summary['weighted_average'] ?? null) !== null ? $currency.' '.$formatPrice($summary['weighted_average'], 4) : '-' }}
                    </div>
                    <div class="tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums" id="historicalWeightedBasis">
                        {{ __('purchasing.copy.highest_price') }}: {{ ($summary['highest'] ?? null) !== null ? $currency.' '.$formatPrice($summary['highest'], 4) : '-' }}
                    </div>
                    <div class="tw:mt-0.5 tw:text-ui-xs tw:text-warning {{ ($summary['excluded']['lines'] ?? 0) > 0 ? '' : 'tw:hidden' }}" id="historicalExcludedNote">
                        {{ ($summary['excluded']['lines'] ?? 0) > 0 ? __($pca.'.excluded_note', ['lines' => $summary['excluded']['lines'], 'kg' => $formatNumber($summary['excluded']['kg']), 'currencies' => implode(', ', $summary['excluded']['currencies'])]) : '' }}
                    </div>
                </div>
                <div class="tw:p-4">
                    <div class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-on-surface-variant">{{ __('purchasing.copy.average_change_per_period') }}</div>
                    <div class="ui-tabular-nums tw:mt-1 tw:text-ui-2xl tw:font-semibold {{ ($summary['average_change_pct'] ?? null) > 0 ? 'tw:text-error' : ((($summary['average_change_pct'] ?? null) < 0) ? 'tw:text-success' : 'tw:text-on-surface-variant') }}" id="averageChangeValue">
                        {{ $formatPct($summary['average_change_pct'] ?? null) }}
                    </div>
                </div>
                <div class="tw:p-4">
                    <div class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-on-surface-variant">{{ __('purchasing.copy.total_change_initial_to_latest') }}</div>
                    <div class="ui-tabular-nums tw:mt-1 tw:text-ui-2xl tw:font-semibold {{ ($summary['total_change_pct'] ?? null) > 0 ? 'tw:text-error' : ((($summary['total_change_pct'] ?? null) < 0) ? 'tw:text-success' : 'tw:text-on-surface-variant') }}" id="totalChangeValue">
                        {{ $formatPct($summary['total_change_pct'] ?? null) }}
                    </div>
                </div>
            </section>

            <section
                id="historicalMultiSummary"
                class="tw:grid tw:min-w-0 {{ ($summary['is_multi'] ?? false) ? '' : 'tw:hidden' }}"
                aria-labelledby="historicalMultiSummaryGrid-title"
            >
                {{-- One row per selected material; refreshed from the JSON payload (summaryGrid) without a page reload. --}}
                <x-ui.ag-grid
                    id="historicalMultiSummaryGrid"
                    variant="detail"
                    mode="local"
                    record-dialog
                    :title="__($pca.'.per_material_summary')"
                    :columns="$historicalGrids['summary']['columns']"
                    :initial-rows="$historicalGrids['summary']['rows']"
                    :local-total="$historicalGrids['summary']['total']"
                    :local-truncated="$historicalGrids['summary']['truncated']"
                    :selectable="false"
                    :qbe-open="false"
                    height="auto"
                />
                <div class="tw:border-t tw:border-outline-variant tw:px-4 tw:py-2 tw:text-ui-xs tw:text-warning {{ ($summary['excluded']['lines'] ?? 0) > 0 ? '' : 'tw:hidden' }}" id="historicalMultiExcludedNote">
                    {{ ($summary['excluded']['lines'] ?? 0) > 0 ? __($pca.'.excluded_note', ['lines' => $summary['excluded']['lines'], 'kg' => $formatNumber($summary['excluded']['kg']), 'currencies' => implode(', ', $summary['excluded']['currencies'])]) : '' }}
                </div>
            </section>
        </div>

{!! $historicalSupporting !!}

{!! $historicalExportModal !!}
    </div>

{!! $historicalStates !!}
</div>
@endif

{{-- Company-Wide Reference Price details: opened from the supporting grid References menu (no extra table on the page). --}}
@include('purchasing.comparison._company_reference_panel', [
    'benchmarks' => $companyReferenceBenchmarks ?? [],
    'currency' => $currency,
    'regionalFormatter' => $regionalFormatter ?? null,
    'prMode' => false,
    'dialog' => true,
])

@php
    $selectedMaterialsConfig = array_values(array_map(fn (array $m) => [
        'key' => $m['key'] ?? \App\Services\Pricing\HistoricalPriceQueryService::encodeMaterialKey($m['name'], $m['shape'] ?? null),
        'name' => $m['name'],
        'shape' => $m['shape'] ?? null,
        'label' => $m['label'] ?? $m['name'],
    ], $selectedMaterialsList));
    $supportingFilterLabelsConfig = [
        'sortPoDateDesc' => __($pca.'.sort_po_date_desc'),
        'sortPoDateAsc' => __($pca.'.sort_po_date_asc'),
        'sortAnnouncementTemplate' => __($pca.'.sorted_po_date_announcement'),
        'sortPoDateCommand' => __($pca.'.sort_po_date_command', ['direction' => ':direction']),
        'companyRefShown' => __($pca.'.company_ref_shown'),
        'companyRefHidden' => __($pca.'.company_ref_hidden'),
    ];
@endphp
<script id="historicalConfig" type="application/json">
{
    "chartData": @json($chartData),
    "summary": @json($summary),
    "currency": @json($currency),
    "periodView": @json($periodView),
    "sortDir": @json($poDateSortDir),
    "tablePagination": @json($tablePagination),
    "range": @json($range),
    "monthlyRangeOptions": @json($monthlyRangeOptions),
    "yearlyRangeOptions": @json($yearlyRangeOptions),
    "selectedSupplierId": @json($selectedSupplierId),
    "selectedMaterialName": @json($selectedMaterialName),
    "selectedMaterialKeys": @json($selectedMaterialKeys),
    "selectedMaterials": @json($selectedMaterialsConfig),
    "supportingFilterLabels": @json($supportingFilterLabelsConfig),
    "supplierName": @json($payload['supplierName'] ?? ''),
    "maxMaterials": @json(\App\Services\Pricing\HistoricalPriceQueryService::MAX_MULTI_MATERIALS),
    "materialsUrl": @json(route('purchasing.comparison.historical.materials')),
    "historicalDataUrl": @json(route('purchasing.comparison.historical'))
}
</script>
@endif

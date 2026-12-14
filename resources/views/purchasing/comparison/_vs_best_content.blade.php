@php
    // Mission 07: amounts are in the selected analysis currency (IDR keeps the Rupiah format).
    $formatRupiah = fn ($value) => $value === null ? '-' : ($currency === 'IDR'
        ? 'Rp ' . (isset($regionalFormatter) ? $regionalFormatter->number(number_format($value, 0, ',', '.'), 'indonesian') : number_format($value, 0, ',', '.'))
        : $currency . ' ' . (isset($regionalFormatter) ? $regionalFormatter->groupedDecimal($value, 4, 'indonesian') : \App\Support\NumberFormat::maxDecimals($value, 4)));
    $formatNumber = fn ($value, $decimals = 1) => $value !== null ? (isset($regionalFormatter) ? $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($value, $decimals), 'decimal') : \App\Support\NumberFormat::maxDecimals($value, $decimals)) : '-';
@endphp

{{-- Filter Toolbar --}}
@php
    $isFlushVsBest = \App\Support\Ui\Surface::flush();
    $vsBestRawSearch = request()->query('search');
    $vsBestInitialSearch = is_string($vsBestRawSearch) ? trim($vsBestRawSearch) : '';
    $vsBestMaterialOptions = collect([
        ['value' => '', 'label' => __('purchasing.copy.all_material'), 'dataset' => ['material-name' => '', 'shape' => '']],
    ])->merge(
        collect($vsBestMaterials)->map(fn ($option) => [
            'value' => $option['name'].'|'.($option['shape'] ?? ''),
            'label' => $option['label'],
            'dataset' => [
                'material-name' => (string) $option['name'],
                'shape' => (string) ($option['shape'] ?? ''),
            ],
        ])
    )->values()->all();
    $selectedVsBestValue = $selectedVsBestMaterial
        ? $selectedVsBestMaterial['name'].'|'.($selectedVsBestMaterial['shape'] ?? '')
        : '';
    $vsBestResetUrl = route('purchasing.comparison.vs-best', array_filter(['pr_id' => request()->query('pr_id'), 'currency' => request()->query('currency')], 'is_string'));
    if (\App\Support\WorkspaceShell::enabled() && auth()->check() && \App\Support\WorkspaceShell::originatedFromEmbed(request())) {
        $vsBestResetUrl = \App\Support\WorkspaceShell::appendEmbedParam($vsBestResetUrl);
    }
@endphp
@php
    $vsBestInitialExtraParams = array_filter([
        'date_from' => $dateFromInput,
        'date_to' => $dateToInput,
        'currency' => $currency,
        'material_name' => $selectedVsBestMaterial['name'] ?? null,
        'shape' => $selectedVsBestMaterial['shape'] ?? null,
    ], static fn ($value): bool => $value !== null && $value !== '');
@endphp

@if($isFlushVsBest)
@php
    // Period zoom (Infor LN): picked Purchasing periods become the month range in date_from/date_to (Y-m).
    $vsBestMonthLabel = static function ($value): ?string {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}$/', $value) !== 1) {
            return null;
        }

        return \Carbon\CarbonImmutable::createFromFormat('!Y-m', $value)->locale(app()->getLocale())->translatedFormat('M Y');
    };
    $vsBestFromLabel = $vsBestMonthLabel($dateFromInput);
    $vsBestToLabel = $vsBestMonthLabel($dateToInput);
    $vsBestPeriodLabel = $vsBestFromLabel !== null && $vsBestToLabel !== null
        ? ($vsBestFromLabel === $vsBestToLabel ? $vsBestFromLabel : $vsBestFromLabel.' – '.$vsBestToLabel)
        : '';
@endphp
<x-purchasing.comparison-toolbar active="vs-best" :title="__('purchasing.copy.current_vs_best_price')" />
<x-ui.workbench-360
    id="vsBestWorkbench360"
    :company-bar="false"
    :default-ratio="22"
    :min-ratio="15"
    :max-ratio="58"
    grid-id="vsBestTable"
    :splitter-label="__('purchasing.comparison_analytics.resize_panes')"
    class="ui-comparison-workbench"
>
    <x-slot:context>
        @include('purchasing.comparison._evaluation_header', ['evaluation' => $evaluation, 'route' => 'purchasing.comparison.vs-best'])
    </x-slot:context>
    <x-slot:overview>
        <div class="ui-workbench360__left">
            <h2 class="tw:sr-only">{{ __('purchasing.comparison_analytics.filter_heading') }}</h2>
            <search aria-label="{{ __('purchasing.comparison_analytics.benchmark_search_region') }}">
                <form method="GET" action="{{ route('purchasing.comparison.vs-best') }}" class="ui-workbench360__filter-grid" id="vsBestFilterForm" data-server-tabs-form>
                    <input type="hidden" name="currency" value="{{ $currency }}">
                    <div class="ui-workbench360__filter-fields">
                        <div class="ui-workbench360__field">
                            <label for="vsBestTableSearch" class="ui-workbench360__field-label">{{ __('purchasing.comparison_analytics.benchmark_search_heading') }}</label>
                            <div class="ui-workbench360__field-control">
                                <div class="ui-vs-best-search ui-workbench360__control--md">
                                    <x-ui.icon name="search" size="sm" class="ui-vs-best-search__icon" aria-hidden="true" />
                                    <input
                                        type="search"
                                        id="vsBestTableSearch"
                                        name="search"
                                        value="{{ $vsBestInitialSearch }}"
                                        class="ui-input ui-input--sm ui-vs-best-search__input"
                                        placeholder="{{ __('purchasing.comparison_analytics.benchmark_search_placeholder') }}"
                                        aria-description="{{ __('purchasing.comparison_analytics.benchmark_search_label') }}"
                                        autocomplete="off"
                                        autocorrect="off"
                                        autocapitalize="none"
                                        spellcheck="false"
                                        enterkeyhint="search"
                                    >
                                    <button
                                        type="button"
                                        id="vsBestTableSearchClear"
                                        class="ui-vs-best-search__clear ui-focus-ring"
                                        aria-label="{{ __('purchasing.comparison_analytics.clear_search') }}"
                                        @if($vsBestInitialSearch === '') hidden @endif
                                    >
                                        <x-ui.icon name="x" size="xs" />
                                    </button>
                                </div>
                            </div>
                        </div>
                        <div class="ui-workbench360__field">
                            <label for="vsBestPeriodDisplay" class="ui-workbench360__field-label">{{ __('purchasing.comparison_analytics.benchmark_period_label') }}</label>
                            <div class="ui-workbench360__field-control">
                                {{-- Zoom field: the lookup lists Purchasing periods; picks set date_from/date_to (comparison-flush.js). --}}
                                <span
                                    id="vsBestMonthRange"
                                    class="ui-comparison-zoom ui-workbench360__control--md"
                                    data-vs-best-period
                                    data-label-all="{{ __('purchasing.copy.all_periods') }}"
                                >
                                    <input
                                        type="text"
                                        id="vsBestPeriodDisplay"
                                        class="ui-input ui-input--sm ui-comparison-zoom__input"
                                        value="{{ $vsBestPeriodLabel }}"
                                        placeholder="{{ __('purchasing.copy.all_periods') }}"
                                        title="{{ $vsBestPeriodLabel }}"
                                        readonly
                                        data-vs-best-period-display
                                    >
                                    <input type="hidden" name="date_from" id="vsBestDateFrom" value="{{ $dateFromInput }}">
                                    <input type="hidden" name="date_to" id="vsBestDateTo" value="{{ $dateToInput }}">
                                    <select id="vsBestPeriodSelect" multiple hidden aria-hidden="true" tabindex="-1"></select>
                                    <x-ui.browse-proxy entity="periods" for="#vsBestPeriodSelect" multiple />
                                </span>
                            </div>
                        </div>
                        {{-- PUR-05: material filter applied through AJAX; the date form still submits normally. --}}
                        <div class="ui-workbench360__field">
                            <span class="ui-workbench360__field-label" aria-hidden="true">{{ __('purchasing.comparison_analytics.material_filter') }}</span>
                            <div class="ui-workbench360__field-control">
                                {{-- Zoom inside the field: a pick sets the select, whose change runs the existing AJAX filter. --}}
                                <div class="ui-comparison-zoom ui-workbench360__control--md">
                                <x-ui.searchable-select
                                    id="vsBestMaterialSelect"
                                    :label="__('purchasing.comparison_analytics.material_filter')"
                                    label-class="tw:sr-only"
                                    size="sm"
                                    :placeholder="__('purchasing.copy.all_material')"
                                    :show-sublabel-on-trigger="false"
                                    :value="$selectedVsBestValue"
                                    :options="$vsBestMaterialOptions"
                                />
                                <x-ui.browse-proxy entity="vs_best_materials" for="#vsBestMaterialSelect" />
                                </div>
                            </div>
                        </div>
                        @if($vsBestMaterialIgnored)
                            <p class="ui-comparison-context__note" role="status">{{ __('purchasing.comparison_analytics.filter_ignored') }}</p>
                        @endif
                    </div>
                    <div class="ui-workbench360__filter-actions">
                        <x-ui.button type="submit" variant="primary" size="sm" class="tw:w-full tw:justify-center tw:whitespace-nowrap">
                            <x-ui.icon name="list-filter" size="sm" aria-hidden="true" />
                            <span>{{ __('purchasing.copy.apply') }}</span>
                        </x-ui.button>
                        <x-ui.button :href="$vsBestResetUrl" variant="outline" size="sm" class="tw:w-full tw:justify-center tw:whitespace-nowrap" data-server-tabs-reset>
                            <x-ui.icon name="rotate-ccw" size="sm" aria-hidden="true" />
                            <span>{{ __('purchasing.copy.reset') }}</span>
                        </x-ui.button>
                    </div>
                </form>
            </search>
        </div>

        <div class="ui-workbench360__left">
            <h2 class="tw:sr-only">{{ __('purchasing.comparison_analytics.overview_heading') }}</h2>
            <div class="ui-workbench360__kpis ui-comparison-kpis" role="region" aria-label="{{ __('purchasing.copy.historical_benchmark_summary') }}">
                <div class="ui-workbench360__kpi-tile">
                    <span class="ui-comparison-kpi-value ui-tabular-nums tw:text-on-surface" id="vsBestTotalRows">{{ $summary['total_rows'] }}</span>
                    <span class="ui-workbench360__kpi-label">{{ __('purchasing.copy.total_compared_data') }}</span>
                </div>
                <div class="ui-workbench360__kpi-tile">
                    <span class="ui-comparison-kpi-value ui-tabular-nums tw:text-on-surface" id="vsBestCompetitiveCount">{{ $summary['competitive_count'] }}</span>
                    <span class="ui-workbench360__kpi-label">{{ __('purchasing.copy.competitive_safe') }}</span>
                </div>
                <div class="ui-workbench360__kpi-tile">
                    <span class="ui-comparison-kpi-value ui-tabular-nums tw:text-on-surface" id="vsBestAboveCount">{{ $summary['above_count'] }}</span>
                    <span class="ui-workbench360__kpi-label">{{ __('purchasing.copy.above_history') }}</span>
                </div>
                <div class="ui-workbench360__kpi-tile">
                    <span class="ui-comparison-kpi-value ui-tabular-nums tw:text-on-surface" id="vsBestPotentialTotal">{{ $formatRupiah($summary['total_potential_difference_idr']) }}</span>
                    <span class="ui-workbench360__kpi-label">{{ __('purchasing.copy.potential_total_difference') }}</span>
                </div>
            </div>
        </div>
    </x-slot:overview>

    <x-ui.ag-grid
        id="vsBestTable"
        variant="detail"
        mode="records"
        drill-action="detail"
        record-dialog
        command-bar
        height="clamp(24rem, 58dvh, 46rem)"
        table-key="purchasing.comparison.vs_best"
        :title="__('purchasing.copy.price_benchmark_details')"
        :description="__('purchasing.copy.server_side_results_are_ordered_by_the_largest_potential_difference')"
        :data-url="route('purchasing.comparison.vs-best.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$vsBestInitialSearch"
        :initial-extra-params="$vsBestInitialExtraParams"
    />
</x-ui.workbench-360>
@else
@include('purchasing.comparison._evaluation_header', ['evaluation' => $evaluation, 'route' => 'purchasing.comparison.vs-best'])

<x-ui.toolbar class="tw:mb-0">
    <x-slot:filters>
        <search class="tw:block tw:w-full" aria-label="{{ __('purchasing.comparison_analytics.benchmark_search_region') }}">
            <form method="GET" action="{{ route('purchasing.comparison.vs-best') }}" class="ui-vs-best-filter-grid" id="vsBestFilterForm" data-server-tabs-form>
                <input type="hidden" name="currency" value="{{ $currency }}">

                <div class="ui-vs-best-filter-grid__field ui-vs-best-filter-grid__search">
                    <label for="vsBestTableSearch" class="ui-label tw:mb-0 tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ __('purchasing.comparison_analytics.benchmark_search_heading') }}</label>
                    <div class="ui-vs-best-search">
                        <x-ui.icon name="search" size="sm" class="ui-vs-best-search__icon" aria-hidden="true" />
                        <input
                            type="search"
                            id="vsBestTableSearch"
                            name="search"
                            value="{{ $vsBestInitialSearch }}"
                            class="ui-input ui-input--sm ui-vs-best-search__input"
                            placeholder="{{ __('purchasing.comparison_analytics.benchmark_search_placeholder') }}"
                            aria-description="{{ __('purchasing.comparison_analytics.benchmark_search_label') }}"
                            autocomplete="off"
                            autocorrect="off"
                            autocapitalize="none"
                            spellcheck="false"
                            enterkeyhint="search"
                        >
                        <button
                            type="button"
                            id="vsBestTableSearchClear"
                            class="ui-vs-best-search__clear ui-focus-ring"
                            aria-label="{{ __('purchasing.comparison_analytics.clear_search') }}"
                            @if($vsBestInitialSearch === '') hidden @endif
                        >
                            <x-ui.icon name="x" size="xs" />
                        </button>
                    </div>
                </div>

                <div class="ui-vs-best-filter-grid__field">
                    <span class="ui-label tw:mb-0 tw:text-ui-xs tw:font-semibold tw:text-on-surface" aria-hidden="true">{{ __('purchasing.comparison_analytics.benchmark_period_label') }}</span>
                    <x-ui.date-range-picker
                        id="vsBestMonthRange"
                        granularity="month"
                        start-name="date_from"
                        start-id="vsBestDateFrom"
                        :start-label="__('purchasing.copy.from_month')"
                        :start-value="$dateFromInput"
                        end-name="date_to"
                        end-id="vsBestDateTo"
                        :end-label="__('purchasing.copy.to_month')"
                        :end-value="$dateToInput"
                        compact
                        class="ui-date-range-picker--single-line"
                    />
                </div>

                {{-- PUR-05: material filter applied through AJAX; the date form still submits normally. --}}
                <div class="ui-vs-best-filter-grid__field">
                    <x-ui.searchable-select
                        id="vsBestMaterialSelect"
                        :label="__('purchasing.comparison_analytics.material_filter')"
                        label-class="ui-label tw:mb-0 tw:text-ui-xs tw:font-semibold tw:text-on-surface"
                        size="sm"
                        :placeholder="__('purchasing.copy.all_material')"
                        :show-sublabel-on-trigger="false"
                        :value="$selectedVsBestValue"
                        :options="$vsBestMaterialOptions"
                        class="tw:gap-1"
                    />
                </div>

                <div class="ui-vs-best-filter-grid__actions">
                    <x-ui.button type="submit" variant="primary" size="sm" data-calendar-native-submit>
                        <x-ui.icon name="filter" size="sm" />
                        <span>{{ __('purchasing.copy.apply') }}</span>
                    </x-ui.button>
                    <x-ui.button :href="$vsBestResetUrl" variant="ghost" size="sm" data-server-tab data-tab-name="vs-best">
                        <x-ui.icon name="rotate-ccw" size="sm" />
                        <span>{{ __('purchasing.copy.reset') }}</span>
                    </x-ui.button>
                </div>
            </form>
        </search>
    </x-slot:filters>
</x-ui.toolbar>
@if($vsBestMaterialIgnored)
    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" role="status">{{ __('purchasing.comparison_analytics.filter_ignored') }}</p>
@endif

{{-- Summary Metrics Strip --}}
<div class="tw:grid tw:gap-px tw:overflow-hidden tw:rounded-ui-md tw:border tw:border-outline tw:bg-outline-variant tw:shadow-ui-surface tw:sm:grid-cols-2 tw:xl:grid-cols-4" aria-label="{{ __('purchasing.copy.historical_benchmark_summary') }}">
    <x-ui.metric-card flat :label="__('purchasing.copy.total_compared_data')" :value="$summary['total_rows']" icon="list-check" tone="neutral" value-id="vsBestTotalRows" />
    <x-ui.metric-card flat :label="__('purchasing.copy.competitive_safe')" :value="$summary['competitive_count']" icon="shield-check" tone="success" value-id="vsBestCompetitiveCount" />
    <x-ui.metric-card flat :label="__('purchasing.copy.above_history')" :value="$summary['above_count']" icon="trending-up" tone="{{ $summary['above_count'] > 0 ? 'warning' : 'neutral' }}" value-id="vsBestAboveCount" />
    <x-ui.metric-card flat :label="__('purchasing.copy.potential_total_difference')" :value="$formatRupiah($summary['total_potential_difference_idr'])" icon="banknote" tone="primary" value-id="vsBestPotentialTotal" />
</div>


<x-ui.ag-grid
    id="vsBestTable"
    variant="detail"
    mode="records"
    drill-action="detail"
    record-dialog
    height="clamp(26rem, 62dvh, 48rem)"
    table-key="purchasing.comparison.vs_best"
    :title="__('purchasing.copy.price_benchmark_details')"
    :description="__('purchasing.copy.server_side_results_are_ordered_by_the_largest_potential_difference')"
    :data-url="route('purchasing.comparison.vs-best.grid-data')"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :columns="$gridColumns"
    :page-size="$pageSize"
    :initial-search="$vsBestInitialSearch"
    :initial-extra-params="$vsBestInitialExtraParams"
/>
@endif

<script id="vsBestConfig" type="application/json">
{
    "summaryFallback": @json($summary),
    "currency": @json($currency),
    "filterParams": {
        "date_from": @json($dateFromInput),
        "date_to": @json($dateToInput),
        "currency": @json($currency),
        "material_name": @json($selectedVsBestMaterial['name'] ?? null),
        "shape": @json($selectedVsBestMaterial['shape'] ?? null)
    },
    "tableDataUrl": @json(route('purchasing.comparison.vs-best.grid-data'))
}
</script>

@extends('layouts.app')

@section('title', __('scorecard.dashboard_title'))
@section('page-title', __('scorecard.dashboard_title'))

@section('content')
@php
    $indexRoute = $routePrefix.'.supplier-scorecards.index';
    $showRoute = $routePrefix.'.supplier-scorecards.show';
    $exportRoute = $routePrefix.'.supplier-scorecards.export';
    $analyticsOverviewUrl = route($routePrefix.'.analytics.scorecards.overview', array_filter([
        'period' => $period->months,
        'grade' => in_array($gradeFilter, ['A', 'B', 'C'], true) ? $gradeFilter : null,
    ], static fn ($v): bool => $v !== null && $v !== ''));
    $formulaVersion = (string) config('analytics.scorecard.formula_version', 'scorecard-v2.0');
    $scorecardAnalyticsI18n = array_merge(__('charts.scorecard'), __('charts.legend'), [
        'kpi_price' => __('scorecard.kpis.price'),
        'kpi_quality' => __('scorecard.kpis.quality'),
        'kpi_delivery' => __('scorecard.kpis.delivery'),
        'kpi_quantity' => __('scorecard.kpis.quantity'),
        'kpi_after_sales' => __('scorecard.kpis.after_sales'),
        'kpi_legality' => __('scorecard.kpis.legality'),
    ]);
    $exportParams = array_filter([
        'period' => $period->months,
        'grade' => $gradeFilter,
        'search' => $search !== '' ? $search : null,
    ], static fn ($v): bool => $v !== null && $v !== '');
@endphp

<div class="tw:grid tw:gap-4">
    <x-ui.page-header
        :title="__('scorecard.dashboard_title')"
        :eyebrow="__('scorecard.dashboard_eyebrow')"
        :description="__('scorecard.dashboard_description')"
        :breadcrumbs="[
            __('purchasing.breadcrumbs.dashboard') => route($routePrefix.'.dashboard'),
            __('scorecard.dashboard_title') => null,
        ]"
    >
        <x-slot:actions>
            <x-ui.button
                :href="route($exportRoute, $exportParams)"
                variant="outline"
                size="sm"
                data-async-export
                data-export-source-singular="{{ __('scorecard.export.source_singular') }}"
                data-export-source-plural="{{ __('scorecard.export.source_plural') }}"
                data-export-source-count="{{ $scorecards->total() }}"
                data-export-filtered="{{ ($gradeFilter !== null || $search !== '') ? 'true' : 'false' }}"
                data-export-row-label="{{ __('scorecard.export.row_label') }}"
                data-export-row-explanation="{{ __('scorecard.export.row_explanation') }}"
            >
                <x-ui.icon name="file-spreadsheet" size="sm" />
                <span>{{ __('scorecard.export.button') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Summary Metrics Strip --}}
    <div class="{{ \App\Support\Ui\Surface::flush() ? 'ui-surface--flush ui-flush-edge tw:grid tw:gap-px tw:bg-outline-variant tw:sm:grid-cols-3 tw:lg:grid-cols-6' : 'tw:grid tw:gap-px tw:overflow-hidden tw:rounded-ui-md tw:border tw:border-outline tw:bg-outline-variant tw:shadow-ui-surface tw:sm:grid-cols-3 tw:lg:grid-cols-6' }}">
        <x-ui.metric-card flat :label="__('scorecard.dashboard.total_suppliers')" :value="$regionalFormatter->number((string) $totalSuppliers, 'plain')" icon="building-2" tone="neutral" :href="route($indexRoute, ['period' => $period->months])" />
        <x-ui.metric-card flat :label="__('scorecard.dashboard.grade_a')" :value="$regionalFormatter->number((string) ($gradeCounts['A'] ?? 0), 'plain')" icon="award" tone="success" :href="route($indexRoute, ['period' => $period->months, 'grade' => 'A'])" />
        <x-ui.metric-card flat :label="__('scorecard.dashboard.grade_b')" :value="$regionalFormatter->number((string) ($gradeCounts['B'] ?? 0), 'plain')" icon="shield-check" tone="warning" :href="route($indexRoute, ['period' => $period->months, 'grade' => 'B'])" />
        <x-ui.metric-card flat :label="__('scorecard.dashboard.grade_c')" :value="$regionalFormatter->number((string) ($gradeCounts['C'] ?? 0), 'plain')" icon="alert-triangle" tone="error" :href="route($indexRoute, ['period' => $period->months, 'grade' => 'C'])" />
        <x-ui.metric-card flat :label="__('scorecard.dashboard.grade_na')" :value="$regionalFormatter->number((string) ($gradeCounts['N/A'] ?? 0), 'plain')" icon="clock" tone="neutral" :href="route($indexRoute, ['period' => $period->months, 'grade' => 'N/A'])" />
        <x-ui.metric-card flat :label="__('scorecard.dashboard.avg_score')" :value="$averageScoreDisplay ?? __('scorecard.grade_na')" icon="gauge" tone="primary" />
    </div>

    {{-- Period & Filter Toolbar --}}
    <x-ui.card>
        <form method="GET" action="{{ route($indexRoute) }}" class="tw:flex tw:flex-wrap tw:items-end tw:justify-between tw:gap-3">
            <div class="tw:flex tw:flex-wrap tw:items-end tw:gap-3">
                <div>
                    <span class="ui-label tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('scorecard.period_label') }}</span>
                    <div class="ui-scorecard__period-group" role="group" aria-label="{{ __('scorecard.period_label') }}">
                        @foreach(\App\Data\Scorecard\ScorecardPeriod::ALLOWED_MONTHS as $monthsOption)
                            <a
                                href="{{ route($indexRoute, array_filter(['period' => $monthsOption, 'grade' => $gradeFilter, 'search' => $search !== '' ? $search : null])) }}"
                                class="ui-scorecard__period-link ui-focus-ring ui-tabular-nums"
                                @if($period->months === $monthsOption) aria-current="true" @endif
                            >{{ __('scorecard.period_months', ['months' => $monthsOption]) }}</a>
                        @endforeach
                    </div>
                    <input type="hidden" name="period" value="{{ $period->months }}">
                </div>

                <div class="tw:min-w-[10rem]">
                    <label for="scorecardGradeFilter" class="ui-label tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('scorecard.dashboard.filter_grade') }}</label>
                    <select id="scorecardGradeFilter" name="grade" class="ui-select ui-select--sm">
                        <option value="">{{ __('scorecard.dashboard.all_grades') }}</option>
                        @foreach(['A', 'B', 'C', 'N/A'] as $g)
                            <option value="{{ $g }}" @selected($gradeFilter === $g)>{{ $g === 'N/A' ? __('scorecard.dashboard.grade_na') : __('scorecard.grade_badge', ['grade' => $g]) }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="tw:min-w-[15rem]">
                    <label for="scorecardSearchFilter" class="ui-label tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('scorecard.dashboard.search_label') }}</label>
                    <input
                        type="search"
                        id="scorecardSearchFilter"
                        name="search"
                        value="{{ $search }}"
                        class="ui-input ui-input--sm"
                        placeholder="{{ __('scorecard.dashboard.search_placeholder') }}"
                        maxlength="100"
                    >
                </div>
            </div>

            <div class="tw:flex tw:items-center tw:gap-2">
                <x-ui.button type="submit" variant="primary" size="sm">
                    <x-ui.icon name="filter" size="sm" />
                    <span>{{ __('scorecard.dashboard.apply_filter') }}</span>
                </x-ui.button>
                @if($gradeFilter !== null || $search !== '')
                    <x-ui.button :href="route($indexRoute, ['period' => $period->months])" variant="outline" size="sm">
                        <span>{{ __('scorecard.dashboard.reset_filter') }}</span>
                    </x-ui.button>
                @endif
            </div>
        </form>
        <p class="tw:m-0 tw:mt-2 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
            {{ __('scorecard.period_window', [
                'start' => $period->startDateWib->toDateString(),
                'end' => $period->endDateWib->toDateString(),
            ]) }}
        </p>
    </x-ui.card>

    {{-- Performance Analytics Visual Suite (C1, C2, C3, C8a) --}}
    <section aria-labelledby="scorecardAnalyticsHeading" class="tw:grid tw:gap-4" data-scorecard-analytics-root>
        <h2 class="tw:sr-only" id="scorecardAnalyticsHeading">{{ __('charts.scorecard.section_heading') }}</h2>
        <script type="application/json" data-scorecard-analytics-i18n>@json($scorecardAnalyticsI18n)</script>

        <x-ui.chart
            id="scorecardRankedChart"
            :label="__('charts.scorecard.ranked_title')"
            :title="__('charts.scorecard.ranked_title')"
            :subtitle="__('charts.scorecard.ranked_subtitle')"
            direction="higher"
            :formula-version="$formulaVersion"
            :methodology="__('charts.scorecard.ranked_methodology')"
            :analytics-endpoint="$analyticsOverviewUrl"
            analytics-kind="scorecard-ranked"
            export-filename="import-scorecard-ranking"
            :show-toolbar="true"
            :show-csv-export="true"
            :empty-message="__('charts.scorecard.empty_scorecard')"
            plot-class="tw:h-80"
        >
            <x-slot:toolbar>
                <button type="button" class="ui-chart-aa__tool-btn" data-scorecard-mode="ranked" aria-pressed="true">{{ __('charts.scorecard.mode_ranked') }}</button>
                <button type="button" class="ui-chart-aa__tool-btn" data-scorecard-mode="stacked" aria-pressed="false">{{ __('charts.scorecard.mode_stacked') }}</button>
                <button type="button" class="ui-chart-aa__tool-btn" data-scorecard-cap aria-pressed="false" hidden>{{ __('charts.scorecard.show_top_15') }}</button>
            </x-slot:toolbar>
            <x-slot:scope>{{ __('charts.scorecard.scope_summary', ['visible' => $totalSuppliers, 'total' => $totalSuppliers, 'rated' => $totalSuppliers - ($gradeCounts['N/A'] ?? 0)]) }}</x-slot:scope>
            <x-slot:table>
                <table class="ui-table tw:w-full tw:m-0">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('charts.scorecard.col_supplier') }}</th>
                            <th scope="col">{{ __('charts.scorecard.col_grade') }}</th>
                            <th scope="col">{{ __('charts.scorecard.col_total') }}</th>
                            <th scope="col">{{ __('charts.scorecard.col_pos') }}</th>
                            <th scope="col">{{ __('scorecard.kpis.price') }}</th>
                            <th scope="col">{{ __('scorecard.kpis.quality') }}</th>
                            <th scope="col">{{ __('scorecard.kpis.delivery') }}</th>
                            <th scope="col">{{ __('scorecard.kpis.quantity') }}</th>
                            <th scope="col">{{ __('scorecard.kpis.after_sales') }}</th>
                            <th scope="col">{{ __('scorecard.kpis.legality') }}</th>
                        </tr>
                    </thead>
                    <tbody data-adasi-chart-table-body></tbody>
                </table>
            </x-slot:table>
        </x-ui.chart>

        <div class="tw:grid tw:gap-4 tw:xl:grid-cols-2">
            <x-ui.chart
                id="scorecardParetoChart"
                :label="__('charts.scorecard.pareto_title')"
                :title="__('charts.scorecard.pareto_title')"
                :subtitle="__('charts.scorecard.pareto_subtitle')"
                direction="higher"
                :formula-version="$formulaVersion"
                :methodology="__('charts.scorecard.pareto_methodology')"
                :analytics-endpoint="$analyticsOverviewUrl"
                analytics-kind="scorecard-pareto"
                export-filename="import-scorecard-pareto"
                :deferred="true"
                :show-toolbar="true"
                :show-csv-export="true"
                :empty-message="__('charts.scorecard.empty_scatter')"
                plot-class="tw:h-80"
            >
                <x-slot:toolbar>
                    <button type="button" class="ui-chart-aa__tool-btn" data-scorecard-x-metric="price_score" aria-pressed="true">{{ __('charts.scorecard.x_price_score') }}</button>
                    <button type="button" class="ui-chart-aa__tool-btn" data-scorecard-x-metric="delivery_median_days" aria-pressed="false">{{ __('charts.scorecard.x_delivery_days') }}</button>
                    <button type="button" class="ui-chart-aa__tool-btn" data-scorecard-scale="log" aria-pressed="false" aria-disabled="true">{{ __('charts.scorecard.scale_log') }}</button>
                    <button type="button" class="ui-chart-aa__tool-btn" data-scorecard-trajectory aria-pressed="false">{{ __('charts.scorecard.trajectory_toggle') }}</button>
                </x-slot:toolbar>
                <x-slot:filters>
                    <label for="scorecardParetoHsFamily" class="tw:font-semibold tw:text-on-surface-variant">{{ __('charts.scorecard.hs_family_label') }}</label>
                    <select id="scorecardParetoHsFamily" class="ui-select ui-select--sm tw:max-w-[14rem]" data-scorecard-hs-family>
                        <option value="all">{{ __('charts.scorecard.all_hs_families') }}</option>
                    </select>
                </x-slot:filters>
                <x-slot:scope>{{ __('charts.scorecard.all_hs_families') }}</x-slot:scope>
                <x-slot:table>
                    <table class="ui-table tw:w-full tw:m-0">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('charts.scorecard.col_supplier') }}</th>
                                <th scope="col">{{ __('charts.scorecard.col_grade') }}</th>
                                <th scope="col">X</th>
                                <th scope="col">Y</th>
                                <th scope="col">{{ __('charts.scorecard.col_pos') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.status') }}</th>
                            </tr>
                        </thead>
                        <tbody data-adasi-chart-table-body></tbody>
                    </table>
                </x-slot:table>
            </x-ui.chart>

            <x-ui.chart
                id="scorecardWhiskerChart"
                :label="__('charts.scorecard.whisker_title')"
                :title="__('charts.scorecard.whisker_title')"
                :subtitle="__('charts.scorecard.whisker_subtitle')"
                direction="lower"
                :formula-version="$formulaVersion"
                :methodology="__('charts.scorecard.whisker_methodology')"
                :analytics-endpoint="$analyticsOverviewUrl"
                analytics-kind="scorecard-whisker"
                export-filename="import-scorecard-delivery-whisker"
                :deferred="true"
                :show-toolbar="true"
                :show-csv-export="true"
                :empty-message="__('charts.scorecard.empty_whisker')"
                plot-class="tw:h-80"
            >
                <x-slot:scope>{{ __('charts.scorecard.col_shipments') }}</x-slot:scope>
                <x-slot:table>
                    <table class="ui-table tw:w-full tw:m-0">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('charts.scorecard.col_supplier') }}</th>
                                <th scope="col">{{ __('charts.scorecard.col_shipments') }}</th>
                                <th scope="col">{{ __('charts.scorecard.col_median') }}</th>
                                <th scope="col">{{ __('charts.scorecard.col_iqr') }}</th>
                                <th scope="col">{{ __('charts.scorecard.col_range') }}</th>
                            </tr>
                        </thead>
                        <tbody data-adasi-chart-table-body></tbody>
                    </table>
                </x-slot:table>
            </x-ui.chart>
        </div>

        <x-ui.chart
            id="scorecardHeatmapMatrix"
            :label="__('charts.scorecard.heatmap_title')"
            :title="__('charts.scorecard.heatmap_title')"
            :subtitle="__('charts.scorecard.heatmap_subtitle')"
            direction="higher"
            :formula-version="$formulaVersion"
            :methodology="__('charts.scorecard.heatmap_methodology')"
            :analytics-endpoint="$analyticsOverviewUrl"
            analytics-kind="scorecard-heatmap"
            export-filename="import-scorecard-kpi-matrix"
            :deferred="true"
            :no-canvas="true"
            :hint="false"
            :auto-summary="false"
            :show-toolbar="true"
            :show-csv-export="true"
            :empty-message="__('charts.scorecard.empty_scorecard')"
        />

        <x-ui.chart
            id="scorecardHeadToHeadChart"
            :label="__('charts.scorecard.h2h_title')"
            :title="__('charts.scorecard.h2h_title')"
            :subtitle="__('charts.scorecard.h2h_subtitle')"
            direction="higher"
            :formula-version="$formulaVersion"
            :methodology="__('charts.scorecard.h2h_methodology')"
            :analytics-endpoint="$analyticsOverviewUrl"
            analytics-kind="scorecard-h2h"
            export-filename="import-scorecard-head-to-head"
            :deferred="true"
            :show-toolbar="true"
            :show-csv-export="true"
            :empty-message="__('charts.scorecard.h2h_empty')"
            plot-class="tw:h-64"
            data-h2h-endpoint="{{ route($routePrefix.'.analytics.scorecards.head-to-head', ['period' => $period->months]) }}"
        >
            <x-slot:toolbar>
                <button type="button" class="ui-chart-aa__tool-btn" data-h2h-mode="diverging" aria-pressed="true">{{ __('charts.scorecard.h2h_mode_diverging') }}</button>
                <button type="button" class="ui-chart-aa__tool-btn" data-h2h-mode="radar" aria-pressed="false">{{ __('charts.scorecard.h2h_mode_radar') }}</button>
            </x-slot:toolbar>
            <x-slot:filters>
                <label for="scorecardH2hSelectA" class="tw:font-semibold tw:text-on-surface-variant">{{ __('charts.scorecard.h2h_supplier_a') }}</label>
                <select id="scorecardH2hSelectA" class="ui-select ui-select--sm tw:max-w-[13rem]" data-h2h-select="a"></select>
                <label for="scorecardH2hSelectB" class="tw:font-semibold tw:text-on-surface-variant">{{ __('charts.scorecard.h2h_supplier_b') }}</label>
                <select id="scorecardH2hSelectB" class="ui-select ui-select--sm tw:max-w-[13rem]" data-h2h-select="b"></select>
                <label for="scorecardH2hSelectC" class="tw:font-semibold tw:text-on-surface-variant">{{ __('charts.scorecard.h2h_supplier_c') }}</label>
                <select id="scorecardH2hSelectC" class="ui-select ui-select--sm tw:max-w-[13rem]" data-h2h-select="c">
                    <option value="">{{ __('charts.scorecard.h2h_none_option') }}</option>
                </select>
            </x-slot:filters>
            <x-slot:scope>{{ __('charts.scorecard.h2h_scope_default') }}</x-slot:scope>
            <x-slot:table>
                <table class="ui-table tw:w-full tw:m-0">
                    <thead>
                        <tr>
                            <th scope="col">KPI</th>
                            <th scope="col">{{ __('charts.scorecard.h2h_supplier_a') }}</th>
                            <th scope="col">{{ __('charts.scorecard.h2h_supplier_b') }}</th>
                            <th scope="col">{{ __('charts.scorecard.col_difference_ab') }}</th>
                        </tr>
                    </thead>
                    <tbody data-adasi-chart-table-body></tbody>
                </table>
            </x-slot:table>
        </x-ui.chart>
    </section>

    {{-- Supplier Scorecard Grid --}}
    @if($scorecards->isEmpty())
        <x-ui.card padding="none">
            <x-ui.empty-state
                icon="award"
                :title="__('scorecard.dashboard.empty_title')"
                :description="__('scorecard.dashboard.empty_description')"
            />
        </x-ui.card>
    @else
        <div class="tw:grid tw:gap-4 tw:xl:grid-cols-2">
            @foreach($scorecards as $sc)
                <x-ui.supplier-scorecard
                    :scorecard="$sc"
                    :compact="true"
                    :detail-url="route($showRoute, ['vendor' => $sc->supplierHash, 'period' => $period->months])"
                />
            @endforeach
        </div>

        @if($scorecards->hasPages())
            <div class="tw:flex tw:justify-end">
                {{ $scorecards->links() }}
            </div>
        @endif
    @endif
</div>
@endsection

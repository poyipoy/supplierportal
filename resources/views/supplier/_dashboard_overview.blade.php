{{-- Import Supplier top overview pane: Infor action & scorecard figure tiles + tenant-isolated AA own-scorecard chart. --}}
@php
    $count = static fn (int $value): string => $regionalFormatter->number((string) $value, 'plain');
    $periodMonths = $scorecard?->period->months ?? \App\Data\Scorecard\ScorecardPeriod::DEFAULT_MONTHS;
    $scorecardDetailUrl = route('supplier.scorecard.show', ['period' => $periodMonths]);
    $ownAnalyticsUrl = route('supplier.analytics.scorecard.own', ['period' => $periodMonths]);
    $scoreValue = $scorecard?->totalScoreDisplay !== null
        ? $scorecard->totalScoreDisplay.' / 100'
        : __('scorecard.grade_na');
    $scoreDetail = $scorecard?->hasSufficientData
        ? __('dashboard.infor.supplier_import.score_detail', ['grade' => $scorecard->grade, 'count' => $scorecard->evaluatedPoCount])
        : __('dashboard.infor.supplier_import.score_no_data');
    $scorecardI18n = array_merge(__('charts.scorecard'), __('charts.legend'), ['kpis' => __('scorecard.kpis')]);
@endphp

<div class="ui-infor-figures">
    <x-ui.dashboard-layout audience="supplier.import">
        <x-slot:metrics>
            <x-ui.infor-figure-group
                id="supplierImportActionsHeading"
                :title="__('dashboard.infor.supplier_import.group_actions')"
                :columns="2"
            >
                <x-ui.infor-figure-tile
                    :value="$count((int) $belumDirespons)"
                    :label="__('supplier.copy.awaiting_quotation')"
                    :primary="$belumDirespons > 0"
                    :tone="$belumDirespons > 0 ? 'error' : 'neutral'"
                    :href="route('supplier.quotations.index')"
                />
                <x-ui.infor-figure-tile
                    :value="$count((int) $periodeAktif)"
                    :label="__('supplier.copy.active_periods')"
                    :href="route('supplier.quotations.index')"
                />
                <x-ui.infor-figure-tile
                    :value="$count((int) $penawaranTerkirim)"
                    :label="__('supplier.copy.submitted_this_month')"
                    tone="success"
                    :href="route('supplier.quotations.index')"
                />
                <x-ui.infor-figure-tile
                    :value="$count((int) $poDiterima)"
                    :label="__('supplier.copy.received_pos')"
                    tone="info"
                    :href="route('supplier.purchase-orders.index')"
                />
                <x-ui.infor-figure-tile
                    wide
                    :value="$scoreValue"
                    :label="__('dashboard.infor.supplier_import.group_scorecard')"
                    :detail="$scoreDetail"
                    :tone="$scorecard?->gradeTone() ?? 'neutral'"
                    :href="$scorecardDetailUrl"
                />
            </x-ui.infor-figure-group>
        </x-slot:metrics>

        <x-slot:analytics>
            <section class="ui-infor-group" aria-labelledby="supplierOwnAnalyticsHeading" data-scorecard-analytics-root>
                <h2 class="tw:sr-only" id="supplierOwnAnalyticsHeading">{{ __('charts.scorecard.detail_kpi_title') }}</h2>
                <script type="application/json" data-scorecard-analytics-i18n>@json($scorecardI18n)</script>
                <x-ui.chart
                    id="supplierImportOwnScorecardChart"
                    :label="__('charts.scorecard.detail_kpi_title')"
                    :title="__('charts.scorecard.detail_kpi_title')"
                    :subtitle="__('charts.scorecard.detail_kpi_subtitle')"
                    direction="higher"
                    :formula-version="config('analytics.scorecard.formula_version', 'scorecard-v2.0')"
                    :methodology="__('charts.scorecard.ranked_methodology')"
                    :analytics-endpoint="$ownAnalyticsUrl"
                    analytics-kind="scorecard-detail-kpi"
                    export-filename="supplier-own-kpi-contribution"
                    :deferred="true"
                    :show-toolbar="true"
                    :show-csv-export="true"
                    :empty-message="__('charts.scorecard.empty_scorecard')"
                    plot-class="tw:h-52"
                >
                    <x-slot:scope>{{ __('scorecard.period_short', ['months' => $periodMonths]) }}</x-slot:scope>
                    <x-slot:table>
                        <table class="ui-table tw:w-full tw:m-0">
                            <thead>
                                <tr>
                                    <th scope="col">KPI</th>
                                    <th scope="col">%</th>
                                    <th scope="col">{{ __('charts.scorecard.col_raw') }}</th>
                                    <th scope="col">{{ __('charts.scorecard.col_weighted') }}</th>
                                </tr>
                            </thead>
                            <tbody data-adasi-chart-table-body></tbody>
                        </table>
                    </x-slot:table>
                </x-ui.chart>
            </section>
        </x-slot:analytics>
    </x-ui.dashboard-layout>
</div>

{{-- Figures and AA quality analytics above the inspection lists. The owner can reorder or hide optional panels; the queue always stays. --}}
@php
    $count = static fn (int $value): string => $regionalFormatter->number((string) $value, 'plain');
    $passRate = $totalInspections > 0
        ? $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($totalOk / $totalInspections * 100, 1), 'decimal').'%'
        : '-';
@endphp

<div class="ui-qc-figures ui-infor-figures">
    <x-ui.dashboard-layout audience="qc">
        <x-slot:waiting>
            <section class="ui-qc-group" aria-labelledby="qcQueueHeading">
                <h2 class="ui-qc-group__title" id="qcQueueHeading">{{ __('qc.dashboard.queue') }}</h2>
                <ul class="ui-qc-tiles" role="list">
                    <x-qc.figure-tile :value="$count($waitingInspections)" :label="__('qc.copy.waiting_for_inspection')" :href="route('qc.inspections.index')" />
                    <x-qc.figure-tile :value="$count($waitingMaterials)" :label="__('qc.dashboard.materials')" />
                    @if($firstWaitingPo)
                        <x-qc.figure-tile
                            wide
                            primary
                            :value="$firstWaitingPo->po_number"
                            :label="__('qc.dashboard.inspect_next')"
                            :detail="$firstWaitingPo->actual_arrival
                                ? __('qc.dashboard.arrived', ['supplier' => $firstWaitingPo->supplier?->name ?? '-', 'date' => $regionalFormatter->date($firstWaitingPo->actual_arrival, 'human')])
                                : $firstWaitingPo->supplier?->name"
                            :href="route('qc.inspections.create', $firstWaitingPo)"
                        />
                    @endif
                </ul>
            </section>
        </x-slot:waiting>

        <x-slot:metrics>
            <section class="ui-qc-group" aria-labelledby="qcResultsHeading">
                <h2 class="ui-qc-group__title" id="qcResultsHeading">{{ __('qc.dashboard.results') }}</h2>
                <ul class="ui-qc-tiles ui-qc-tiles--three" role="list">
                    <x-qc.figure-tile :value="$count($totalInspections)" :label="__('qc.copy.total_inspections')" :href="route('qc.inspections.index', ['tab' => 'history'])" />
                    <x-qc.figure-tile :value="$count($totalOk)" :label="__('qc.dashboard.ok')" :href="route('qc.inspections.index', ['status' => 'ok'])" />
                    <x-qc.figure-tile :value="$count($totalNg)" :label="__('qc.dashboard.ng')" :href="route('qc.inspections.index', ['status' => 'ng'])" />
                    <x-qc.figure-tile
                        wide
                        :value="$passRate"
                        :label="__('charts.qc.ok_rate')"
                        :detail="$totalInspections > 0 ? __('charts.qc.ok_rate_detail', ['ok' => $count($totalOk), 'total' => $count($totalInspections)]) : null"
                    />
                </ul>
            </section>
        </x-slot:metrics>

        <x-slot:charts>
            <section class="ui-qc-group ui-qc-trend" aria-labelledby="qcTrendHeading" data-ops-analytics-root>
                <h2 class="ui-qc-group__title" id="qcTrendHeading">{{ __('dashboard.widgets.quality_charts') }}</h2>
                @if($totalInspections > 0)
                    <script type="application/json" data-ops-analytics-i18n>@json(array_merge(__('charts.operations'), __('charts.legend')))</script>
                    <div class="ui-infor-analytics-grid ui-infor-analytics-grid--two">
                        <x-ui.chart
                            id="qcDefectRateChart"
                            :label="__('charts.operations.qc_defect_title')"
                            :title="__('charts.operations.qc_defect_title')"
                            :subtitle="__('charts.operations.qc_defect_subtitle')"
                            direction="lower"
                            formula-version="qc-defect-v1.0"
                            :methodology="__('charts.operations.qc_defect_methodology')"
                            :analytics-endpoint="route('qc.analytics.defect-overview')"
                            analytics-kind="operations-qc-defect-rate"
                            export-filename="qc-monthly-defect-rate"
                            :deferred="true"
                            :show-toolbar="true"
                            :show-csv-export="true"
                            :empty-message="__('charts.operations.empty_qc_defect')"
                            plot-class="tw:h-52"
                        >
                            <x-slot:scope>6M</x-slot:scope>
                            <x-slot:table>
                                <table class="ui-table tw:w-full tw:m-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('charts.columns.period') }}</th>
                                            <th scope="col">{{ __('charts.operations.col_good_qty') }}</th>
                                            <th scope="col">{{ __('charts.operations.col_ng_qty') }}</th>
                                            <th scope="col">{{ __('charts.operations.col_defect_rate') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody data-adasi-chart-table-body></tbody>
                                </table>
                            </x-slot:table>
                        </x-ui.chart>

                        <x-ui.chart
                            id="qcTopNgSuppliersChart"
                            :label="__('charts.operations.qc_top_ng_title')"
                            :title="__('charts.operations.qc_top_ng_title')"
                            :subtitle="__('charts.operations.qc_top_ng_subtitle')"
                            direction="lower"
                            formula-version="qc-defect-v1.0"
                            :methodology="__('charts.operations.qc_top_ng_methodology')"
                            :analytics-endpoint="route('qc.analytics.defect-overview')"
                            analytics-kind="operations-qc-top-ng"
                            export-filename="qc-top-ng-suppliers"
                            :deferred="true"
                            :show-toolbar="true"
                            :show-csv-export="true"
                            :empty-message="__('charts.operations.empty_qc_top_ng')"
                            plot-class="tw:h-52"
                        >
                            <x-slot:scope>{{ __('charts.operations.top_count', ['count' => 10]) }}</x-slot:scope>
                            <x-slot:table>
                                <table class="ui-table tw:w-full tw:m-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('charts.scorecard.col_supplier') }}</th>
                                            <th scope="col">{{ __('charts.operations.col_ng_qty') }}</th>
                                            <th scope="col">{{ __('charts.operations.col_good_qty') }}</th>
                                            <th scope="col">{{ __('charts.operations.col_defect_rate') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody data-adasi-chart-table-body></tbody>
                                </table>
                            </x-slot:table>
                        </x-ui.chart>

                        <x-ui.chart
                            id="qcDefectTypesChart"
                            class="tw:col-span-full"
                            :label="__('charts.operations.qc_types_title')"
                            :title="__('charts.operations.qc_types_title')"
                            :subtitle="__('charts.operations.qc_types_subtitle')"
                            direction="lower"
                            formula-version="qc-defect-v1.0"
                            :methodology="__('charts.operations.qc_types_methodology')"
                            :analytics-endpoint="route('qc.analytics.defect-overview')"
                            analytics-kind="operations-qc-defect-types"
                            export-filename="qc-ng-by-defect-type"
                            :deferred="true"
                            :show-toolbar="true"
                            :show-csv-export="true"
                            :empty-message="__('charts.operations.empty_qc_types')"
                            plot-class="tw:h-52"
                        >
                            <x-slot:scope></x-slot:scope>
                            <x-slot:table>
                                <table class="ui-table tw:w-full tw:m-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('charts.operations.col_defect_type') }}</th>
                                            <th scope="col">{{ __('charts.operations.col_ng_qty') }}</th>
                                            <th scope="col">{{ __('charts.operations.col_ng_materials') }}</th>
                                            <th scope="col">{{ __('charts.operations.col_ng_share') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody data-adasi-chart-table-body></tbody>
                                </table>
                            </x-slot:table>
                        </x-ui.chart>
                    </div>
                @else
                    <p class="ui-qc-group__empty">{{ __('dashboard.infor.qc.empty_analytics') }}</p>
                @endif
            </section>
        </x-slot:charts>
    </x-ui.dashboard-layout>
</div>

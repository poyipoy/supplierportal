{{-- Figures above the inspection lists. The owner can reorder or hide the panels; the queue always stays. --}}
@php
    $count = static fn (int $value): string => $regionalFormatter->number((string) $value, 'plain');
    $passRate = $totalInspections > 0
        ? $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($totalOk / $totalInspections * 100, 1), 'decimal').'%'
        : '-';
@endphp

<div class="ui-qc-figures">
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
            <section class="ui-qc-group ui-qc-trend" aria-labelledby="qcTrendHeading">
                <h2 class="ui-qc-group__title" id="qcTrendHeading">{{ __('qc.dashboard.trend') }}</h2>
                @if($totalInspections > 0)
                    <x-ui.chart
                        id="trendChart"
                        :label="__('qc.copy.qc_ok_and_ng_trend_by_period')"
                        :fallback="__('qc.copy.qc_ok_and_ng_trend_chart_by_period')"
                        plot-class="tw:h-32"
                        :summary-sr-only="true"
                    >
                        <x-slot:table>
                            <table class="ui-table tw:align-middle tw:m-0">
                                <caption class="tw:sr-only">{{ __('qc.copy.qc_ok_and_ng_trend_by_period') }}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('charts.columns.period') }}</th>
                                        <th scope="col" class="tw:text-end">{{ \App\Support\StatusHelper::qcLabel('ok') }}</th>
                                        <th scope="col" class="tw:text-end">{{ \App\Support\StatusHelper::qcLabel('ng') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($trendData as $month)
                                        <tr>
                                            <th scope="row" class="tw:font-normal">{{ $month['label'] }}</th>
                                            <td class="tw:text-end ui-tabular-nums">{{ $count($month['ok']) }}</td>
                                            <td class="tw:text-end ui-tabular-nums">{{ $count($month['ng']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </x-slot:table>
                    </x-ui.chart>
                @else
                    <p class="ui-qc-group__empty">{{ __('qc.copy.no_inspection_records_available') }}</p>
                @endif
            </section>
        </x-slot:charts>
    </x-ui.dashboard-layout>
</div>

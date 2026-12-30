{{-- Purchasing top overview pane: customizable Infor figure groups, FX strip, and Artificial Analysis charts. --}}
@php
    $count = static fn (int $value): string => $regionalFormatter->number((string) $value, 'plain');
    $firstUrgentIndex = collect($operationalChecks)->search(static fn (array $item): bool => (int) ($item['count'] ?? 0) > 0);
    $lastRateUpdated = $latestRates->filter()->sortByDesc('valid_from')->first()?->valid_from;
@endphp

<div class="ui-infor-figures">
    <x-ui.dashboard-layout audience="purchasing">
        <x-slot:exceptions>
            <div class="ui-infor-overview-stack tw:grid tw:gap-3">
                <x-ui.infor-figure-group
                    id="purchasingExceptionsHeading"
                    :title="__('dashboard.infor.purchasing.group_exceptions')"
                    :subtitle="__('dashboard.infor.purchasing.group_exceptions_help')"
                    :columns="2"
                >
                    @foreach($operationalChecks as $idx => $check)
                        @php
                            $checkCount = (int) ($check['count'] ?? 0);
                            $tileTone = $checkCount === 0
                                ? 'neutral'
                                : ($check['class'] === 'danger' ? 'error' : ($check['class'] === 'warning' ? 'warning' : 'info'));
                        @endphp
                        <x-ui.infor-figure-tile
                            :value="$count($checkCount)"
                            :label="$check['label']"
                            :detail="$checkCount > 0 ? trans_choice('purchasing.summary.pending_count', $checkCount, ['count' => $checkCount]) : __('purchasing.copy.0_safe')"
                            :href="$check['url']"
                            :primary="$firstUrgentIndex === $idx"
                            :tone="$tileTone"
                        />
                    @endforeach
                </x-ui.infor-figure-group>

                {{-- Compact Infor Exchange Rate Benchmark Strip --}}
                <div class="ui-infor-meta-strip" aria-label="{{ __('purchasing.copy.exchange_rate_benchmark') }}">
                    <div class="ui-infor-meta-strip__items">
                        <span class="ui-infor-meta-strip__key">{{ __('dashboard.infor.purchasing.group_fx') }}:</span>
                        @foreach(\App\Models\ExchangeRate::CURRENCIES as $currency)
                            @php $rate = $latestRates[$currency] ?? null; @endphp
                            <span class="ui-infor-meta-strip__item ui-tabular-nums">
                                <span class="ui-infor-meta-strip__key">{{ $currency }}</span>
                                <span class="ui-infor-meta-strip__val">Rp {{ $rate ? $regionalFormatter->number(number_format($rate->rate_to_idr, 0, ',', '.'), 'indonesian') : '-' }}</span>
                            </span>
                        @endforeach
                        @if($lastRateUpdated)
                            <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('purchasing.page.rate_updated', ['date' => $regionalFormatter->date($lastRateUpdated, 'human')]) }}</span>
                        @endif
                    </div>
                    <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-open="#kursModal">
                        <x-ui.icon name="square-pen" size="sm" />
                        <span>{{ __('purchasing.copy.update_rate') }}</span>
                    </x-ui.button>
                </div>
            </div>
        </x-slot:exceptions>

        <x-slot:metrics>
            <x-ui.infor-figure-group
                id="purchasingFlowHeading"
                :title="__('dashboard.infor.purchasing.group_flow')"
                :subtitle="__('dashboard.infor.purchasing.group_flow_help')"
                :columns="2"
            >
                <x-ui.infor-figure-tile
                    :value="$count((int) $prAktif)"
                    :label="__('purchasing.copy.active_requisitions')"
                    :href="route('purchasing.requisitions.index', ['status' => 'submitted'])"
                />
                <x-ui.infor-figure-tile
                    :value="$count((int) $menungguPenawaran)"
                    :label="__('purchasing.copy.waiting_for_quotation')"
                    :tone="$menungguPenawaran > 0 ? 'warning' : 'neutral'"
                    :href="route('purchasing.requisitions.index', ['status' => 'bidding'])"
                />
                <x-ui.infor-figure-tile
                    :value="$count((int) $poBerjalan)"
                    :label="__('purchasing.copy.active_purchase_orders')"
                    tone="info"
                    :href="route('purchasing.purchase-orders.index', ['status' => 'active'])"
                />
                <x-ui.infor-figure-tile
                    :value="$count((int) $materialMingguIni)"
                    :label="__('purchasing.copy.arriving_this_week')"
                    :tone="$materialMingguIni > 0 ? 'info' : 'neutral'"
                    :href="route('purchasing.purchase-orders.index', ['status' => 'active', 'arrival' => 'this_week'])"
                />
            </x-ui.infor-figure-group>
        </x-slot:metrics>

        <x-slot:analytics>
            <section class="ui-infor-group" aria-labelledby="purchasingAnalyticsHeading" data-ops-analytics-root>
                <h2 class="ui-infor-group__title" id="purchasingAnalyticsHeading">{{ __('dashboard.infor.purchasing.group_analytics') }}</h2>
                <script type="application/json" data-ops-analytics-i18n>@json(array_merge(__('charts.operations'), __('charts.legend')))</script>
                <div class="ui-infor-analytics-grid ui-infor-analytics-grid--two">
                    <x-ui.chart
                        id="purchasingPrInflowChart"
                        :label="__('charts.operations.purchasing_pr_inflow_title')"
                        :title="__('charts.operations.purchasing_pr_inflow_title')"
                        :subtitle="__('charts.operations.purchasing_pr_inflow_subtitle')"
                        direction="higher"
                        formula-version="purchasing-ops-v1.0"
                        :methodology="__('charts.operations.purchasing_pr_inflow_methodology')"
                        :analytics-endpoint="route('purchasing.analytics.dashboard-ops')"
                        analytics-kind="operations-purchasing-pr-inflow"
                        export-filename="purchasing-pr-inflow"
                        :deferred="true"
                        :show-toolbar="true"
                        :show-csv-export="true"
                        :empty-message="__('charts.operations.empty_purchasing_pr')"
                        plot-class="tw:h-56"
                    >
                        <x-slot:scope>6M</x-slot:scope>
                        <x-slot:table>
                            <table class="ui-table tw:w-full tw:m-0">
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('charts.columns.period') }}</th>
                                        <th scope="col">{{ __('charts.operations.label_pr_count') }}</th>
                                        <th scope="col">{{ __('charts.operations.col_converted_po') }}</th>
                                        <th scope="col">{{ __('charts.operations.label_po_conversion') }}</th>
                                    </tr>
                                </thead>
                                <tbody data-adasi-chart-table-body></tbody>
                            </table>
                        </x-slot:table>
                    </x-ui.chart>

                    <x-ui.chart
                        id="purchasingPoWorkloadChart"
                        :label="__('charts.operations.purchasing_po_workload_title')"
                        :title="__('charts.operations.purchasing_po_workload_title')"
                        :subtitle="__('charts.operations.purchasing_po_workload_subtitle')"
                        formula-version="purchasing-ops-v1.0"
                        :methodology="__('charts.operations.purchasing_po_workload_methodology')"
                        :analytics-endpoint="route('purchasing.analytics.dashboard-ops')"
                        analytics-kind="operations-purchasing-po-workload"
                        export-filename="purchasing-po-workload"
                        :deferred="true"
                        :show-toolbar="true"
                        :show-csv-export="true"
                        :empty-message="__('charts.operations.empty_purchasing_po')"
                        plot-class="tw:h-56"
                    >
                        <x-slot:scope>PO</x-slot:scope>
                        <x-slot:table>
                            <table class="ui-table tw:w-full tw:m-0">
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('charts.columns.status') }}</th>
                                        <th scope="col">{{ __('charts.operations.col_po_count') }}</th>
                                        <th scope="col">{{ __('charts.columns.share') }}</th>
                                    </tr>
                                </thead>
                                <tbody data-adasi-chart-table-body></tbody>
                            </table>
                        </x-slot:table>
                    </x-ui.chart>
                </div>
            </section>
        </x-slot:analytics>
    </x-ui.dashboard-layout>
</div>

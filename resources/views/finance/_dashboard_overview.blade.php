{{-- Finance top overview pane: Infor figure groups, AA-styled Payment Forecast (logic preserved), and AA operational charts. --}}
@php
    $count = static fn (int $value): string => $regionalFormatter->number((string) $value, 'plain');
    $expiredAndOverdue = (int) (($kpis['expired'] ?? 0) + ($kpis['overdue'] ?? 0));
    $paymentForecastConfig = [
        'selectedMonth' => $selectedMonth,
        'forecastUrl' => route('finance.forecast'),
        'weeklyData' => $weeklyForecast,
        'monthlyData' => $monthlyForecast,
        'summary' => $readyToPaySummary,
        'labels' => [
            'accumulatedUntil' => __('finance.review.accumulated_until'),
            'loadFailed' => __('charts.load_failed'),
            'weeks' => __('finance.review.weeks'),
            'months' => __('finance.review.months'),
            'dateRange' => __('finance.review.date_range'),
            'accumulation' => __('finance.labels.accumulation'),
            'periodAmount' => __('finance.review.period_amount'),
            'amountTooltip' => __('finance.review.amount_tooltip'),
            'cumulativeTooltip' => __('finance.review.cumulative_tooltip'),
        ],
    ];
    $lastWeeklyRow = is_array($weeklyForecast) && count($weeklyForecast) > 0
        ? $weeklyForecast[array_key_last($weeklyForecast)]
        : null;
@endphp

<div class="ui-infor-figures">
    <x-ui.dashboard-layout audience="finance">
        <x-slot:statuses>
            <div class="ui-infor-analytics-grid ui-infor-analytics-grid--two">
                <x-ui.infor-figure-group
                    id="financeVerificationGroupHeading"
                    :title="__('dashboard.infor.finance.group_verification')"
                    :subtitle="__('dashboard.infor.finance.group_verification_help')"
                    :columns="3"
                >
                    <x-ui.infor-figure-tile
                        :value="$count((int) ($kpis['waiting_physical'] ?? 0))"
                        :label="__('finance.review.waiting_physical')"
                        :tone="($kpis['waiting_physical'] ?? 0) > 0 ? 'warning' : 'neutral'"
                        :href="route('finance.invoices.index', ['status' => 'WAITING_PHYSICAL_DOCUMENT'])"
                    />
                    <x-ui.infor-figure-tile
                        :value="$count((int) ($kpis['under_verification'] ?? 0))"
                        :label="__('local_invoice.labels.under_verification')"
                        tone="info"
                        :href="route('finance.invoices.index', ['status' => 'UNDER_VERIFICATION'])"
                    />
                    <x-ui.infor-figure-tile
                        :value="$count((int) ($kpis['need_revision'] ?? 0))"
                        :label="__('local_invoice.dashboard.revision')"
                        :tone="($kpis['need_revision'] ?? 0) > 0 ? 'error' : 'neutral'"
                        :href="route('finance.invoices.index', ['status' => 'NEED_REVISION'])"
                    />
                </x-ui.infor-figure-group>

                <x-ui.infor-figure-group
                    id="financePaymentGroupHeading"
                    :title="__('dashboard.infor.finance.group_payment')"
                    :subtitle="__('dashboard.infor.finance.group_payment_help')"
                    :columns="3"
                >
                    <x-ui.infor-figure-tile
                        :value="$count((int) ($kpis['ready_to_pay'] ?? 0))"
                        :label="__('local_invoice.labels.ready_to_pay')"
                        tone="success"
                        :href="route('finance.invoices.index', ['status' => 'READY_TO_PAY'])"
                    />
                    <x-ui.infor-figure-tile
                        :value="$count((int) ($kpis['paid'] ?? 0))"
                        :label="__('finance.review.paid_done')"
                        :href="route('finance.invoices.index', ['status' => 'PAID'])"
                    />
                    <x-ui.infor-figure-tile
                        :value="$count($expiredAndOverdue)"
                        :label="__('finance.review.expired_overdue')"
                        :primary="$expiredAndOverdue > 0"
                        :tone="$expiredAndOverdue > 0 ? 'error' : 'neutral'"
                        :href="route('finance.invoices.index', ['overdue' => 1])"
                    />
                </x-ui.infor-figure-group>
            </div>
        </x-slot:statuses>

        <x-slot:forecast>
            {{-- Payment Forecast: 100% existing paymentForecastModule logic preserved; visual design upgraded to AA 1:1 + Infor LN. --}}
            <div x-data="paymentForecastModule" class="ui-infor-overview-stack tw:grid tw:gap-3" :class="containerLoadingClass">
                <script type="application/json" data-alpine-config>{!! json_encode($paymentForecastConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>

                <section class="ui-chart-aa" aria-labelledby="financeForecastHeading">
                    <div class="ui-chart-aa__header">
                        <div class="ui-chart-aa__titles">
                            <div class="ui-chart-aa__title-row">
                                <h2 id="financeForecastHeading" class="ui-chart-aa__title">{{ __('finance.copy_review.forecast') }}</h2>
                                <span class="ui-chart-aa__meta-chip ui-tabular-nums">IDR</span>
                                <span class="ui-chart-aa__meta-chip ui-tabular-nums">finance-forecast-v1.0</span>
                            </div>
                            <p class="ui-chart-aa__subtitle">{{ __('dashboard.infor.finance.forecast_subtitle') }}</p>
                        </div>

                        <div class="ui-chart-aa__toolbar" role="toolbar" aria-label="{{ __('finance.review.forecast_period') }}">
                            <div class="ui-chart-aa__segmented" role="group" aria-label="{{ __('finance.review.forecast_period') }}">
                                <button
                                    type="button"
                                    x-on:click="setWeeklyMode"
                                    :class="weeklyButtonClass"
                                    class="ui-chart-aa__seg-btn ui-focus-ring"
                                    :aria-pressed="isWeekly"
                                >
                                    {{ __('finance.review.weekly') }}
                                </button>
                                <button
                                    type="button"
                                    x-on:click="setMonthlyMode"
                                    :class="monthlyButtonClass"
                                    class="ui-chart-aa__seg-btn ui-focus-ring"
                                    :aria-pressed="isMonthly"
                                >
                                    {{ __('finance.labels.monthly') }}
                                </button>
                            </div>

                            <div x-show="isWeekly" class="ui-select-leading-icon tw:relative tw:inline-flex tw:items-center tw:shrink-0">
                                <x-ui.icon name="calendar" size="xs" class="tw:absolute tw:left-2.5 tw:pointer-events-none tw:text-on-surface-variant tw:z-10" />
                                <label for="forecastMonthSelect" class="tw:sr-only">{{ __('common.calendar.select_months') }}</label>
                                <select
                                    id="forecastMonthSelect"
                                    x-model="selectedMonth"
                                    x-on:change="handleMonthChange($event)"
                                    :disabled="isLoading"
                                    class="ui-select ui-select--sm ui-focus-ring tw:h-8 tw:min-w-[185px] tw:text-ui-xs tw:pr-8 tw:font-semibold"
                                >
                                    @foreach($availableMonths as $m)
                                        <option value="{{ $m['key'] }}">
                                            {{ $m['label'] }} {{ $m['is_current'] ? __('finance.review.current_month') : '' }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>

                    {{-- Compact Infor Figure Tile Summary Strip wired to existing reactive paymentForecastModule getters --}}
                    <ul class="ui-infor-tiles ui-infor-tiles--3 ui-infor-tiles--full tw:mb-3" role="list" aria-label="{{ __('finance.labels.cashflow') }}">
                        <x-ui.infor-figure-tile
                            primary
                            :value="'Rp '.$regionalFormatter->number(number_format($lastWeeklyRow['cumulative_amount'] ?? 0, 0, ',', '.'), 'indonesian')"
                            x-text-value="totalAccumulationText"
                            :label="__('finance.labels.accumulated_period')"
                            :detail="__('finance.review.accumulated_until', ['period' => $lastWeeklyRow['label'] ?? __('finance.review.last_period')])"
                            x-text-detail="accumulatedUntilText"
                        />
                        <x-ui.infor-figure-tile
                            tone="success"
                            :value="'Rp '.$regionalFormatter->number(substr($readyToPaySummary['total_amount_formatted'] ?? 'Rp 0', 3), 'indonesian')"
                            :label="__('finance.review.current_ready')"
                            :detail="trans_choice('finance.review.outstanding_count', $readyToPaySummary['count'] ?? 0)"
                        />
                        <x-ui.infor-figure-tile
                            tone="info"
                            :value="'Rp '.$regionalFormatter->number(number_format($lastWeeklyRow['period_amount'] ?? 0, 0, ',', '.'), 'indonesian')"
                            x-text-value="currentPeriodAmountText"
                            :label="__('finance.labels.period_invoices')"
                            :detail="trans_choice('finance.review.current_period_count', $lastWeeklyRow['count'] ?? 0)"
                            x-text-detail="currentPeriodCountText"
                        />
                    </ul>

                    <div class="ui-chart-aa__legend" aria-hidden="true">
                        <span class="ui-chart-aa__legend-item">
                            <span class="ui-chart-aa__legend-dot tw:bg-[var(--md-chart-series-1)]"></span>
                            <span>{{ __('finance.review.period_bar') }}</span>
                        </span>
                        <span class="ui-chart-aa__legend-item">
                            <span class="ui-chart-aa__legend-dot tw:bg-[var(--md-chart-series-3)]"></span>
                            <span>{{ __('finance.labels.cumulative_line') }}</span>
                        </span>
                    </div>

                    <x-ui.chart
                        id="paymentForecastChart"
                        :label="__('finance.labels.ready_graph')"
                        plot-class="tw:h-[210px]"
                        x-bind:class="chartLoadingClass"
                    />

                    <p class="tw:m-0 tw:mt-2 tw:text-ui-xs tw:text-error" role="status" x-text="loadErrorText"></p>

                    {{-- Period Detail Disclosure Table wired to exact existing Alpine currentData & SSR rows --}}
                    <details class="ui-chart-aa__details tw:mt-3">
                        <summary class="ui-chart-aa__summary ui-focus-ring">
                            <span>{{ __('finance.labels.period_detail') }}</span>
                            <span class="tw:ms-2 tw:text-on-surface-variant ui-tabular-nums" x-text="periodDetailCountText">
                                {{ __('finance.review.weeks', ['count' => count($weeklyForecast)]) }}
                            </span>
                        </summary>
                        <div class="ui-table-responsive tw:mt-2">
                            <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full" aria-label="{{ __('finance.review.forecast_table') }}">
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('finance.review.period') }}</th>
                                        <th scope="col" class="tw:text-center">{{ __('finance.labels.invoice_ready') }}</th>
                                        <th scope="col" class="tw:text-end">{{ __('finance.review.period_amount') }}</th>
                                        <th scope="col" class="tw:text-end">{{ __('finance.labels.accumulation') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="(row, idx) in currentData" :key="rowKey(row)">
                                        <tr>
                                            <td>
                                                <span class="tw:font-semibold tw:text-on-surface" x-text="rowTitle(row)"></span>
                                                <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums" x-text="rowDateRange(row)"></span>
                                            </td>
                                            <td class="tw:text-center">
                                                <span class="tw:inline-flex tw:items-center tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold ui-tabular-nums"
                                                      :class="rowCountClass(row)"
                                                      x-text="rowInvoiceCountText(row)">
                                                </span>
                                            </td>
                                            <td class="tw:text-end ui-tabular-nums tw:font-semibold tw:text-on-surface" x-text="rowPeriodAmountText(row)"></td>
                                            <td class="tw:text-end ui-tabular-nums tw:font-bold tw:text-primary" x-text="rowCumulativeAmountText(row)"></td>
                                        </tr>
                                    </template>
                                    @foreach($weeklyForecast as $w)
                                        <tr class="forecast-ssr-row" x-show="ssrRowVisible">
                                            <td>
                                                <span class="tw:font-semibold tw:text-on-surface">{{ $w['week'] ?? $w['label'] }}</span>
                                                <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">{{ __('finance.review.date_range', ['start' => $regionalFormatter->date($w['start'], 'iso'), 'end' => $regionalFormatter->date($w['end'], 'iso')]) }}</span>
                                            </td>
                                            <td class="tw:text-center">
                                                <span class="tw:inline-flex tw:items-center tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold ui-tabular-nums {{ $w['count'] > 0 ? 'tw:bg-primary/10 tw:text-primary' : 'tw:bg-surface-container tw:text-on-surface-variant' }}">
                                                    {{ trans_choice('finance.review.invoice_count', $w['count']) }}
                                                </span>
                                            </td>
                                            <td class="tw:text-end ui-tabular-nums tw:font-semibold tw:text-on-surface">
                                                Rp {{ $regionalFormatter->number(substr($w['period_amount_formatted'] ?? ('Rp '.$regionalFormatter->money($w['period_amount'], 0)), 3), 'indonesian') }}
                                            </td>
                                            <td class="tw:text-end ui-tabular-nums tw:font-bold tw:text-primary">
                                                Rp {{ $regionalFormatter->number(substr($w['cumulative_amount_formatted'] ?? ('Rp '.$regionalFormatter->money($w['cumulative_amount'], 0)), 3), 'indonesian') }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                </section>
            </div>
        </x-slot:forecast>

        <x-slot:ops_charts>
            <section aria-labelledby="financeOpsAnalyticsHeading" class="ui-infor-group ui-infor-deferred-region" data-ops-analytics-root>
                <h2 class="ui-infor-group__title" id="financeOpsAnalyticsHeading">{{ __('dashboard.widgets.finance_ops_analytics') }}</h2>
                <script type="application/json" data-ops-analytics-i18n>@json(array_merge(__('charts.operations'), __('charts.legend')))</script>
                <div class="ui-infor-analytics-grid ui-infor-analytics-grid--two">
                    <x-ui.chart
                        id="financeDppPpnChart"
                        :label="__('charts.operations.finance_dpp_ppn_title')"
                        :title="__('charts.operations.finance_dpp_ppn_title')"
                        :subtitle="__('charts.operations.finance_dpp_ppn_subtitle')"
                        formula-version="finance-ops-v1.0"
                        :methodology="__('charts.operations.finance_dpp_ppn_methodology')"
                        :analytics-endpoint="route('finance.analytics.dashboard-ops')"
                        analytics-kind="operations-finance-dpp-ppn"
                        export-filename="finance-dpp-ppn-breakdown"
                        :deferred="true"
                        :show-toolbar="true"
                        :show-csv-export="true"
                        :empty-message="__('charts.operations.empty_finance_ops')"
                        plot-class="tw:h-56"
                    >
                        <x-slot:scope>6M</x-slot:scope>
                        <x-slot:table>
                            <table class="ui-table tw:w-full tw:m-0">
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('charts.columns.period') }}</th>
                                        <th scope="col">{{ __('charts.operations.col_invoices') }}</th>
                                        <th scope="col">{{ __('charts.operations.label_dpp') }}</th>
                                        <th scope="col">{{ __('charts.operations.label_ppn') }}</th>
                                        <th scope="col">{{ __('charts.scorecard.col_total') }}</th>
                                    </tr>
                                </thead>
                                <tbody data-adasi-chart-table-body></tbody>
                            </table>
                        </x-slot:table>
                    </x-ui.chart>

                    <x-ui.chart
                        id="financeVerificationLeadtimeChart"
                        :label="__('charts.operations.finance_leadtime_title')"
                        :title="__('charts.operations.finance_leadtime_title')"
                        :subtitle="__('charts.operations.finance_leadtime_subtitle')"
                        direction="lower"
                        formula-version="finance-ops-v1.0"
                        :methodology="__('charts.operations.finance_leadtime_methodology')"
                        :analytics-endpoint="route('finance.analytics.dashboard-ops')"
                        analytics-kind="operations-finance-leadtime"
                        export-filename="finance-verification-lead-time"
                        :deferred="true"
                        :show-toolbar="true"
                        :show-csv-export="true"
                        :empty-message="__('charts.operations.empty_finance_leadtime')"
                        plot-class="tw:h-56"
                    >
                        <x-slot:scope>90d</x-slot:scope>
                        <x-slot:table>
                            <table class="ui-table tw:w-full tw:m-0">
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('charts.operations.col_stage') }}</th>
                                        <th scope="col">{{ __('charts.operations.col_invoices') }}</th>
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
            </section>
        </x-slot:ops_charts>
    </x-ui.dashboard-layout>
</div>

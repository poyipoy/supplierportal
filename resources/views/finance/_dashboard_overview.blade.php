{{-- Finance top overview pane: Infor figure groups, AA-styled Payment Forecast (logic preserved), and AA operational charts. --}}
@php
    $count = static fn (int $value): string => $regionalFormatter->number((string) $value, 'plain');
    $expiredAndOverdue = (int) (($kpis['expired'] ?? 0) + ($kpis['overdue'] ?? 0));
    $selectedMonthLabel = collect($availableMonths)->firstWhere('key', $selectedMonth)['label'] ?? $selectedMonth;
    $paymentForecastConfig = [
        'selectedMonth' => $selectedMonth,
        'monthLabels' => collect($availableMonths)->pluck('label', 'key')->all(),
        'forecastUrl' => route('finance.forecast'),
        'weeklyData' => $weeklyForecast,
        'monthlyData' => $monthlyForecast,
        'summary' => $readyToPaySummary,
        'labels' => [
            'accumulatedUntil' => __('finance.review.accumulated_until'),
            'loadFailed' => __('charts.load_failed'),
            'weeks' => __('finance.review.weeks'),
            'weeksOne' => __('charts.table_dialog.weeks_one'),
            'months' => __('finance.review.months'),
            'monthsOne' => __('charts.table_dialog.months_one'),
            'rowsZero' => __('charts.table_dialog.rows_zero'),
            'weekly' => __('finance.review.weekly'),
            'monthly' => __('finance.labels.monthly'),
            'dateRange' => __('finance.review.date_range'),
            'accumulation' => __('finance.labels.accumulation'),
            'periodAmount' => __('finance.review.period_amount'),
            'amountTooltip' => __('finance.review.amount_tooltip'),
            'cumulativeTooltip' => __('finance.review.cumulative_tooltip'),
            'colPeriod' => __('finance.review.period'),
            'colDateRange' => __('charts.table_dialog.date_range'),
            'colInvoices' => __('finance.labels.invoice_ready'),
            'csvExported' => __('charts.toolbar.csv_exported'),
            'tableCopied' => __('charts.table_dialog.copied'),
            'copyFailed' => __('charts.table_dialog.copy_failed'),
            'copyEmpty' => __('charts.table_dialog.copy_empty'),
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

                <section class="ui-chart-aa" aria-labelledby="financeForecastHeading" data-chart-formula-version="finance-forecast-v1.0">
                    <div class="ui-chart-aa__header">
                        <div class="ui-chart-aa__titles">
                            <div class="ui-chart-aa__title-row">
                                <h2 id="financeForecastHeading" class="ui-chart-aa__title">{{ __('finance.copy_review.forecast') }}</h2>
                                <span class="ui-chart-aa__meta-chip ui-tabular-nums">IDR</span>
                            </div>
                            <p class="ui-chart-aa__subtitle">{{ __('dashboard.infor.finance.forecast_subtitle') }}</p>
                        </div>

                        <div class="ui-chart-aa__toolbar" role="toolbar" focusgroup="toolbar wrap" aria-label="{{ __('finance.review.forecast_period') }}">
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

                            <span role="separator" aria-orientation="vertical" class="ui-chart-aa__tool-sep"></span>
                            <button
                                type="button"
                                class="ui-chart-aa__tool-btn"
                                data-chart-action="open-table"
                                data-ui-modal-open="#paymentForecastChart-table-dialog"
                                aria-haspopup="dialog"
                                aria-controls="paymentForecastChart-table-dialog"
                                aria-label="{{ __('charts.view_table') }}"
                                title="{{ __('charts.view_table') }}"
                            >
                                <x-ui.icon name="table" size="xs" aria-hidden="true" />
                            </button>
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

                    {{-- Infor LN Chart Data Table Modal wired to reactive Alpine currentData & SSR fallback rows --}}
                    <dialog
                        id="paymentForecastChart-table-dialog"
                        class="ui-native-dialog ui-infor-dialog ui-infor-dialog--xl ui-chart-table-dialog"
                        aria-labelledby="paymentForecastChart-table-dialog-title"
                        closedby="any"
                        data-adasi-chart-table-dialog="paymentForecastChart"
                        x-on:adasi:modal-show="preloadTableTools"
                        x-on:adasi:modal-hidden="clearTableFeedback"
                    >
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                                    <h2
                                        id="paymentForecastChart-table-dialog-title"
                                        class="modal-title tw:m-0 tw:min-w-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface"
                                    >
                                        {{ __('charts.table_dialog.title', ['title' => __('finance.copy_review.forecast')]) }}
                                    </h2>
                                    <x-ui.icon-button
                                        icon="x"
                                        variant="ghost"
                                        size="sm"
                                        :label="__('charts.table_dialog.close')"
                                        data-ui-modal-close
                                    />
                                </div>

                                <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('charts.table_dialog.commands') }}">
                                    <div class="ui-infor-dialog__commands-group">
                                        <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                                            <span class="ui-ag-command__label tw:font-bold">{{ __('charts.table_dialog.close') }}</span>
                                        </button>
                                    </div>
                                    <div class="ui-infor-dialog__commands-group">
                                        <button
                                            type="button"
                                            class="ui-ag-command ui-motion ui-focus-ring"
                                            data-chart-action="export-csv"
                                            x-on:click="exportTableCsv"
                                            :aria-disabled="hasNoDataAttr"
                                        >
                                            <x-ui.icon name="download" size="xs" aria-hidden="true" />
                                            <span class="ui-ag-command__label">{{ __('charts.table_dialog.export_csv') }}</span>
                                        </button>
                                        <button
                                            type="button"
                                            class="ui-ag-command ui-motion ui-focus-ring"
                                            data-chart-action="copy-table"
                                            x-on:click="copyTable"
                                            :aria-disabled="hasNoDataAttr"
                                        >
                                            <x-ui.icon name="copy" size="xs" aria-hidden="true" />
                                            <span class="ui-ag-command__label">{{ __('charts.table_dialog.copy') }}</span>
                                        </button>
                                        <button
                                            type="button"
                                            class="ui-ag-command ui-motion ui-focus-ring"
                                            data-chart-action="print-table"
                                            x-on:click="printTable"
                                            :aria-disabled="hasNoDataAttr"
                                        >
                                            <x-ui.icon name="printer" size="xs" aria-hidden="true" />
                                            <span class="ui-ag-command__label">{{ __('charts.table_dialog.print') }}</span>
                                        </button>
                                    </div>
                                </div>

                                <div class="modal-body">
                                    <div
                                        class="ui-chart-table-wrap ui-chart-table-wrap--dialog"
                                        data-chart-table-wrap
                                        tabindex="0"
                                        role="region"
                                        aria-label="{{ __('charts.view_table') }}"
                                    >
                                        <table
                                            class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:w-full"
                                            aria-label="{{ __('finance.review.forecast_table') }}"
                                            data-forecast-table
                                        >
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
                                                        <th scope="row">
                                                            <span class="tw:font-semibold tw:text-on-surface" x-text="rowTitle(row)"></span>
                                                            <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums" x-text="rowDateRange(row)"></span>
                                                        </th>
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
                                                        <th scope="row">
                                                            <span class="tw:font-semibold tw:text-on-surface">{{ $w['week'] ?? $w['label'] }}</span>
                                                            <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">{{ __('finance.review.date_range', ['start' => $regionalFormatter->date($w['start'], 'iso'), 'end' => $regionalFormatter->date($w['end'], 'iso')]) }}</span>
                                                        </th>
                                                        <td class="tw:text-center">
                                                            <span class="tw:inline-flex tw:items-center tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold ui-tabular-nums {{ $w['count'] > 0 ? 'tw:bg-primary-container tw:text-primary-container-foreground' : 'tw:bg-surface-container tw:text-on-surface-variant' }}">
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
                                                <tr class="ui-chart-table-dialog__empty-row" data-chart-table-empty-row x-show="hasNoData" @if(count($weeklyForecast) > 0) x-cloak @endif>
                                                    <td colspan="4" class="ui-chart-table-dialog__empty-cell">
                                                        {{ __('charts.table_dialog.empty') }}
                                                    </td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <div class="ui-infor-dialog__statusbar">
                                    <div class="ui-chart-table-dialog__status-start">
                                        <span class="ui-tabular-nums" data-chart-table-count x-text="periodDetailCountText">
                                            @if(count($weeklyForecast) === 0)
                                                {{ __('charts.table_dialog.rows_zero') }}
                                            @elseif(count($weeklyForecast) === 1)
                                                {{ __('charts.table_dialog.weeks_one') }}
                                            @else
                                                {{ __('finance.review.weeks', ['count' => count($weeklyForecast)]) }}
                                            @endif
                                        </span>
                                        <span class="ui-chart-table-dialog__feedback" role="status" aria-live="polite" x-text="tableFeedbackText"></span>
                                    </div>
                                    <span class="ui-tabular-nums" data-chart-table-scope x-text="forecastTableScopeText">
                                        {{ __('finance.review.weekly') }} · {{ $selectedMonthLabel }} · IDR
                                    </span>
                                </div>
                            </div>
                        </div>
                    </dialog>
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
                                        <th scope="col">{{ __('charts.operations.col_average_days') }}</th>
                                        <th scope="col">{{ __('charts.operations.col_fastest_days') }}</th>
                                        <th scope="col">{{ __('charts.operations.col_slowest_days') }}</th>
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

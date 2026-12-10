@extends('layouts.app')
@section('title', __('purchasing.copy.purchasing_dashboard_adasi_portal'))
@section('page-title', __('purchasing.copy.purchasing_dashboard'))

@section('content')
<div class="tw:grid tw:gap-5">
    {{-- Page Header --}}
    <x-ui.page-header
        :title="__('purchasing.copy.purchasing_dashboard')"
        :eyebrow="__('purchasing.copy.operations_overview')"
        :description="__('purchasing.copy.monitor_immediate_operational_actions_requisition_volume_active_orders_and_currency_rates')"
    >
        <x-slot:actions>
            <x-ui.button :href="\App\Support\PurchasingNavigation::toRoute('purchasing.requisitions.create')" size="sm">
                <x-ui.icon name="plus-circle" size="sm" />
                {{ __('purchasing.copy.create_requisition') }}
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.dashboard-layout audience="purchasing">
        <x-slot:exceptions>
{{-- 1. Operational Action Queue (What needs Purchasing attention now?) --}}
    @php
        $totalActionRequired = collect($operationalChecks)->sum('count');
    @endphp
    <x-ui.data-table
        :title="__('purchasing.copy.operational_action_queue')"
        :description="__('purchasing.copy.priority_items_and_workflow_exceptions_requiring_immediate_purchasing_review_or_follow_up')"
    >
        <x-slot:toolbar>
            @if($totalActionRequired > 0)
                <x-ui.status-chip tone="warning" class="ui-tabular-nums">
                    {{ trans_choice('purchasing.summary.actions_required', $totalActionRequired, ['count' => $totalActionRequired]) }}
                </x-ui.status-chip>
            @else
                <x-ui.status-chip tone="success">{{ __('purchasing.copy.no_items_require_action') }}</x-ui.status-chip>
            @endif
        </x-slot:toolbar>

        <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 op-queue-table tw:text-ui-sm">
            <thead>
                <tr>
                    <th scope="col">{{ __('purchasing.copy.operational_checklist_item') }}</th>
                    <th scope="col" class="tw:w-40 tw:text-center">{{ __('purchasing.copy.count_severity') }}</th>
                    <th scope="col">{{ __('purchasing.copy.description_workflow_impact') }}</th>
                    <th scope="col" class="tw:w-32 tw:text-end">{{ __('common.table.action') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($operationalChecks as $check)
                    @php
                        $checkTone = $check['class'] === 'danger' ? 'error' : ($check['class'] === 'warning' ? 'warning' : ($check['class'] === 'success' ? 'success' : 'info'));
                        $checkIconClass = $checkTone === 'error' ? 'tw:text-error' : ($checkTone === 'warning' ? 'tw:text-warning' : ($checkTone === 'success' ? 'tw:text-success' : 'tw:text-primary'));
                    @endphp
                    <tr>
                        <td>
                            <div class="tw:flex tw:items-center tw:gap-2.5">
                                <x-ui.icon :name="$check['icon']" size="md" class="{{ $checkIconClass }} tw:shrink-0" />
                                <span class="tw:font-bold tw:text-on-surface">{{ $check['label'] }}</span>
                            </div>
                        </td>
                        <td class="tw:text-center">
                            @if($check['count'] > 0)
                                <span class="ui-status-chip ui-status-chip--{{ $checkTone }} ui-tabular-nums">
                                    {{ trans_choice('purchasing.summary.pending_count', $check['count'], ['count' => $check['count']]) }}
                                </span>
                            @else
                                <span class="ui-status-chip ui-status-chip--neutral ui-tabular-nums">
                                    {{ __('purchasing.copy.0_safe') }}
                                </span>
                            @endif
                        </td>
                        <td class="tw:text-on-surface-variant tw:text-ui-xs">
                            {{ $check['description'] }}
                        </td>
                        <td class="tw:text-end">
                            <x-ui.row-action
                                :href="$check['url']"
                                :tone="$check['count'] > 0 ? 'primary' : 'neutral'"
                                :label="__('purchasing.copy.review')"
                                :context="$check['label']"
                            />
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <x-slot:cards>
            @foreach($operationalChecks as $check)
                @php
                    $checkTone = $check['class'] === 'danger' ? 'error' : ($check['class'] === 'warning' ? 'warning' : ($check['class'] === 'success' ? 'success' : 'info'));
                    $checkIconClass = $checkTone === 'error' ? 'tw:text-error' : ($checkTone === 'warning' ? 'tw:text-warning' : ($checkTone === 'success' ? 'tw:text-success' : 'tw:text-primary'));
                @endphp
                <x-ui.mobile-card
                    :title="$check['label']"
                    :subtitle="$check['description'] ?? null"
                >
                    <x-slot:statusSlot>
                        @if($check['count'] > 0)
                            <x-ui.status-chip :tone="$checkTone" class="ui-tabular-nums">
                                {{ trans_choice('purchasing.summary.pending_count', $check['count'], ['count' => $check['count']]) }}
                            </x-ui.status-chip>
                        @else
                            <x-ui.status-chip tone="neutral" class="ui-tabular-nums">
                                {{ __('purchasing.copy.0_safe') }}
                            </x-ui.status-chip>
                        @endif
                    </x-slot:statusSlot>

                    <x-slot:actions>
                        <x-ui.row-action
                            :href="$check['url']"
                            :tone="$check['count'] > 0 ? 'primary' : 'neutral'"
                            :label="__('purchasing.copy.review')"
                            :context="$check['label']"
                            class="tw:w-full tw:min-h-11"
                        />
                    </x-slot:actions>
                </x-ui.mobile-card>
            @endforeach
        </x-slot:cards>
    </x-ui.data-table>
        </x-slot:exceptions>

        <x-slot:metrics>
{{-- 2. Restrained Operational Summary Metric Strip --}}
    <div class="{{ \App\Support\Ui\Surface::flush() ? 'ui-surface--flush ui-flush-edge tw:grid tw:gap-px tw:bg-outline-variant tw:sm:grid-cols-2 tw:xl:grid-cols-4' : 'tw:grid tw:gap-px tw:overflow-hidden tw:rounded-ui-md tw:border tw:border-outline tw:bg-outline-variant tw:shadow-ui-surface tw:sm:grid-cols-2 tw:xl:grid-cols-4' }}" aria-label="{{ __('purchasing.copy.purchasing_operational_summary') }}">
        <x-ui.metric-card
            flat
            :label="__('purchasing.copy.active_requisitions')"
            :value="$regionalFormatter->number((string) ($prAktif), 'plain')"
            icon="clipboard-list"
            tone="neutral"
            :href="route('purchasing.requisitions.index', ['status' => 'submitted'])"
        />
        <x-ui.metric-card
            flat
            :label="__('purchasing.copy.waiting_for_quotation')"
            :value="$regionalFormatter->number((string) ($menungguPenawaran), 'plain')"
            icon="hourglass"
            tone="{{ $menungguPenawaran > 0 ? 'warning' : 'neutral' }}"
            :href="route('purchasing.requisitions.index', ['status' => 'bidding'])"
        />
        <x-ui.metric-card
            flat
            :label="__('purchasing.copy.active_purchase_orders')"
            :value="$regionalFormatter->number((string) ($poBerjalan), 'plain')"
            icon="receipt"
            tone="primary"
            :href="route('purchasing.purchase-orders.index', ['status' => 'active'])"
        />
        <x-ui.metric-card
            flat
            :label="__('purchasing.copy.arriving_this_week')"
            :value="$regionalFormatter->number((string) ($materialMingguIni), 'plain')"
            icon="truck"
            tone="{{ $materialMingguIni > 0 ? 'info' : 'neutral' }}"
            :href="route('purchasing.purchase-orders.index', ['status' => 'active', 'arrival' => 'this_week'])"
        />
    </div>
        </x-slot:metrics>

        <x-slot:analytics>
{{-- 3. Analytics & Quick Reference --}}
    <div class="ui-detail-split-grid tw:grid tw:items-start tw:gap-5 tw:lg:grid-cols-[minmax(0,1fr)_16rem]">
        {{-- PR Monthly Inflow Chart --}}
        <x-ui.card
            :title="__('purchasing.copy.purchase_requisitions_trend')"
            :description="__('purchasing.copy.monthly_creation_volume_over_the_past_6_month_window')"
            class="tw:min-w-0"
        >
            <x-ui.chart id="prChart" :label="__('purchasing.copy.purchase_requisition_volume_by_month')" :fallback="__('purchasing.copy.monthly_requisition_volume_trend_chart')" plot-class="tw:h-[16rem]">
                <x-slot:table>
                    <table class="ui-table ui-table--sm tw:align-middle tw:m-0 tw:text-ui-xs">
                        <caption class="tw:sr-only">{{ __('purchasing.copy.purchase_requisitions_trend') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('charts.columns.period') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('charts.columns.count') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($prPerBulan as $month)
                                <tr>
                                    <th scope="row" class="tw:font-normal">{{ $month['label'] }}</th>
                                    <td class="tw:text-end ui-tabular-nums">{{ $regionalFormatter->number((string) $month['count'], 'plain') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-slot:table>
            </x-ui.chart>
        </x-ui.card>

        {{-- PO Status Distribution & Exchange Rate --}}
        <div class="tw:grid tw:gap-5">
            <x-ui.card
                :title="__('purchasing.copy.po_workload_distribution')"
                :description="__('purchasing.copy.current_purchase_order_states')"
                class="tw:min-w-0"
            >
                @if(count($poStatusDist) > 0)
                    @php
                        // Ranked bars in one color: the status name carries the meaning, so two
                        // statuses never collapse into one hue (overdue vs claim needed).
                        $poStatusRows = collect($poStatusDist)->sortDesc()->map(fn ($count, $status) => [
                            'status' => $status,
                            'label' => \App\Support\StatusHelper::poLabel($status),
                            'count' => (int) $count,
                        ])->values();
                        $poStatusTotal = max(1, $poStatusRows->sum('count'));
                    @endphp
                    <x-ui.chart id="poStatusChart" :label="__('purchasing.copy.purchase_order_status_distribution')" :fallback="__('purchasing.copy.po_status_distribution_chart')" plot-class="tw:h-[12rem]">
                        <x-slot:table>
                            <table class="ui-table ui-table--sm tw:align-middle tw:m-0 tw:text-ui-xs">
                                <caption class="tw:sr-only">{{ __('purchasing.copy.po_workload_distribution') }}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('charts.columns.status') }}</th>
                                        <th scope="col" class="tw:text-end">{{ __('charts.columns.count') }}</th>
                                        <th scope="col" class="tw:text-end">{{ __('charts.columns.share') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($poStatusRows as $row)
                                        <tr>
                                            <th scope="row" class="tw:font-normal">{{ $row['label'] }}</th>
                                            <td class="tw:text-end ui-tabular-nums">{{ $regionalFormatter->number((string) $row['count'], 'plain') }}</td>
                                            <td class="tw:text-end ui-tabular-nums">{{ (int) round($row['count'] / $poStatusTotal * 100) }}%</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </x-slot:table>
                    </x-ui.chart>
                @else
                    <x-ui.empty-state icon="pie-chart" :title="__('purchasing.copy.no_po_status_data')" :description="__('purchasing.copy.status_distribution_will_appear_once_purchase_orders_are_created')" />
                @endif
            </x-ui.card>

            {{-- Exchange Rate Quick Reference --}}
            <x-ui.card :title="__('purchasing.copy.exchange_rate_benchmark')">
                <x-slot:actions>
                    <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-open="#kursModal">
                        <x-ui.icon name="square-pen" />
                        {{ __('purchasing.copy.update_rate') }}
                    </x-ui.button>
                </x-slot:actions>
                <div class="tw:grid tw:grid-cols-2 tw:gap-2">
                    @foreach(\App\Models\ExchangeRate::CURRENCIES as $currency)
                        @php $rate = $latestRates[$currency] ?? null; @endphp
                        <div>
                            <div class="tw:p-2.5 tw:bg-surface-low tw:border tw:border-outline-variant tw:rounded-ui-sm tw:text-center">
                                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ $currency }} → IDR</div>
                                <div class="tw:font-bold tw:text-on-surface tw:text-ui-base tw:mt-0.5">Rp {{ $rate ? $regionalFormatter->number(number_format($rate->rate_to_idr, 0, ',', '.'), 'indonesian') : '-' }}</div>
                            </div>
                        </div>
                    @endforeach
                </div>
                @php $lastRateUpdated = $latestRates->filter()->sortByDesc('valid_from')->first()?->valid_from; @endphp
                @if($lastRateUpdated)
                    <div class="tw:text-on-surface-variant tw:text-center tw:mt-2 tw:text-ui-xs">{{ __('purchasing.page.rate_updated', ['date' => $regionalFormatter->date($lastRateUpdated, 'human')]) }}</div>
                @endif
            </x-ui.card>
        </div>
    </div>
        </x-slot:analytics>

        <x-slot:recent_requisitions>
<x-ui.data-table :title="__('purchasing.copy.recent_requisitions')" :description="__('purchasing.copy.most_recently_created_purchase_requisitions')">
            <x-slot:toolbar>
                <x-ui.button :href="route('purchasing.requisitions.index')" variant="ghost" size="sm">
                    <span>{{ __('purchasing.copy.view_all') }}</span>
                    <x-ui.icon name="arrow-right" size="sm" />
                </x-ui.button>
            </x-slot:toolbar>
            <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-sm">
                <thead>
                    <tr>
                        <th scope="col">{{ __('purchasing.copy.pr_no') }}</th>
                        <th scope="col">{{ __('purchasing.copy.period') }}</th>
                        <th scope="col">{{ __('purchasing.copy.status') }}</th>
                        <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($prTerbaru as $pr)
                        <tr>
                            <td class="tw:font-bold tw:text-on-surface">{{ $pr->pr_number ?? __('purchasing.copy.draft') }}</td>
                            <td>{{ $pr->period->display_label ?? $pr->period->name }}</td>
                            <td><x-status-badge type="pr" :status="$pr->status" /></td>
                            <td class="tw:text-end">
                                <x-ui.row-action
                                    :href="\App\Support\PurchasingNavigation::toRoute('purchasing.requisitions.show', $pr)"
                                    :context="$pr->pr_number ?? __('purchasing.copy.draft')"
                                />
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="tw:text-center tw:text-on-surface-variant tw:py-3">{{ __('purchasing.copy.no_requisition_records_available') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </x-ui.data-table>
        </x-slot:recent_requisitions>

        <x-slot:arrivals>
<x-ui.data-table :title="__('purchasing.copy.upcoming_po_arrivals')" :description="__('purchasing.copy.active_orders_with_closest_estimated_arrival_dates')">
            <x-slot:toolbar>
                <x-ui.button :href="route('purchasing.purchase-orders.index')" variant="ghost" size="sm">
                    <span>{{ __('purchasing.copy.view_all_po') }}</span>
                    <x-ui.icon name="arrow-right" size="sm" />
                </x-ui.button>
            </x-slot:toolbar>
            <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-sm">
                <thead>
                    <tr>
                        <th scope="col">{{ __('purchasing.copy.po_no') }}</th>
                        <th scope="col">{{ __('purchasing.copy.supplier') }}</th>
                        <th scope="col">{{ __('purchasing.copy.estimated_arrival') }}</th>
                        <th scope="col">{{ __('purchasing.copy.status') }}</th>
                        <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($poTerdekat as $po)
                        <tr>
                            <td class="tw:font-bold tw:text-on-surface">{{ $po->po_number }}</td>
                            <td>{{ $po->supplier->name }}</td>
                            <td class="ui-tabular-nums">{{ $regionalFormatter->date($po->estimated_arrival, 'human') }}</td>
                            <td><x-status-badge type="po" :status="$po->status" :is-overdue="$po->is_overdue ?? false" /></td>
                            <td class="tw:text-end">
                                <x-ui.row-action
                                    :href="\App\Support\PurchasingNavigation::toRoute('purchasing.purchase-orders.show', $po)"
                                    :context="$po->po_number"
                                />
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="tw:text-center tw:text-on-surface-variant tw:py-3">{{ __('purchasing.copy.no_active_upcoming_purchase_orders') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </x-ui.data-table>
        </x-slot:arrivals>

        <x-slot:po_acknowledgements>
            <x-ui.data-table
                :title="__('dashboard.widgets.po_acknowledgement_queue')"
                :description="__('purchasing.po_ack.queue_description')"
                :empty="($pendingPoAcknowledgements ?? collect())->isEmpty()"
            >
                <x-slot:emptyState>
                    <x-ui.empty-state
                        icon="check-circle"
                        :title="__('purchasing.po_ack.queue_empty_title')"
                        :description="__('purchasing.po_ack.queue_empty_description')"
                    />
                </x-slot:emptyState>

                <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-xs tw:w-full">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('purchasing.copy.po_no') }}</th>
                            <th scope="col">{{ __('purchasing.copy.supplier') }}</th>
                            <th scope="col">{{ __('purchasing.po_ack.title') }}</th>
                            <th scope="col">{{ __('purchasing.po_ack.promised_date') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($pendingPoAcknowledgements ?? [] as $ackPo)
                            @php $ackStatus = $ackPo->acknowledgementStatusEnum(); @endphp
                            <tr>
                                <td class="ui-tabular-nums tw:font-semibold">{{ $ackPo->po_number }}</td>
                                <td>{{ $ackPo->supplier?->name ?? '—' }}</td>
                                <td><x-ui.status-chip :tone="$ackStatus->tone()">{{ $ackStatus->label() }}</x-ui.status-chip></td>
                                <td class="ui-tabular-nums">{{ $ackPo->supplier_promised_date ? $regionalFormatter->date($ackPo->supplier_promised_date) : '—' }}</td>
                                <td class="tw:text-end">
                                    <x-ui.row-action
                                        :href="route('purchasing.purchase-orders.show', $ackPo)"
                                        :label="__('purchasing.copy.review')"
                                        :context="$ackPo->po_number"
                                    />
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-ui.data-table>
        </x-slot:po_acknowledgements>
    </x-ui.dashboard-layout>
</div>

{{-- Exchange Rate Update Modal --}}
<dialog class="ui-native-dialog" id="kursModal" aria-labelledby="purchasingKursModalTitle" closedby="any">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <form action="{{ route('purchasing.kurs.update') }}" method="POST">
                @csrf
                <div class="modal-header">
                    <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="purchasingKursModalTitle">{{ __('purchasing.copy.update_exchange_rate') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('purchasing.copy.close') }}"></button>
                </div>
                <div class="modal-body">
                    <div class="tw:mb-3">
                        <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="exchange-rate-currency">{{ __('purchasing.copy.currency') }}</label>
                        <select name="currency" id="exchange-rate-currency" class="ui-select ui-select--sm" required>
                            @foreach(\App\Models\ExchangeRate::currencyOptions() as $code => $label)
                                <option value="{{ $code }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="tw:mb-3">
                        <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="exchange-rate-value">
                            {{ __('purchasing.copy.rate_to_idr') }}
                            <x-ui.icon name="info" class="tw:ms-1 tw:text-on-surface-variant" data-ui-tooltip="{{ __('purchasing.copy.new_exchange_rate_is_saved_as_a_new_historical_record_preserving_past_snapshots') }}" />
                        </label>
                        <input type="number" step="0.01" name="rate_to_idr" id="exchange-rate-value" class="ui-input ui-input--sm" required placeholder="16500">
                    </div>
                </div>
                <div class="modal-footer">
                    <x-ui.button type="submit" size="sm" class="tw:w-full">{{ __('purchasing.copy.save_rate') }}</x-ui.button>
                </div>
            </form>
        </div>
    </div>
</dialog>
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js" integrity="sha384-jb8JQMbMoBUzgWatfe6COACi2ljcDdZQ2OxczGA3bGNeWe+6DChMTBJemed7ZnvJ" crossorigin="anonymous"></script>
<script>
    // Wait for the deferred app module: before it, AdasiChart (tokens, tooltip, scales, a11y) is missing.
    document.addEventListener('DOMContentLoaded', function() {
        const chart = window.AdasiChart;
        if (!chart) return;

        const prCanvas = document.getElementById('prChart');
        if (prCanvas) {
            const scales = chart.getScales({ yMaxTicks: 5, yBeginAtZero: true });
            scales.y.ticks.precision = 0;
            new Chart(prCanvas, {
                type: 'bar',
                data: {
                    labels: @json(array_column($prPerBulan, 'label')),
                    datasets: [{
                        label: window.AdasiI18n.t('purchasing.js.requisitions'),
                        data: @json(array_column($prPerBulan, 'count')),
                        ...chart.barDataset({ index: 0 }),
                    }],
                },
                options: {
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: { display: false },
                        tooltip: chart.getTooltip({
                            callbacks: {
                                label: (ctx) => ' ' + window.AdasiI18n.choice('purchasing.js.requisition_count', Number(ctx.parsed.y), { count: chart.formatNumber(ctx.parsed.y) }),
                            },
                        }),
                    },
                    scales,
                },
            });
        }

        const poCanvas = document.getElementById('poStatusChart');
        if (poCanvas) {
            const rows = @json($poStatusRows ?? []);
            const scales = chart.getScales({ yBeginAtZero: true, xAutoSkip: false });
            new Chart(poCanvas, {
                type: 'bar',
                data: {
                    labels: rows.map((row) => row.label),
                    datasets: [{
                        label: @json(__('purchasing.copy.po_workload_distribution')),
                        data: rows.map((row) => row.count),
                        ...chart.barDataset({ index: 0, maxBarThickness: 18 }),
                    }],
                },
                options: {
                    indexAxis: 'y',
                    interaction: { mode: 'index', axis: 'y', intersect: false },
                    layout: { padding: { right: 32 } },
                    plugins: {
                        legend: { display: false },
                        adasiA11y: { summary: 'distribution' },
                        tooltip: chart.getTooltip({
                            callbacks: {
                                label: (ctx) => ' ' + window.AdasiI18n.choice('purchasing.js.purchase_order_count', Number(ctx.parsed.x), { count: chart.formatNumber(ctx.parsed.x) }),
                            },
                        }),
                    },
                    scales: {
                        x: { ...scales.y, ticks: { ...scales.y.ticks, precision: 0 } },
                        y: { ...scales.x },
                    },
                },
                plugins: [chart.valueLabels()],
            });
        }
    });
</script>
@endpush

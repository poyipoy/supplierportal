@extends('layouts.app')
@section('title', __('finance.closure.invoice_register_title'))
@section('page-title', $title ?? __('local_invoice.list.title'))

@section('content')
@php
    $isFlush = \App\Support\Ui\Surface::flush();
    $activeQueueTab = (string) ($filters['queue_tab'] ?? request('queue_tab', 'all'));
    if (! in_array($activeQueueTab, ['all', 'verification', 'ready_to_pay', 'paid'], true)) {
        $activeQueueTab = 'all';
    }
    $kpis = $workbenchSummary['kpis'] ?? [];
    $tabCounts = $workbenchSummary['tab_counts'] ?? ['all' => 0, 'verification' => 0, 'ready_to_pay' => 0, 'paid' => 0];
    $statusDonut = $workbenchSummary['status_donut'] ?? ['center_value' => 'Rp 0', 'center_sub' => '', 'slices' => []];
    $exceptionDonut = $workbenchSummary['exception_donut'] ?? ['center_value' => '0', 'center_sub' => '', 'slices' => []];
    $rawSupplierFilter = $filters['supplier'] ?? [];
    $selectedSupplierHashes = array_values(array_filter(
        array_map('strval', is_array($rawSupplierFilter) ? $rawSupplierFilter : [$rawSupplierFilter]),
        static fn (string $v): bool => trim($v) !== ''
    ));
    $supplierCollection = collect($suppliers ?? []);
    $selectedSupplierLabels = [];
    foreach ($selectedSupplierHashes as $supHash) {
        $supObj = $supplierCollection->firstWhere('hash', $supHash);
        if ($supObj) {
            $selectedSupplierLabels[$supHash] = (string) ($supObj->supplier?->company_name ?: $supObj->name);
        }
    }
    $gridExtraParams = array_filter([
        'q' => $filters['q'] ?? null,
        'supplier' => $selectedSupplierHashes !== [] ? $selectedSupplierHashes : null,
        'status' => $filters['status'] ?? null,
        'from' => $filters['from'] ?? null,
        'to' => $filters['to'] ?? null,
        'due_from' => $filters['due_from'] ?? null,
        'due_to' => $filters['due_to'] ?? null,
        'overdue' => ! empty($filters['overdue']) ? '1' : null,
        'overpayment_status' => ($filters['overpayment_status'] ?? 'all') !== 'all' ? $filters['overpayment_status'] : null,
        'queue_tab' => $activeQueueTab !== 'all' ? $activeQueueTab : null,
        'exception_bucket' => $filters['exception_bucket'] ?? null,
    ], static fn ($value): bool => $value !== null && $value !== '');
@endphp

@if($isFlush)
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:min-w-0">
    <x-ui.grid-page-title :title="$title ?? __('local_invoice.list.title')" />

    <x-ui.workbench-360
        id="financeInvoiceWorkbench360"
        company-name="PT ASTRA DAIDO STEEL INDONESIA"
        :summary-url="$workbenchSummaryUrl ?? route('finance.invoices.summary')"
        :grid-id="$gridId ?? 'financeInvoicesGrid'"
        :initial-summary="$workbenchSummary ?? []"
        :i18n="['no_data' => __('charts.js.summary_empty')]"
    >
        <x-slot:overview>
            <div class="ui-workbench360__left">
                <h2 class="ui-workbench360__section-heading">{{ __('finance.workbench.invoice_filter') }}</h2>

                <form
                    id="invoiceFilterForm"
                    data-workbench-filter-form
                    action="{{ url()->current() }}"
                    method="GET"
                    class="ui-workbench360__filter-grid"
                    aria-label="{{ __('local_invoice.filters.controls') }}"
                >
                    <input type="hidden" name="status" value="{{ $filters['status'] ?? '' }}">
                    <input type="hidden" name="exception_bucket" value="{{ $filters['exception_bucket'] ?? '' }}">
                    <input type="hidden" name="queue_tab" value="{{ $activeQueueTab !== 'all' ? $activeQueueTab : '' }}">
                    <input type="hidden" name="overpayment_status" data-default-value="all" value="{{ $filters['overpayment_status'] ?? 'all' }}">

                    <div class="ui-workbench360__filter-fields">
                        <div class="ui-workbench360__field">
                            <label for="invoice-supplier" class="ui-workbench360__field-label">{{ __('local_invoice.labels.supplier') }}</label>
                            <div class="ui-workbench360__field-control">
                                <x-ui.browse-field
                                    entity="suppliers"
                                    name="supplier"
                                    id="invoice-supplier"
                                    mode="multi"
                                    context="local"
                                    value-key="hash"
                                    :multi-values="$selectedSupplierHashes"
                                    :multi-labels="$selectedSupplierLabels"
                                    :placeholder="__('local_invoice.labels.all_suppliers')"
                                    class="ui-workbench360__control--md"
                                />
                            </div>
                        </div>

                        <div class="ui-workbench360__field">
                            <label for="invoice-search" class="ui-workbench360__field-label">{{ __('finance.workbench.source_document') }}</label>
                            <div class="ui-workbench360__field-control">
                                <x-ui.browse-field
                                    entity="source_documents"
                                    name="q"
                                    id="invoice-search"
                                    mode="text"
                                    :multiple="true"
                                    :value="$filters['q'] ?? ''"
                                    :placeholder="__('local_invoice.filters.search')"
                                    :maxlength="255"
                                    class="ui-workbench360__control--md"
                                />
                            </div>
                        </div>

                        <div class="ui-workbench360__field">
                            <span class="ui-workbench360__field-label">{{ __('local_invoice.filters.submission_range') }}</span>
                            <div class="ui-workbench360__field-control">
                                <x-ui.date-range-picker
                                    id="invoice-submitted-range"
                                    start-name="from"
                                    end-name="to"
                                    :start-label="__('local_invoice.filters.submitted_from')"
                                    :end-label="__('local_invoice.filters.submitted_to')"
                                    :start-value="$filters['from'] ?? null"
                                    :end-value="$filters['to'] ?? null"
                                    :compact="true"
                                    class="ui-date-range-picker--single-line ui-workbench360__control--range"
                                />
                            </div>
                        </div>

                        <div class="ui-workbench360__field">
                            <span class="ui-workbench360__field-label">{{ __('local_invoice.filters.due_range') }}</span>
                            <div class="ui-workbench360__field-control">
                                <x-ui.date-range-picker
                                    id="invoice-due-range"
                                    start-name="due_from"
                                    end-name="due_to"
                                    :start-label="__('local_invoice.filters.due_from')"
                                    :end-label="__('local_invoice.filters.due_to')"
                                    :start-value="$filters['due_from'] ?? null"
                                    :end-value="$filters['due_to'] ?? null"
                                    :compact="true"
                                    class="ui-date-range-picker--single-line ui-workbench360__control--range"
                                />
                                <label
                                    for="overdue"
                                    class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:cursor-pointer tw:whitespace-nowrap"
                                >
                                    <input
                                        class="ui-check tw:m-0 tw:cursor-pointer"
                                        type="checkbox"
                                        id="overdue"
                                        name="overdue"
                                        value="1"
                                        @checked(! empty($filters['overdue']))
                                    >
                                    <span>{{ __('local_invoice.filters.overdue') }}</span>
                                </label>
                            </div>
                        </div>

                        <div id="invoiceFilterChips" class="ui-workbench360__filter-chips tw:flex tw:flex-wrap tw:items-center tw:gap-1.5"></div>
                    </div>

                    <div class="ui-workbench360__filter-actions">
                        <x-ui.button type="submit" variant="primary" size="sm" class="tw:w-full tw:justify-center">
                            {{ __('finance.workbench.apply_filter') }}
                        </x-ui.button>
                        <x-ui.button type="button" variant="outline-primary" size="sm" data-workbench-show-all class="tw:w-full tw:justify-center">
                            {{ __('finance.workbench.show_all') }}
                        </x-ui.button>
                    </div>
                </form>

                <div class="ui-workbench360__kpis" role="region" aria-label="{{ __('finance.workbench.kpi_summary') }}">
                    <div class="ui-workbench360__kpi-tile">
                        <span class="ui-workbench360__kpi-value ui-tabular-nums" data-workbench-kpi="dpp">{{ $kpis['dpp_formatted'] ?? 'Rp 0' }}</span>
                        <span class="ui-workbench360__kpi-label">{{ __('finance.workbench.kpi_dpp') }}</span>
                    </div>
                    <div class="ui-workbench360__kpi-tile">
                        <span class="ui-workbench360__kpi-value ui-tabular-nums" data-workbench-kpi="ppn">{{ $kpis['verified_ppn_formatted'] ?? 'Rp 0' }}</span>
                        <span class="ui-workbench360__kpi-label">{{ __('finance.workbench.kpi_ppn') }}</span>
                    </div>
                    <div class="ui-workbench360__kpi-tile">
                        <span class="ui-workbench360__kpi-value ui-tabular-nums" data-workbench-kpi="pph">{{ $kpis['withholding_pph_formatted'] ?? 'Rp 0' }}</span>
                        <span class="ui-workbench360__kpi-label">{{ __('finance.workbench.kpi_pph') }}</span>
                    </div>
                    <div class="ui-workbench360__kpi-tile">
                        <span class="ui-workbench360__kpi-value ui-tabular-nums" data-workbench-kpi="net">{{ $kpis['net_payable_formatted'] ?? 'Rp 0' }}</span>
                        <span class="ui-workbench360__kpi-label">{{ __('finance.workbench.kpi_net_payable') }}</span>
                    </div>
                    <button
                        type="button"
                        class="ui-workbench360__kpi-tile ui-workbench360__kpi-tile--danger ui-focus-ring {{ ! empty($filters['overdue']) ? 'is-active' : '' }}"
                        data-workbench-kpi-card="overdue"
                        aria-pressed="{{ ! empty($filters['overdue']) ? 'true' : 'false' }}"
                    >
                        <span class="ui-workbench360__kpi-value ui-tabular-nums" data-workbench-kpi="overdue_count">{{ $kpis['overdue_count'] ?? 0 }}</span>
                        <span class="ui-workbench360__kpi-label">{{ __('finance.workbench.kpi_overdue') }}</span>
                        <span class="ui-workbench360__kpi-sub ui-tabular-nums" data-workbench-kpi="overdue_amount">{{ $kpis['overdue_amount_formatted'] ?? 'Rp 0' }}</span>
                    </button>
                </div>
            </div>

            <div class="ui-workbench360__charts">
                <div class="ui-workbench360__donut-card" data-workbench-donut="status">
                    <h2 class="ui-workbench360__donut-title">{{ __('finance.workbench.status_chart_title') }}</h2>
                    <x-ui.chart
                        id="financeStatusDonutChart"
                        :label="__('finance.workbench.status_chart_title')"
                        plot-class="tw:h-36"
                        :hint="false"
                        :summary-sr-only="true"
                    >
                        <x-slot:overlay>
                            <div class="ui-workbench360__donut-center">
                                <span class="ui-workbench360__donut-center-value ui-tabular-nums" data-workbench-donut-center>{{ $statusDonut['center_value'] ?? 'Rp 0' }}</span>
                                <span class="ui-workbench360__donut-center-sub" data-workbench-donut-sub>{{ $statusDonut['center_sub'] ?? '' }}</span>
                            </div>
                        </x-slot:overlay>
                    </x-ui.chart>
                    <div class="ui-workbench360__legend" data-workbench-donut-legend></div>
                </div>

                <div class="ui-workbench360__donut-card" data-workbench-donut="exception">
                    <h2 class="ui-workbench360__donut-title">{{ __('finance.workbench.exception_chart_title') }}</h2>
                    <x-ui.chart
                        id="financeExceptionDonutChart"
                        :label="__('finance.workbench.exception_chart_title')"
                        plot-class="tw:h-36"
                        :hint="false"
                        :summary-sr-only="true"
                    >
                        <x-slot:overlay>
                            <div class="ui-workbench360__donut-center">
                                <span class="ui-workbench360__donut-center-value ui-tabular-nums" data-workbench-donut-center>{{ $exceptionDonut['center_value'] ?? '0' }}</span>
                                <span class="ui-workbench360__donut-center-sub" data-workbench-donut-sub>{{ $exceptionDonut['center_sub'] ?? '' }}</span>
                            </div>
                        </x-slot:overlay>
                    </x-ui.chart>
                    <div class="ui-workbench360__legend" data-workbench-donut-legend></div>
                </div>
            </div>
        </x-slot:overview>

        <x-slot:tabs>
            <div role="tablist" aria-label="{{ __('finance.workbench.queue_tabs_label') }}" class="tw:flex tw:items-center tw:gap-1">
                @foreach([
                    'all' => __('finance.workbench.tab_all'),
                    'verification' => __('finance.workbench.tab_verification'),
                    'ready_to_pay' => __('finance.workbench.tab_ready_to_pay'),
                    'paid' => __('finance.workbench.tab_paid'),
                ] as $tabKey => $tabLabel)
                    <button
                        type="button"
                        role="tab"
                        id="finance-workbench-tab-{{ $tabKey }}"
                        data-workbench-tab="{{ $tabKey }}"
                        aria-selected="{{ $activeQueueTab === $tabKey ? 'true' : 'false' }}"
                        tabindex="{{ $activeQueueTab === $tabKey ? '0' : '-1' }}"
                        class="ui-workbench360__tab ui-focus-ring {{ $activeQueueTab === $tabKey ? 'is-active' : '' }}"
                    >
                        <span>{{ $tabLabel }}</span>
                        <span class="ui-workbench360__tab-count ui-tabular-nums" data-workbench-tab-count="{{ $tabKey }}">{{ $tabCounts[$tabKey] ?? 0 }}</span>
                    </button>
                @endforeach
            </div>
        </x-slot:tabs>

        @include('local-invoices.table', [
            'invoices' => $invoices,
            'portal' => 'finance',
            'gridTitle' => $title ?? __('local_invoice.list.title'),
            'gridCommandBar' => true,
            'gridInitialExtraParams' => $gridExtraParams,
            'gridReferences' => [
                ['icon' => 'layout-dashboard', 'href' => route('finance.dashboard'), 'label' => __('common.labels_review.dashboard')],
                ['icon' => 'wallet', 'href' => route('finance.drp.supplier'), 'label' => __('finance.copy_review.manage_drp')],
            ],
            'gridHelp' => __('finance.labels.invoice_list_help'),
        ])
    </x-ui.workbench-360>
</div>
@else
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-3 tw:min-w-0">
    <x-ui.grid-page-title :title="$title ?? __('local_invoice.list.title')" />

    @include('local-invoices.filters', ['gridMode' => true])

    @include('local-invoices.table', [
        'invoices' => $invoices,
        'portal' => 'finance',
        'gridTitle' => $title ?? __('local_invoice.list.title'),
        'gridCommandBar' => true,
        'gridInitialExtraParams' => $gridExtraParams,
        'gridReferences' => [
            ['icon' => 'layout-dashboard', 'href' => route('finance.dashboard'), 'label' => __('common.labels_review.dashboard')],
            ['icon' => 'wallet', 'href' => route('finance.drp.supplier'), 'label' => __('finance.copy_review.manage_drp')],
        ],
        'gridHelp' => __('finance.labels.invoice_list_help'),
    ])
</div>
@endif
@endsection

@push('scripts')
    @if(\App\Support\Ui\Surface::flush())
        <script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js" integrity="sha384-jb8JQMbMoBUzgWatfe6COACi2ljcDdZQ2OxczGA3bGNeWe+6DChMTBJemed7ZnvJ" crossorigin="anonymous"></script>
    @else
        @include('local-invoices._grid_filter_script')
    @endif
@endpush

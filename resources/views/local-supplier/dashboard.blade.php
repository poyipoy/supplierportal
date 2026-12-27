@extends('layouts.app')
@section('title', __('local_invoice.dashboard.title'))
@section('page-title', __('local_invoice.dashboard.page_heading'))

@section('content')
@php
    $count = static fn (int $value): string => $regionalFormatter->number((string) $value, 'plain');
    $totalInvoices = (int) $counts->sum();
    $inProgress = (int) (($counts['SUBMITTED'] ?? 0) + ($counts['WAITING_PHYSICAL_DOCUMENT'] ?? 0) + ($counts['UNDER_VERIFICATION'] ?? 0) + ($counts['UNDER_REVIEW'] ?? 0));
    $needRevision = (int) ($counts['NEED_REVISION'] ?? 0);
    $readyToPay = (int) (($counts['READY_TO_PAY'] ?? 0) + ($counts['APPROVED'] ?? 0) + ($counts['PAYMENT_SCHEDULED'] ?? 0));
    $completed = (int) (($counts['PAID'] ?? 0) + ($counts['COMPLETED'] ?? 0));
@endphp

<div @class(['tw:grid', 'tw:gap-5' => ! \App\Support\Ui\Surface::flush()])>
    <x-ui.infor-session-bar
        :title="__('local_invoice.dashboard.heading')"
        :description="__('dashboard.infor.supplier_local.description')"
        :eyebrow="__('local_invoice.dashboard.eyebrow')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('local-supplier.invoices.index')" variant="outline" size="sm">
                <x-ui.icon name="list" size="sm" />
                <span>{{ __('local_invoice.dashboard.all') }}</span>
            </x-ui.button>
            @if($supplierAuditInvoiceBlock ?? null)
                <x-ui.button :href="route('local-supplier.supplier-audits.edit', $supplierAuditInvoiceBlock)" variant="outline-primary" size="sm">
                    <x-ui.icon name="clipboard-check" size="sm" />
                    <span>{{ __('supplier_audit.invoice_block.banner_action') }}</span>
                </x-ui.button>
            @endif
            <x-ui.button
                :href="route('local-supplier.invoices.create')"
                :disabled="(bool) ($supplierAuditInvoiceBlock ?? null)"
                :title="$supplierAuditInvoiceBlockReason ?? null"
                :aria-describedby="($supplierAuditInvoiceBlock ?? null) ? 'supplierAuditInvoiceBlockMessage' : null"
                variant="primary"
                size="sm"
            >
                <x-ui.icon name="plus" size="sm" />
                <span>{{ __('local_invoice.actions.submit') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.infor-session-bar>

    @include('local-supplier.supplier-audits._invoice-block-banner')

    <div class="ui-infor-figures">
        <x-ui.dashboard-layout audience="supplier.local">
            <x-slot:statuses>
                <x-ui.infor-figure-group
                    id="localSupplierStatusHeading"
                    :title="__('dashboard.infor.supplier_local.group_statuses')"
                    :columns="5"
                    wide-list
                >
                    <x-ui.infor-figure-tile
                        :value="$count($totalInvoices)"
                        :label="__('local_invoice.dashboard.submitted')"
                        tone="info"
                        :href="route('local-supplier.invoices.index')"
                    />
                    <x-ui.infor-figure-tile
                        :value="$count($inProgress)"
                        :label="__('local_invoice.dashboard.processing')"
                        :tone="$inProgress > 0 ? 'warning' : 'neutral'"
                        :href="route('local-supplier.invoices.index')"
                    />
                    <x-ui.infor-figure-tile
                        :value="$count($needRevision)"
                        :label="__('local_invoice.dashboard.revision')"
                        :primary="$needRevision > 0"
                        :tone="$needRevision > 0 ? 'error' : 'neutral'"
                        :href="route('local-supplier.invoices.index', ['status' => 'NEED_REVISION'])"
                    />
                    <x-ui.infor-figure-tile
                        :value="$count($readyToPay)"
                        :label="__('local_invoice.labels.ready_to_pay')"
                        tone="success"
                        :href="route('local-supplier.invoices.index')"
                    />
                    <x-ui.infor-figure-tile
                        :value="$count($completed)"
                        :label="__('local_invoice.labels.completed')"
                        :href="route('local-supplier.invoices.index', ['status' => 'PAID'])"
                    />
                </x-ui.infor-figure-group>
            </x-slot:statuses>

            <x-slot:company>
                <div class="ui-infor-meta-strip">
                    <div class="ui-infor-meta-strip__items">
                        <x-ui.icon name="building-2" size="sm" class="tw:text-primary tw:shrink-0" aria-hidden="true" />
                        <span class="ui-infor-meta-strip__val">{{ auth()->user()->supplier?->company_name ?: auth()->user()->name }}</span>
                        @if(auth()->user()->supplier?->npwp)
                            <span class="ui-infor-meta-strip__item ui-tabular-nums">
                                <span class="ui-infor-meta-strip__key">NPWP:</span>
                                <span>{{ auth()->user()->supplier->npwp }}</span>
                            </span>
                        @endif
                    </div>
                    <x-ui.button
                        :href="route('local-supplier.invoices.create')"
                        :disabled="(bool) ($supplierAuditInvoiceBlock ?? null)"
                        :title="$supplierAuditInvoiceBlockReason ?? null"
                        :aria-describedby="($supplierAuditInvoiceBlock ?? null) ? 'supplierAuditInvoiceBlockMessage' : null"
                        variant="outline"
                        size="sm"
                    >
                        <x-ui.icon name="upload-cloud" size="sm" />
                        <span>{{ __('local_invoice.actions.upload_new') }}</span>
                    </x-ui.button>
                </div>
            </x-slot:company>

            <x-slot:analytics>
                <section class="ui-infor-group ui-infor-deferred-region" aria-labelledby="localSupplierBillingHeading" data-ops-analytics-root>
                    <h2 class="ui-infor-group__title" id="localSupplierBillingHeading">{{ __('dashboard.infor.supplier_local.group_billing') }}</h2>
                    <script type="application/json" data-ops-analytics-i18n>@json(array_merge(__('charts.operations'), __('charts.legend')))</script>
                    <x-ui.chart
                        id="localSupplierBillingTrendChart"
                        :label="__('charts.operations.local_supplier_billing_title')"
                        :title="__('charts.operations.local_supplier_billing_title')"
                        :subtitle="__('charts.operations.local_supplier_billing_subtitle')"
                        formula-version="local-supplier-billing-v1.0"
                        :methodology="__('charts.operations.local_supplier_billing_methodology')"
                        :analytics-endpoint="route('local-supplier.analytics.own-invoices')"
                        analytics-kind="operations-local-supplier-billing"
                        export-filename="local-supplier-monthly-billing"
                        :deferred="true"
                        :show-toolbar="true"
                        :show-csv-export="true"
                        :empty-message="__('charts.operations.empty_local_supplier_billing')"
                        plot-class="tw:h-56"
                    >
                        <x-slot:scope>6M</x-slot:scope>
                        <x-slot:table>
                            <table class="ui-table tw:w-full tw:m-0">
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('charts.columns.period') }}</th>
                                        <th scope="col">{{ __('charts.operations.col_invoices') }}</th>
                                        <th scope="col">{{ __('charts.operations.label_paid') }}</th>
                                        <th scope="col">{{ __('charts.operations.label_ready_to_pay') }}</th>
                                        <th scope="col">{{ __('charts.operations.label_in_progress') }}</th>
                                        <th scope="col">{{ __('charts.scorecard.col_total') }}</th>
                                    </tr>
                                </thead>
                                <tbody data-adasi-chart-table-body></tbody>
                            </table>
                        </x-slot:table>
                    </x-ui.chart>
                </section>
            </x-slot:analytics>

            <x-slot:invoices>
                <x-ui.data-table
                    :title="__('finance.labels.invoices_recent')"
                    :description="__('finance.labels.invoice_mine_help')"
                >
                    <x-slot:toolbar>
                        <x-ui.button :href="route('local-supplier.invoices.index')" variant="outline" size="sm">
                            <span>{{ __('local_invoice.dashboard.all') }}</span>
                            <x-ui.icon name="arrow-right" size="sm" />
                        </x-ui.button>
                    </x-slot:toolbar>

                    @include('local-invoices.table', ['portal' => 'local-supplier', 'payments' => false])
                </x-ui.data-table>
            </x-slot:invoices>
        </x-ui.dashboard-layout>
    </div>
</div>
@endsection

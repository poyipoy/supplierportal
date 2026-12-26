@extends('layouts.app')
@section('title', __('local_procurement.line_detail.transfer_title', ['seq' => $transfer->sequence_no, 'invoice' => $invoice->invoice_number]))
@section('page-title', __('local_procurement.line_detail.transfer_heading', ['seq' => $transfer->sequence_no]))

@section('content')
@php
    $isPrimary = $transfer->transfer_type === \App\Models\LocalInvoicePaymentTransfer::TYPE_PRIMARY;
    $typeLabel = $isPrimary ? __('local_invoice.labels.primary_transfer') : __('local_invoice.labels.correction_transfer');
    $typeTone = $isPrimary ? 'info' : 'warning';
    $topTabs = [
        ['id' => 'transfer-info', 'label' => __('local_procurement.line_detail.tab_transfer')],
        ['id' => 'transfer-settlement', 'label' => __('local_procurement.line_detail.tab_settlement_context')],
    ];
@endphp

<x-ui.record-workspace
    id="invoice-transfer-ws"
    storage-key="local.invoice.transfer"
    variant="single"
    :top-tabs="$topTabs"
    top-active="transfer-info"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="invoice-transfer-menu"
            :title="__('local_procurement.line_detail.transfer_heading', ['seq' => $transfer->sequence_no])"
            :eyebrow="$invoice->invoice_number"
            :breadcrumbs="[
                $invoice->invoice_number => $invoiceUrl,
                '#'.$transfer->sequence_no => null,
            ]"
            :record-nav="$recordNav"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="$typeTone" size="md">{{ $typeLabel }}</x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                @if($adviceUrl)
                    <x-ui.button :href="$adviceUrl" variant="outline" size="sm" data-pdf-preview>
                        <x-ui.icon name="file-text" size="sm" />
                        <span>{{ __('local_invoice.actions.payment_advice') }}</span>
                    </x-ui.button>
                @endif
                <x-ui.button :href="$invoiceUrl" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('local_procurement.line_detail.back_to_invoice') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>

        <aside class="ui-record-line-context" aria-label="{{ __('local_procurement.line_detail.invoice_context') }}">
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_invoice.receipt.invoice_number') }}</span>
                <span class="ui-record-line-context__value ui-tabular-nums">{{ $invoice->invoice_number }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_invoice.labels.supplier') }}</span>
                <span class="ui-record-line-context__value">{{ $invoice->supplier?->supplier?->company_name ?: ($invoice->supplier?->name ?? '-') }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_invoice.labels.status') }}</span>
                <span class="ui-record-line-context__value">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localInvoiceTone($invoice->status)" size="sm">
                        {{ \App\Support\StatusHelper::localInvoiceLabel($invoice->status) }}
                    </x-ui.status-chip>
                </span>
            </div>
        </aside>
    </x-slot:header>

    <x-ui.record-pane id="transfer-info" :active="true">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('local_procurement.line_detail.tab_transfer')">
                <x-ui.record-field :label="__('local_invoice.labels.transfer_type')">
                    <x-ui.status-chip :tone="$typeTone" size="sm">{{ $typeLabel }}</x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('finance.payment.transfer_date')" :value="$transfer->transfer_date ? $regionalFormatter->date($transfer->transfer_date, 'human') : '-'" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.detail.bank_reference')" :value="$transfer->transfer_reference ?: '-'" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.detail.received_amount')" :value="'Rp '.$regionalFormatter->number(number_format((float) $transfer->amount, 0, ',', '.'), 'indonesian')" :numeric="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('local_invoice.detail.remarks')">
                <x-ui.record-field :label="__('finance.payment.correction_reason')" :value="$transfer->correction_reason ?: '-'" :wide="true" />
                <x-ui.record-field :label="__('local_invoice.detail.remarks')" :value="$transfer->notes ?: '-'" :wide="true" />
                <x-ui.record-field :label="__('common.record_workspace.created')" :value="$transfer->created_at ? $regionalFormatter->timestamp($transfer->created_at, 'datetime') : '-'" :numeric="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="transfer-settlement">
        <x-ui.record-columns :count="1">
            <x-ui.record-fields :title="__('local_procurement.line_detail.tab_settlement_context')">
                <x-ui.record-field :label="__('local_invoice.labels.status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($payment->status)" size="sm">
                        {{ \App\Support\StatusHelper::localFinanceLabel($payment->status) }}
                    </x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_invoice.labels.total_received')" :value="'Rp '.$regionalFormatter->number(number_format((float) $payment->actual_paid_total, 0, ',', '.'), 'indonesian')" :numeric="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>
</x-ui.record-workspace>
@endsection

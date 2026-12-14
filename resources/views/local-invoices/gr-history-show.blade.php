@extends('layouts.app')
@section('title', __('local_procurement.line_detail.gr_history_title', ['number' => $history->gr_number_snapshot, 'invoice' => $invoice->invoice_number]))
@section('page-title', __('local_procurement.line_detail.gr_history_heading', ['number' => $history->gr_number_snapshot]))

@section('content')
@php
    $qtyRaw = $history->gr_qty_snapshot ?? $history->goodsReceipt?->qty;
    $qtyFormatted = $qtyRaw !== null ? rtrim(rtrim(number_format((float) $qtyRaw, 4, ',', '.'), '0'), ',') : '-';
    $grDate = $history->goodsReceipt?->gr_date;
    $tone = $history->state === 'CONSUMED' ? 'success' : ($history->state === 'RELEASED' ? 'neutral' : 'warning');
    $topTabs = [
        ['id' => 'gr-hist-alloc', 'label' => __('local_procurement.line_detail.tab_allocation')],
        ['id' => 'gr-hist-snap', 'label' => __('local_procurement.line_detail.tab_snapshots')],
    ];
@endphp

<x-ui.record-workspace
    id="invoice-gr-history-ws"
    storage-key="local.invoice.gr-history"
    variant="single"
    :top-tabs="$topTabs"
    top-active="gr-hist-alloc"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="invoice-gr-history-menu"
            :title="__('local_procurement.line_detail.gr_history_heading', ['number' => $history->gr_number_snapshot])"
            :eyebrow="$invoice->invoice_number"
            :breadcrumbs="[
                $invoice->invoice_number => $invoiceUrl,
                $history->gr_number_snapshot => null,
            ]"
            :record-nav="$recordNav"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="$tone" size="md">
                    {{ \App\Support\StatusHelper::localFinanceLabel($history->state) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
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
                <span class="ui-record-line-context__label">{{ __('local_procurement.record.po_number') }}</span>
                <span class="ui-record-line-context__value ui-tabular-nums">{{ $history->purchaseOrder?->po_number ?? $invoice->po_number }}</span>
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

    <x-ui.record-pane id="gr-hist-alloc" :active="true">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('local_procurement.line_detail.tab_allocation')">
                <x-ui.record-field :label="__('local_invoice.detail.gr_number')" :value="$history->gr_number_snapshot" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.labels.gr_date')" :value="$grDate ? $regionalFormatter->date($grDate, 'human') : '-'" :numeric="true" />
                <x-ui.record-field :label="__('common.fields.qty')" :value="$qtyFormatted" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.labels.uom')" :value="$history->gr_uom_snapshot ?? '-'" />
                <x-ui.record-field :label="__('local_invoice.labels.status')">
                    <x-ui.status-chip :tone="$tone" size="sm">{{ \App\Support\StatusHelper::localFinanceLabel($history->state) }}</x-ui.status-chip>
                </x-ui.record-field>
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                @if($includeAmount)
                    <x-ui.record-field :label="__('local_procurement.line_detail.gr_amount_snapshot')" :value="$history->gr_amount_snapshot !== null ? 'Rp '.$regionalFormatter->money($history->gr_amount_snapshot) : '-'" :numeric="true" />
                @endif
                <x-ui.record-field :label="__('local_procurement.labels.po_description')" :value="$history->goodsReceipt?->description ?: '-'" :wide="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="gr-hist-snap">
        <x-ui.record-columns :count="1">
            <x-ui.record-fields :title="__('local_procurement.line_detail.tab_snapshots')">
                <x-ui.record-field :label="__('local_procurement.line_detail.reserved_at')" :value="$history->reserved_at ? $regionalFormatter->timestamp($history->reserved_at, 'datetime') : '-'" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.line_detail.consumed_at')" :value="$history->consumed_at ? $regionalFormatter->timestamp($history->consumed_at, 'datetime') : '-'" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.line_detail.released_at')" :value="$history->released_at ? $regionalFormatter->timestamp($history->released_at, 'datetime') : '-'" :numeric="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>
</x-ui.record-workspace>
@endsection

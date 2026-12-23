@extends('layouts.app')
@section('title', __('local_procurement.line_detail.gr_title', ['number' => $goodsReceipt->gr_number, 'po' => $purchaseOrder->po_number]))
@section('page-title', __('local_procurement.line_detail.gr_heading', ['number' => $goodsReceipt->gr_number]))

@section('content')
@php
    $topTabs = [
        ['id' => 'gr-general', 'label' => __('local_procurement.line_detail.tab_general')],
        ['id' => 'gr-invoice-doc', 'label' => __('local_procurement.line_detail.tab_invoice_doc')],
    ];
    $sourceCode = strtoupper((string) ($goodsReceipt->source ?: 'MANUAL'));
@endphp

<x-ui.record-workspace
    id="local-gr-ws"
    storage-key="local.gr.line"
    variant="single"
    :top-tabs="$topTabs"
    top-active="gr-general"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="local-gr-menu"
            :title="__('local_procurement.line_detail.gr_heading', ['number' => $goodsReceipt->gr_number])"
            :eyebrow="$purchaseOrder->po_number"
            :breadcrumbs="[
                $purchaseOrder->po_number => $poUrl,
                $goodsReceipt->gr_number => null,
            ]"
            :record-nav="$recordNav"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($goodsReceipt->status)" size="md">
                    {{ \App\Support\StatusHelper::localFinanceLabel($goodsReceipt->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="$poUrl" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('local_procurement.line_detail.back_to_po') }}</span>
                </x-ui.button>
                @if($invoiceUrl && $goodsReceipt->currentInvoice)
                    <x-ui.button :href="$invoiceUrl" variant="primary" size="sm" data-drill-link>
                        <x-ui.icon name="external-link" size="sm" />
                        <span>{{ $goodsReceipt->currentInvoice->invoice_number }}</span>
                    </x-ui.button>
                @endif
                @if($documentUrl)
                    <x-ui.button :href="$documentUrl" data-pdf-preview variant="outline" size="sm">
                        <x-ui.icon name="file-text" size="sm" />
                        <span>{{ __('local_procurement.gr_documents.view', ['number' => $goodsReceipt->gr_number]) }}</span>
                    </x-ui.button>
                @endif
            </x-slot:actions>
        </x-ui.page-header>

        <aside class="ui-record-line-context" aria-label="{{ __('local_procurement.line_detail.po_context') }}">
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_procurement.record.po_number') }}</span>
                <span class="ui-record-line-context__value ui-tabular-nums">{{ $purchaseOrder->po_number }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_invoice.labels.supplier') }}</span>
                <span class="ui-record-line-context__value">{{ $purchaseOrder->supplier?->supplier?->company_name ?: ($purchaseOrder->supplier?->name ?? '-') }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_invoice.labels.status') }}</span>
                <span class="ui-record-line-context__value">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($purchaseOrder->status)" size="sm">
                        {{ \App\Support\StatusHelper::localFinanceLabel($purchaseOrder->status) }}
                    </x-ui.status-chip>
                </span>
            </div>
        </aside>
    </x-slot:header>

    <x-ui.record-pane id="gr-general" :active="true">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('local_procurement.line_detail.tab_general')">
                <x-ui.record-field :label="__('local_procurement.surface.gr_number')" :value="$goodsReceipt->gr_number" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.labels.gr_date')" :value="$goodsReceipt->gr_date ? $regionalFormatter->date($goodsReceipt->gr_date, 'human') : '-'" :numeric="true" />
                <x-ui.record-field :label="__('common.fields.qty')" :value="\App\Models\LocalGoodsReceipt::formatQuantity($goodsReceipt->qty)" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.labels.uom')" :value="$goodsReceipt->uom ?: '-'" />
                <x-ui.record-field :label="__('local_invoice.labels.status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($goodsReceipt->status)" size="sm">
                        {{ \App\Support\StatusHelper::localFinanceLabel($goodsReceipt->status) }}
                    </x-ui.status-chip>
                </x-ui.record-field>
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('local_procurement.labels.po_description')" :value="$goodsReceipt->description ?: '-'" :wide="true" />
                @if(! $readOnly)
                    <x-ui.record-field :label="__('local_procurement.po_record.source')" :value="__('local_procurement.sources.'.strtolower($sourceCode))" />
                    <x-ui.record-field :label="__('common.record_workspace.notes')" :value="$goodsReceipt->notes ?: '-'" :wide="true" />
                @endif
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="gr-invoice-doc">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('local_procurement.record.tab_invoices')">
                <x-ui.record-field :label="__('local_invoice.labels.invoice_number')">
                    @if($invoiceUrl && $goodsReceipt->currentInvoice)
                        <a href="{{ $invoiceUrl }}" class="tw:text-primary tw:no-underline hover:tw:underline" data-drill-link>{{ $goodsReceipt->currentInvoice->invoice_number }}</a>
                    @else
                        <span>{{ __('local_procurement.labels.not_invoiced') }}</span>
                    @endif
                </x-ui.record-field>
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('local_procurement.record.document_file')">
                <x-ui.record-field :label="__('local_procurement.record.document_file')">
                    @if($document && $documentUrl)
                        <a href="{{ $documentUrl }}" data-pdf-preview class="tw:text-primary tw:no-underline hover:tw:underline">{{ $document->file_name }}</a>
                    @else
                        <span>{{ __('local_procurement.gr_documents.empty') }}</span>
                    @endif
                </x-ui.record-field>
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>
</x-ui.record-workspace>
@endsection

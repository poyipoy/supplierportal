@extends('layouts.app')
@section('title', __('shipments.record.line_title', ['material' => $prItem?->material_name ?? __('shipments.copy.material_item'), 'number' => $shipment->shipment_number]))
@section('page-title', __('shipments.record.line_heading'))

@section('content')
@php
    $materialName = $prItem?->material_name ?? __('shipments.copy.material_item');
    $topTabs = [
        ['id' => 'ship-line-item', 'label' => __('shipments.record.tab_item_specs')],
        ['id' => 'ship-line-qty', 'label' => __('shipments.record.tab_qty_weight')],
        ['id' => 'ship-line-po', 'label' => __('shipments.record.tab_po_ref')],
    ];
@endphp

<x-ui.record-workspace
    id="shipment-line-ws"
    storage-key="shipment.line"
    variant="single"
    :top-tabs="$topTabs"
    top-active="ship-line-item"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="shipment-line-menu"
            :title="$materialName"
            :eyebrow="$shipment->shipment_number"
            :breadcrumbs="[
                $shipment->shipment_number => $shipmentUrl,
                $materialName => null,
            ]"
            :record-nav="$recordNav"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::shipmentTone($shipment->status)" size="md">
                    {{ \App\Support\StatusHelper::shipmentLabel($shipment->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="$shipmentUrl" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('shipments.record.back_to_shipment') }}</span>
                </x-ui.button>
                @if($poUrl)
                    <x-ui.button :href="$poUrl" variant="primary" size="sm" data-drill-link>
                        <x-ui.icon name="external-link" size="sm" />
                        <span>{{ __('shipments.record.open_po') }}</span>
                    </x-ui.button>
                @endif
            </x-slot:actions>
        </x-ui.page-header>

        <aside class="ui-record-line-context" aria-label="{{ __('shipments.record.shipment_context') }}">
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('shipments.copy.shipment_no') }}</span>
                <span class="ui-record-line-context__value ui-tabular-nums">{{ $shipment->shipment_number }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('shipments.copy.supplier') }}</span>
                <span class="ui-record-line-context__value">{{ $shipment->supplier?->supplier?->company_name ?: ($shipment->supplier?->name ?? '-') }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('shipments.copy.status') }}</span>
                <span class="ui-record-line-context__value">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::shipmentTone($shipment->status)" size="sm">
                        {{ \App\Support\StatusHelper::shipmentLabel($shipment->status) }}
                    </x-ui.status-chip>
                </span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('shipments.copy.po_number') }}</span>
                <span class="ui-record-line-context__value ui-tabular-nums">{{ $po?->po_number ?? '-' }}</span>
            </div>
        </aside>
    </x-slot:header>

    <x-ui.record-pane id="ship-line-item" :active="true">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('shipments.record.tab_item_specs')">
                <x-ui.record-field :label="__('shipments.copy.material_name')" :value="$materialName" />
                <x-ui.record-field label="HS Code" :value="$prItem?->hs_code ?: '-'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.grade')" :value="$prItem?->grade_label ?: '-'" />
                <x-ui.record-field :label="__('purchasing.copy.shape')" :value="$prItem?->shape ? \App\Models\PrItem::shapeLabel($prItem->shape) : '-'" />
                <x-ui.record-field :label="__('shipments.copy.shape_specs')" :value="$prItem?->dimension_label ?: '-'" :numeric="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('shipments.copy.item_notes')">
                <x-ui.record-field :label="__('shipments.copy.item_notes')" :value="$item->notes ?: '-'" :wide="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="ship-line-qty">
        <x-ui.record-columns :count="1">
            <x-ui.record-fields :title="__('shipments.record.tab_qty_weight')">
                <x-ui.record-field :label="__('shipments.copy.shipped_qty')" :value="$regionalFormatter->number(number_format((float) $item->shipped_qty), 'international').' pcs'" :numeric="true" />
                <x-ui.record-field :label="__('shipments.copy.actual_weight')" :value="$regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($item->actual_weight_kg), 'decimal').' Kg'" :numeric="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="ship-line-po">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('shipments.record.tab_po_ref')">
                <x-ui.record-field :label="__('shipments.copy.po_number')" :value="$po?->po_number ?? '-'" :numeric="true" />
                <x-ui.record-field :label="__('shipments.copy.pr_reference')" :value="$pr?->pr_number ?? '-'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.status')">
                    @if($po)
                        <x-status-badge type="po" :status="$po->status" size="sm" />
                    @endif
                </x-ui.record-field>
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>
</x-ui.record-workspace>
@endsection

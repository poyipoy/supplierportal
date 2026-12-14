@extends('layouts.app')
@section('title', __('procurement.line_detail.po_line_title', ['material' => $projection['material_name'], 'number' => $po->po_number]))
@section('page-title', __('procurement.line_detail.po_line_heading'))

@section('content')
@php
    $topTabs = [
        ['id' => 'po-line-item', 'label' => __('procurement.line_detail.tab_item')],
        ['id' => 'po-line-progress', 'label' => __('procurement.line_detail.tab_progress')],
        ['id' => 'po-line-history', 'label' => __('procurement.line_detail.tab_history'), 'count' => $history->count()],
    ];
    $origDate = ! empty($projection['original_supplier_ready_date']) ? \Carbon\Carbon::parse($projection['original_supplier_ready_date']) : null;
    $estDate = ! empty($projection['current_estimated_ready_date']) ? \Carbon\Carbon::parse($projection['current_estimated_ready_date']) : null;
@endphp

<x-ui.record-workspace
    id="po-line-ws"
    storage-key="purchasing.po.line"
    variant="single"
    :top-tabs="$topTabs"
    top-active="po-line-item"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="po-line-menu"
            :title="$projection['material_name']"
            :eyebrow="$po->po_number"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.purchase_orders') => $poUrl,
                $projection['material_name'] => null,
            ]"
            :record-nav="$recordNav"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="$projection['progress_tone'] ?? 'neutral'" size="md">
                    {{ $projection['progress_label'] ?? '-' }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="$poUrl" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('procurement.line_detail.back_to_po') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>

        <aside class="ui-record-line-context" aria-label="{{ __('procurement.line_detail.po_context') }}">
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('purchasing.copy.po_number') }}</span>
                <span class="ui-record-line-context__value ui-tabular-nums">{{ $po->po_number }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('purchasing.copy.supplier') }}</span>
                <span class="ui-record-line-context__value">{{ $po->supplier?->supplier?->company_name ?: ($po->supplier?->name ?? '-') }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('purchasing.copy.status') }}</span>
                <span class="ui-record-line-context__value">
                    <x-status-badge type="po" :status="$po->status" size="sm" />
                </span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('purchasing.copy.material') }}</span>
                <span class="ui-record-line-context__value">{{ $projection['material_name'] }}</span>
            </div>
        </aside>
    </x-slot:header>

    <x-ui.record-pane id="po-line-item" :active="true">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('purchasing.copy.material')" :value="$projection['material_name']" />
                <x-ui.record-field label="HS Code" :value="$award->prItem?->hs_code ?: '-'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.shape')" :value="$award->prItem?->shape ? \App\Models\PrItem::shapeLabel($award->prItem->shape) : '-'" />
                <x-ui.record-field :label="__('purchasing.copy.dimensions_mm')" :value="$award->prItem?->dimension_label ?: '-'" :numeric="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('purchasing.copy.ordered')" :value="($projection['ordered_qty'] ?? 0).' pcs'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.weight_unit')" :value="$award->ordered_weight_per_unit !== null ? \App\Support\NumberFormat::maxDecimals($award->ordered_weight_per_unit).' kg' : '-'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.total_weight')" :value="$award->ordered_total_weight_kg !== null ? \App\Support\NumberFormat::maxDecimals($award->ordered_total_weight_kg).' kg' : '-'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.amount')" :value="$award->ordered_amount !== null ? $po->currency.' '.\App\Support\NumberFormat::maxDecimals($award->ordered_amount) : '-'" :numeric="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="po-line-progress">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('purchasing.copy.supplier_progress')">
                <x-ui.record-field :label="__('purchasing.copy.supplier_progress')">
                    <x-ui.status-chip :tone="$projection['progress_tone'] ?? 'neutral'" size="sm">
                        {{ $projection['progress_label'] ?? '-' }}
                    </x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('purchasing.copy.accepted')" :value="($projection['accepted_qty'] ?? 0).' pcs'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.in_transit')" :value="($projection['in_transit_qty'] ?? 0).' pcs'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.waiting_qc')" :value="($projection['arrived_pending_qc_qty'] ?? 0).' pcs'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.ng_under_claim')" :value="($projection['unresolved_ng_qty'] ?? 0).' pcs'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.supplier_controlled')" :value="($projection['supplier_controlled_qty'] ?? 0).' pcs'" :numeric="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('procurement.line_detail.tab_progress')">
                <x-ui.record-field :label="__('purchasing.copy.original_ready_date')" :value="$origDate ? $regionalFormatter->date($origDate) : '-'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.current_estimated_ready')" :value="$estDate ? $regionalFormatter->date($estDate) : '-'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.last_supplier_update')" :value="! empty($projection['last_progress_update_at']) ? $regionalFormatter->timestamp($projection['last_progress_update_at'], 'datetime') : __('purchasing.copy.no_updates')" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.remark')" :value="$projection['latest_note'] ?? '-'" :wide="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="po-line-history">
        @if($history->isEmpty())
            <x-ui.empty-state icon="clock" :title="__('procurement.line_detail.empty_history')" />
        @else
            <div class="ui-table-responsive">
                <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('local_invoice.labels.date') }}</th>
                            <th scope="col">{{ __('purchasing.copy.status') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('purchasing.copy.supplier_controlled') }}</th>
                            <th scope="col">{{ __('purchasing.copy.current_estimated_ready') }}</th>
                            <th scope="col">{{ __('purchasing.copy.remark') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($history as $update)
                            <tr>
                                <td class="ui-tabular-nums">{{ $update->created_at ? $regionalFormatter->timestamp($update->created_at, 'datetime') : '-' }}</td>
                                <td>
                                    <x-ui.status-chip :tone="$update->status_tone" size="sm">{{ $update->status_label }}</x-ui.status-chip>
                                </td>
                                <td class="tw:text-end ui-tabular-nums">{{ $update->supplier_controlled_qty_snapshot }} pcs</td>
                                <td class="ui-tabular-nums">{{ $update->estimated_ready_date ? $regionalFormatter->date($update->estimated_ready_date, 'human') : '-' }}</td>
                                <td>{{ $update->note ?: '-' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.record-pane>
</x-ui.record-workspace>
@endsection

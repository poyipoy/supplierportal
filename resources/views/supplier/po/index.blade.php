@extends('layouts.app')

@section('title', __('supplier.copy.purchase_order_list_adasi_portal'))
@section('page-title', __('supplier.copy.my_purchase_orders'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('supplier.copy.my_purchase_orders')" />

    {{-- Grid-First Workspace: the grid command bar carries search and export; the Status filter cell
         and the scope chips replace the former filter bar. --}}
    <x-ui.ag-grid
        drill-action="detail"
        id="supplierPoGrid"
        variant="index"
        table-key="supplier.purchase_orders"
        :title="__('supplier.copy.received_purchase_orders')"
        :data-url="route('supplier.purchase-orders.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :scope-chips="$scopeChips"
        command-bar
        searchable
        :search-placeholder="__('exports.advanced.filters.placeholders.po_search_supplier')"
        :search-label="__('supplier.copy.search_purchase_orders')"
    >
        <x-slot:export>
            <x-export.grid-menu export-key="supplier.po" />
        </x-slot:export>
        <x-slot:help>{{ __('supplier.copy.monitor_active_purchase_orders_delivery_milestones_and_quality_inspection_statuses_issued_to_your_co') }}</x-slot:help>
    </x-ui.ag-grid>

    {{-- Rendered outside the grid section so grid shortcuts never fire from inside the dialog. --}}
    <x-export.advanced-modal
        export-key="supplier.po"
        :action="route('supplier.export.purchase-orders')"
        triggers="external"
        grid-source="#supplierPoGrid"
        :grid-map="['status' => 'status']"
    />
</div>
@endsection

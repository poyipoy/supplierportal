@extends('layouts.app')

@section('title', __('shipments.copy.shipments_logistics_adasi_portal'))
@section('page-title', __('shipments.titles.logistics', []))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('shipments.copy.physical_shipments_deliveries')" />

    {{-- Grid-First Workspace: the grid command bar carries search and export; the Status filter cell
         and the scope chips replace the former filter bar. --}}
    <x-ui.ag-grid
        drill-action="detail"
        id="purchasingShipmentsGrid"
        variant="index"
        table-key="purchasing.shipments"
        :title="__('shipments.copy.physical_shipments_deliveries')"
        :data-url="route('purchasing.shipments.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :scope-chips="$scopeChips"
        command-bar
        searchable
        :search-placeholder="__('shipments.copy.search_shipment_po_or_supplier')"
        :search-label="__('shipments.copy.search_shipment_registry')"
    >
        <x-slot:export>
            <x-export.grid-menu export-key="purchasing.shipments" />
        </x-slot:export>
        <x-slot:help>{{ __('shipments.copy.monitor_physical_deliveries_across_suppliers_verify_shipping_documentation_sets_and_confirm_port_war') }}</x-slot:help>
    </x-ui.ag-grid>

    {{-- Rendered outside the grid section so grid shortcuts never fire from inside the dialog. --}}
    <x-export.advanced-modal
        export-key="purchasing.shipments"
        :action="route('purchasing.export.shipments')"
        :suppliers="$suppliers"
        triggers="external"
        grid-source="#purchasingShipmentsGrid"
        :grid-map="['status' => 'status']"
    />
</div>
@endsection

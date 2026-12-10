@extends('layouts.app')

@section('title', __('shipments.copy.shipments_deliveries_adasi_portal'))
@section('page-title', __('shipments.titles.deliveries', []))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('shipments.copy.my_shipments_deliveries')" />

    {{-- Grid-First Workspace: the grid command bar carries New, search, export and References; the
         Status filter cell and the date scope chips replace the former filter bar. --}}
    <x-ui.ag-grid
        drill-action="detail"
        id="supplierShipmentsGrid"
        variant="index"
        table-key="supplier.shipments"
        :title="__('shipments.copy.my_shipments_deliveries')"
        :data-url="route('supplier.shipments.grid-data')"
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
        :search-placeholder="__('shipments.copy.search_shipment_number_or_po')"
        :search-label="__('shipments.copy.search_shipment_history')"
    >
        <x-slot:create>
            <x-ui.grid-command create :href="route('supplier.shipments.create')" :aria-label="__('shipments.copy.new_shipment')" />
        </x-slot:create>
        <x-slot:export>
            <x-export.grid-menu export-key="supplier.shipments" />
        </x-slot:export>
        <x-slot:references>
            <x-ui.grid-command-item :href="route('supplier.goods-locations.index')" icon="map-pin">{{ __('shipments.preshipment.manage_locations') }}</x-ui.grid-command-item>
        </x-slot:references>
        <x-slot:help>{{ __('shipments.copy.create_and_manage_physical_consignments_consolidate_deliveries_across_multiple_pos_and_track_shippin') }}</x-slot:help>
    </x-ui.ag-grid>

    {{-- Rendered outside the grid section so grid shortcuts never fire from inside the dialog. --}}
    <x-export.advanced-modal
        export-key="supplier.shipments"
        :action="route('supplier.export.shipments')"
        triggers="external"
        grid-source="#supplierShipmentsGrid"
        :grid-map="['status' => 'status']"
    />
</div>
@endsection

@push('scripts')
<script>
(() => {
    // Submitting a draft without a Commercial Invoice is refused server-side; warn before the request.
    const bootSupplierShipmentsIndex = () => {
        const gridEl = document.getElementById('supplierShipmentsGrid');
        if (!gridEl) return;

        gridEl.addEventListener('adasi:ag-grid:action', (event) => {
            const detail = event.detail || {};
            if (detail.action?.key !== 'submit_draft' || detail.rowData?.meta?.invoice_missing !== true) {
                return;
            }
            event.preventDefault();
            const invoiceTitle = @js(__('shipments.copy.commercial_invoice_required_title'));
            const invoiceText = @js(__('shipments.copy.commercial_invoice_required_before_submit'));
            if (window.AdasiAlert?.warning) {
                window.AdasiAlert.warning({ title: invoiceTitle, text: invoiceText });
            } else {
                alert(`${invoiceTitle}\n\n${invoiceText}`);
            }
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootSupplierShipmentsIndex, { once: true });
    } else {
        bootSupplierShipmentsIndex();
    }
})();
</script>
@endpush

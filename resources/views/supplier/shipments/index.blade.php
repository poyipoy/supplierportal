@extends('layouts.app')

@section('title', __('shipments.copy.shipments_deliveries_adasi_portal'))
@section('page-title', __('shipments.titles.deliveries', []))

@section('content')
<div class="tw:grid tw:gap-4">
    {{-- 1. Breadcrumb & Compact Page Header --}}
    <x-ui.breadcrumb :items="[
        __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
        __('purchasing.breadcrumbs.shipments') => null,
    ]" />

    <x-ui.page-header
        :title="__('shipments.copy.my_shipments_deliveries')"
        :eyebrow="__('shipments.copy.logistics_fulfillment')"
        :description="__('shipments.copy.create_and_manage_physical_consignments_consolidate_deliveries_across_multiple_pos_and_track_shippin')"
    >
        <x-slot:actions>
            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                <x-export.advanced-modal
                    export-key="supplier.shipments"
                    :action="route('supplier.export.shipments')"
                    :filter-selectors="[
                        'search' => '#filter_search',
                        'status' => '#filter_status',
                        'start_date' => '#supplierShipmentDateFrom',
                        'end_date' => '#supplierShipmentDateTo',
                    ]"
                    trigger-id="exportSupplierShipmentsBtn"
                />
                <x-ui.button :href="route('supplier.goods-locations.index')" variant="outline" size="sm">
                    <x-slot:leading><x-ui.icon name="map-pin" size="sm" /></x-slot:leading>
                    <span>{{ __('shipments.preshipment.manage_locations') }}</span>
                </x-ui.button>
                <x-ui.button :href="route('supplier.shipments.create')" variant="primary" size="sm">
                    <x-slot:leading><x-ui.icon name="plus" size="sm" /></x-slot:leading>
                    <span>{{ __('shipments.copy.new_shipment') }}</span>
                </x-ui.button>
            </div>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- 2. Operational Filter Bar (Single Search Input) --}}
    <x-ui.filter-bar
        id="supplierShipmentsFilterBar"
        mode="live"
        :sticky="true"
        reset-id="resetFilter"
        :reset-label="__('shipments.copy.reset')"
    >
        <x-slot:search>
            <label for="filter_search" class="tw:sr-only">{{ __('shipments.copy.search_shipment_history') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                type="search"
                id="filter_search"
                name="search"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
                placeholder="{{ __('shipments.copy.search_shipment_number_or_po') }}"
                autocomplete="off"
                aria-label="{{ __('shipments.copy.search_shipment_history') }}"
                value="{{ request('search') }}"
            >
        </x-slot:search>

        <x-slot:filters>
            <label for="filter_status" class="tw:sr-only">{{ __('shipments.copy.filter_by_status') }}</label>
            <select id="filter_status" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44" aria-label="{{ __('shipments.copy.filter_by_status') }}">
                <option value="">{{ __('shipments.copy.all_statuses') }}</option>
                <option value="draft" @selected(request('status') === 'draft')>{{ __('shipments.copy.draft') }}</option>
                <option value="submitted" @selected(request('status') === 'submitted')>{{ __('shipments.copy.in_transit') }}</option>
                <option value="arrived" @selected(request('status') === 'arrived')>{{ __('shipments.copy.arrived_at_plant') }}</option>
                <option value="cancelled" @selected(request('status') === 'cancelled')>{{ __('shipments.copy.cancelled') }}</option>
            </select>

            <div class="tw:w-full tw:min-w-0 tw:sm:w-64">
                <x-ui.date-range-picker
                    id="supplierShipmentDateRange"
                    start-name="date_from"
                    start-id="supplierShipmentDateFrom"
                    :start-label="__('shipments.copy.from')"
                    start-value="{{ request('date_from') }}"
                    end-name="date_to"
                    end-id="supplierShipmentDateTo"
                    :end-label="__('shipments.copy.to')"
                    end-value="{{ request('date_to') }}"
                    compact
                />
            </div>
        </x-slot:filters>

        <x-slot:chips>
            <x-ui.filter-chips id="filterChips" />
        </x-slot:chips>
    </x-ui.filter-bar>

    {{-- 3. ADASI AG Grid --}}
    <x-ui.ag-grid
        id="supplierShipmentsGrid"
        variant="index"
        mode="paginated"
        table-key="supplier.shipments"
        :aria-label="__('shipments.copy.my_shipments_deliveries')"
        :data-url="route('supplier.shipments.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        filter-bar-selector="#supplierShipmentsFilterBar"
        filter-chips-selector="#filterChips"
    />
</div>
@endsection

@push('scripts')
<script>
(() => {
    const bootSupplierShipmentsIndex = () => {
        if (typeof window.AdasiFilterBar?.bindLive === 'function') {
            window.AdasiFilterBar.bindLive('#supplierShipmentsFilterBar', {
                fields: [
                    { key: 'search', label: @json(__('shipments.copy.search')), selector: '#filter_search', type: 'search' },
                    { key: 'status', label: @json(__('shipments.copy.status')), selector: '#filter_status', type: 'select' },
                    { key: 'date_range', label: @json(__('shipments.copy.shipment_date')), type: 'date-range', picker: '#supplierShipmentDateRange', start: '#supplierShipmentDateFrom', end: '#supplierShipmentDateTo' },
                ],
            });
        }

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

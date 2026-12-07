@extends('layouts.app')

@section('title', __('shipments.copy.shipments_logistics_adasi_portal'))
@section('page-title', __('shipments.titles.logistics', []))

@section('content')
<div class="tw:grid tw:gap-4">
    {{-- 1. Breadcrumb & Compact Page Header --}}
    <x-ui.breadcrumb :items="[
        __('purchasing.breadcrumbs.dashboard') => route('purchasing.dashboard'),
        __('purchasing.breadcrumbs.shipments') => null,
    ]" />

    <x-ui.page-header
        :title="__('shipments.copy.physical_shipments_deliveries')"
        :eyebrow="__('shipments.copy.logistics_management')"
        :description="__('shipments.copy.monitor_physical_deliveries_across_suppliers_verify_shipping_documentation_sets_and_confirm_port_war')"
    >
        <x-slot:actions>
            <x-export.advanced-modal
                export-key="purchasing.shipments"
                :action="route('purchasing.export.shipments')"
                :suppliers="$suppliers"
                :filter-selectors="[
                    'search' => '#filter_search',
                    'status' => '#filter_status',
                    'supplier_id' => '#filter_supplier',
                    'start_date' => '#shipmentDateFrom',
                    'end_date' => '#shipmentDateTo',
                ]"
                trigger-id="exportShipmentsBtn"
            />
        </x-slot:actions>
    </x-ui.page-header>

    {{-- 2. Operational Filter Bar (Single Search Input) --}}
    @php
        $shipmentInitialAdvCount = (request()->filled('supplier_id') ? 1 : 0)
            + ((request()->filled('date_from') || request()->filled('date_to')) ? 1 : 0);
    @endphp
    <x-ui.filter-bar
        id="purchasingShipmentsFilterBar"
        mode="live"
        :sticky="true"
        advanced-id="purchasingShipmentsMoreFilters"
        :advanced-count="$shipmentInitialAdvCount"
        :advanced-open="$shipmentInitialAdvCount > 0"
        reset-id="resetFilter"
        :reset-label="__('shipments.copy.reset')"
    >
        <x-slot:search>
            <label for="filter_search" class="tw:sr-only">{{ __('shipments.copy.search_shipment_registry') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                type="search"
                id="filter_search"
                name="search"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
                placeholder="{{ __('shipments.copy.search_shipment_po_or_supplier') }}"
                autocomplete="off"
                aria-label="{{ __('shipments.copy.search_shipment_registry') }}"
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
        </x-slot:filters>

        <x-slot:advanced>
            <div>
                <label for="filter_supplier" class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('shipments.copy.supplier') }}</label>
                <select id="filter_supplier" name="supplier_id" class="ui-select ui-select--sm tw:w-full" aria-label="{{ __('shipments.copy.filter_by_supplier') }}">
                    <option value="">{{ __('shipments.copy.all_suppliers') }}</option>
                    @foreach($suppliers as $supplier)
                        <option value="{{ $supplier->getRouteKey() }}" @selected((string) request('supplier_id') === (string) $supplier->getRouteKey())>
                            {{ $supplier->name }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('shipments.copy.shipment_date') }}</label>
                <x-ui.date-range-picker
                    id="shipmentDateRange"
                    start-name="date_from"
                    start-id="shipmentDateFrom"
                    :start-label="__('shipments.copy.from')"
                    start-value="{{ request('date_from') }}"
                    end-name="date_to"
                    end-id="shipmentDateTo"
                    :end-label="__('shipments.copy.to')"
                    end-value="{{ request('date_to') }}"
                    compact
                />
            </div>
        </x-slot:advanced>

        <x-slot:chips>
            <x-ui.filter-chips id="filterChips" />
        </x-slot:chips>
    </x-ui.filter-bar>

    {{-- 3. ADASI AG Grid --}}
    <x-ui.ag-grid
        id="purchasingShipmentsGrid"
        variant="index"
        mode="paginated"
        table-key="purchasing.shipments"
        :aria-label="__('shipments.copy.physical_shipments_deliveries')"
        :data-url="route('purchasing.shipments.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        filter-bar-selector="#purchasingShipmentsFilterBar"
        filter-chips-selector="#filterChips"
    />
</div>
@endsection

@push('scripts')
<script>
(() => {
    const bootPurchasingShipmentsFilterChips = () => {
        if (typeof window.AdasiFilterBar?.bindLive !== 'function') return;

        window.AdasiFilterBar.bindLive('#purchasingShipmentsFilterBar', {
            fields: [
                { key: 'search', label: @json(__('shipments.copy.search')), selector: '#filter_search', type: 'search' },
                { key: 'status', label: @json(__('shipments.copy.status')), selector: '#filter_status', type: 'select' },
                { key: 'supplier_id', label: @json(__('shipments.copy.supplier')), selector: '#filter_supplier', type: 'select', advanced: true },
                { key: 'date_range', label: @json(__('shipments.copy.shipment_date')), type: 'date-range', picker: '#shipmentDateRange', start: '#shipmentDateFrom', end: '#shipmentDateTo', advanced: true },
            ],
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootPurchasingShipmentsFilterChips, { once: true });
    } else {
        bootPurchasingShipmentsFilterChips();
    }
})();
</script>
@endpush

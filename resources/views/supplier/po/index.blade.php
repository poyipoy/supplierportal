@extends('layouts.app')

@section('title', __('supplier.copy.purchase_order_list_adasi_portal'))
@section('page-title', __('supplier.copy.my_purchase_orders'))

@section('content')
<div class="tw:grid tw:gap-4">
    {{-- 1. Breadcrumb & Compact Page Header --}}
    <x-ui.breadcrumb :items="[
        __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
        __('purchasing.breadcrumbs.purchase_orders') => null,
    ]" />

    <x-ui.page-header
        :title="__('supplier.copy.my_purchase_orders')"
        :eyebrow="__('supplier.copy.supplier_orders')"
        :description="__('supplier.copy.monitor_active_purchase_orders_delivery_milestones_and_quality_inspection_statuses_issued_to_your_co')"
    >
        <x-slot:actions>
            <x-export.advanced-modal
                export-key="supplier.po"
                :action="route('supplier.export.purchase-orders')"
                :filter-selectors="[
                    'search' => '#filter_po_search',
                    'status' => '#filter_status',
                    'start_date' => '#filter_start_date',
                    'end_date' => '#filter_end_date',
                ]"
                trigger-id="exportSupplierPurchaseOrdersBtn"
            />
        </x-slot:actions>
    </x-ui.page-header>

    {{-- 2. Operational Filter Bar (Single Search Input) --}}
    <x-ui.filter-bar
        id="supplierPoFilterBar"
        mode="live"
        :sticky="true"
        reset-id="resetFilter"
        :reset-label="__('supplier.copy.reset_filters')"
    >
        <x-slot:hidden>
            <input type="hidden" id="filter_start_date" name="start_date" value="{{ request('start_date') }}">
            <input type="hidden" id="filter_end_date" name="end_date" value="{{ request('end_date') }}">
        </x-slot:hidden>

        <x-slot:search>
            <label for="filter_po_search" class="tw:sr-only">{{ __('purchasing.copy.search') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                type="search"
                id="filter_po_search"
                name="search"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
                placeholder="{{ __('exports.advanced.filters.placeholders.po_search_supplier') }}"
                autocomplete="off"
                aria-label="{{ __('purchasing.copy.search') }}"
                value="{{ request('search', request('po_number')) }}"
            >
        </x-slot:search>

        <x-slot:filters>
            <label for="filter_status" class="tw:sr-only">{{ __('purchasing.copy.filter_by_status') }}</label>
            <select id="filter_status" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44" aria-label="{{ __('purchasing.copy.filter_by_status') }}">
                <option value="">{{ __('supplier.copy.all_statuses') }}</option>
                <option value="active" @selected(request('status') === 'active')>{{ __('supplier.copy.active') }}</option>
                <option value="waiting_qc" @selected(request('status') === 'waiting_qc')>{{ __('supplier.copy.waiting_qc') }}</option>
                <option value="claim_needed" @selected(request('status') === 'claim_needed')>{{ __('supplier.copy.claim_needed') }}</option>
                <option value="overdue" @selected(request('status') === 'overdue')>{{ __('supplier.copy.overdue') }}</option>
                <option value="completed" @selected(request('status') === 'completed')>{{ __('supplier.copy.completed') }}</option>
                <option value="cancelled" @selected(request('status') === 'cancelled')>{{ __('purchasing.copy.cancelled') }}</option>
            </select>
        </x-slot:filters>

        <x-slot:chips>
            <x-ui.filter-chips id="filterChips" />
        </x-slot:chips>
    </x-ui.filter-bar>

    {{-- 3. ADASI AG Grid --}}
    <x-ui.ag-grid
        id="supplierPoGrid"
        variant="index"
        mode="paginated"
        table-key="supplier.purchase_orders"
        :title="__('supplier.copy.received_purchase_orders')"
        :description="__('supplier.copy.search_export_and_inspect_order_details_without_exposing_other_suppliers_data')"
        :data-url="route('supplier.purchase-orders.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        filter-bar-selector="#supplierPoFilterBar"
        filter-chips-selector="#filterChips"
    />
</div>
@endsection

@push('scripts')
<script>
(() => {
    const bootSupplierPoFilterChips = () => {
        if (typeof window.AdasiFilterBar?.bindLive !== 'function') return;

        window.AdasiFilterBar.bindLive('#supplierPoFilterBar', {
            fields: [
                { key: 'search', label: @json(__('purchasing.copy.search')), selector: '#filter_po_search', type: 'search' },
                { key: 'status', label: @json(__('supplier.copy.status')), selector: '#filter_status', type: 'select' },
                { key: 'date_range', label: @json(__('purchasing.copy.date_created')), type: 'date-range', start: '#filter_start_date', end: '#filter_end_date' },
            ],
            onFilterChange: () => {
                const startVal = document.getElementById('filter_start_date')?.value || '';
                const endVal = document.getElementById('filter_end_date')?.value || '';
                if (window.history?.replaceState) {
                    const nextUrl = new URL(window.location.href);
                    if (startVal) nextUrl.searchParams.set('start_date', startVal); else nextUrl.searchParams.delete('start_date');
                    if (endVal) nextUrl.searchParams.set('end_date', endVal); else nextUrl.searchParams.delete('end_date');
                    window.history.replaceState(window.history.state, '', nextUrl.toString());
                }
            },
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootSupplierPoFilterChips, { once: true });
    } else {
        bootSupplierPoFilterChips();
    }
})();
</script>
@endpush

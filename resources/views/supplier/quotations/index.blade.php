@extends('layouts.app')

@section('title', __('supplier.copy.quotation_period_list_adasi_portal'))
@section('page-title', __('supplier.copy.quotation_periods'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('supplier.copy.quotation_periods')" />

    <x-ui.ag-grid
        id="supplierQuotationsGrid"
        variant="index"
        table-key="supplier.quotations"
        drill-action="detail"
        :title="__('supplier.copy.procurement_periods')"
        :data-url="route('supplier.quotations.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        command-bar
        searchable
        :search-placeholder="__('table.search.supplier_quotations_placeholder')"
        :search-label="__('table.search.supplier_quotations_label')"
    >
        <x-slot:export>
            <x-export.grid-menu export-key="supplier.quotations" />
        </x-slot:export>
        <x-slot:help>{{ __('supplier.copy.select_an_active_procurement_period_to_review_open_requisitions_and_submit_your_quotation_pricing') }}</x-slot:help>
    </x-ui.ag-grid>

    <x-export.advanced-modal
        export-key="supplier.quotations"
        :action="route('supplier.export.quotations')"
        triggers="external"
        grid-source="#supplierQuotationsGrid"
        :periods="$periods"
    />
</div>
@endsection

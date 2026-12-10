@extends('layouts.app')

@section('title', __('supplier_requests.title'))
@section('page-title', __('supplier_requests.title'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('supplier_requests.title')" />

    <x-ui.ag-grid
        id="supplierRequestTable"
        variant="index"
        table-key="supplier.requests"
        drill-action="detail"
        :title="__('supplier_requests.list_title')"
        :data-url="route('supplier.requests.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :scope-chips="$scopeChips"
        :empty-title="__('supplier_requests.empty_title')"
        :empty-description="__('supplier_requests.empty_description')"
        command-bar
        searchable
        :search-placeholder="__('table.search.supplier_requests_placeholder')"
        :search-label="__('table.search.supplier_requests_label')"
    >
        <x-slot:help>{{ __('supplier_requests.description') }}</x-slot:help>
    </x-ui.ag-grid>
</div>
@endsection

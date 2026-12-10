@extends('layouts.app')

@section('title', __('local_procurement.closure.information_title'))
@section('page-title', __('local_procurement.closure.information_title'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('navigation.adasi_information')" />

    <x-ui.ag-grid
        id="localSupplierInformationGrid"
        variant="index"
        table-key="local_supplier.information"
        drill-action="detail"
        :title="__('navigation.adasi_information')"
        :data-url="route('local-supplier.information.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :empty-title="__('local_procurement.review.info_empty')"
        :empty-description="__('local_procurement.review.info_help')"
        command-bar
        searchable
        :search-placeholder="__('table.search.announcements_placeholder')"
        :search-label="__('table.search.announcements_label')"
    >
        <x-slot:help>{{ __('local_procurement.review.info_help') }}</x-slot:help>
    </x-ui.ag-grid>
</div>
@endsection

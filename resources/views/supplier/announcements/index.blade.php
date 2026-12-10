@extends('layouts.app')

@section('title', __('supplier.copy.information_announcements_adasi_portal'))
@section('page-title', __('supplier.copy.announcements'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('supplier.copy.official_announcements')" />

    <x-ui.ag-grid
        id="supplierAnnouncementsGrid"
        variant="index"
        table-key="supplier.announcements"
        drill-action="detail"
        :title="__('supplier.copy.recent_announcements')"
        :data-url="route('supplier.announcements.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :empty-title="__('supplier.copy.no_announcements_published_yet')"
        :empty-description="__('supplier.copy.official_updates_schedule_notices_and_procurement_guidelines_published_by_the_adasi_purchasing_team')"
        command-bar
        searchable
        :search-placeholder="__('table.search.announcements_placeholder')"
        :search-label="__('table.search.announcements_label')"
    >
        <x-slot:help>{{ __('supplier.copy.official_updates_schedule_notices_and_procurement_guidelines_published_by_the_adasi_purchasing_team') }}</x-slot:help>
    </x-ui.ag-grid>
</div>
@endsection

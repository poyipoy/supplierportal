{{-- Area yang diganti server tabs: command bar + AG Grid percobaan registrasi untuk satu status. --}}
@php
    $rawSearch = request('search');
    $regSearch = isset($initialSearch) && is_string($initialSearch)
        ? $initialSearch
        : (is_string($rawSearch) ? $rawSearch : '');
@endphp

<x-ui.ag-grid
    id="supplierRegistrationsGrid"
    :title="__('local_procurement.registration.attempt_count', ['count' => $attempts->total()])"
    variant="index"
    table-key="supplier_registrations.attempts"
    drill-action="review"
    :data-url="route('supplier-registrations.grid-data')"
    :columns="$gridColumns"
    :initial-rows="$gridInitialRows"
    :initial-pagination="$gridInitialPagination"
    :initial-search="$regSearch"
    :page-size="$gridPageSize"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :empty-description="__('finance.copy_review.registration_empty')"
    command-bar
    searchable
    search-name="search"
    :search-placeholder="__('local_procurement.registration.search')"
    :search-label="__('table.search.registrations_label')"
>
    <x-slot:scope>
        <input type="hidden" name="status" value="{{ $statusFilter }}" data-filter-bar-preserve="true">
    </x-slot:scope>
    <x-slot:help>{{ __('local_procurement.registration.review_help') }}</x-slot:help>
</x-ui.ag-grid>

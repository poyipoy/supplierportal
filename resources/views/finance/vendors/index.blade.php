@extends('layouts.app')
@section('title', __('finance.closure.vendor_master_title'))
@section('page-title', __('local_procurement.labels.vendor_data'))

@section('content')
@php
    $vendorTabs = [
        [
            'id' => 'financeVendorMasterPane',
            'label' => __('local_procurement.labels.vendor_register_old'),
            'icon' => 'building-2',
        ],
        [
            'id' => 'financeVendorRequestsPane',
            'label' => __('local_procurement.vendor_ui.requests_title'),
            'icon' => 'clock',
            'count' => (int) ($pendingRequestCount ?? 0),
            'tone' => 'warning',
        ],
    ];
@endphp

<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('local_procurement.labels.vendor_data')" />

    <x-ui.tab-list
        :label="__('local_procurement.labels.vendor_data')"
        :tabs="$vendorTabs"
        active="financeVendorMasterPane"
    />

    {{-- Each grid lives in its own [role="tabpanel"] so the primary Vendor Master grid stays sole grid in its section (`records` mode). --}}
    <div id="financeVendorMasterPane" role="tabpanel" aria-labelledby="financeVendorMasterPane-tab" class="tab-pane show active">
        <x-ui.ag-grid
            id="financeVendorsGrid"
            :title="__('local_procurement.labels.vendor_register_old')"
            variant="index"
            table-key="finance.vendors"
            drill-action="detail"
            :data-url="route('finance.vendor-master.grid-data')"
            :columns="$gridColumns"
            :initial-rows="$gridInitialRows"
            :initial-pagination="$gridInitialPagination"
            :initial-search="$initialSearch ?? ''"
            :initial-filters="$initialFilters ?? []"
            :page-size="$gridPageSize"
            :views-endpoint="$tableViewPayload['views_endpoint']"
            :initial-view="$tableViewPayload['initial_view']"
            :saved-views="$tableViewPayload['saved_views']"
            :can-share-team-views="$tableViewPayload['can_share_team_views']"
            :empty-description="__('local_procurement.vendor_ui.empty')"
            command-bar
            searchable
            search-name="q"
            :search-placeholder="__('local_procurement.vendor_ui.company_vendor')"
            :search-label="__('table.search.vendors_label')"
        >
            <x-slot:references>
                <x-ui.grid-command-item icon="arrow-left" :href="route('finance.dashboard')">
                    {{ __('common.labels_review.dashboard') }}
                </x-ui.grid-command-item>
            </x-slot:references>
            <x-slot:help>{{ __('local_procurement.vendor_ui.index_help') }}</x-slot:help>
        </x-ui.ag-grid>
    </div>

    <div id="financeVendorRequestsPane" role="tabpanel" aria-labelledby="financeVendorRequestsPane-tab" class="tab-pane" hidden>
        <x-ui.ag-grid
            id="financeVendorChangeRequestsGrid"
            :title="__('local_procurement.vendor_ui.requests_title')"
            variant="index"
            table-key="finance.vendor_change_requests"
            drill-action="detail"
            :data-url="route('finance.vendor-change-requests.grid-data')"
            :columns="$changeRequestColumns"
            :page-size="$changeRequestPageSize"
            :views-endpoint="$changeRequestViewPayload['views_endpoint']"
            :initial-view="$changeRequestViewPayload['initial_view']"
            :saved-views="$changeRequestViewPayload['saved_views']"
            :can-share-team-views="$changeRequestViewPayload['can_share_team_views']"
            :empty-description="__('local_procurement.vendor_ui.requests_help')"
            command-bar
            searchable
            :search-placeholder="__('table.search.vendor_change_requests_placeholder')"
            :search-label="__('table.search.vendor_change_requests_label')"
        >
            <x-slot:help>{{ __('local_procurement.vendor_ui.requests_help') }}</x-slot:help>
        </x-ui.ag-grid>
    </div>
</div>

@include('partials.vendor-change-request-modals', [
    'gridId' => 'financeVendorChangeRequestsGrid',
    'masterGridId' => 'financeVendorsGrid',
    'rejectPlaceholder' => __('local_procurement.vendor_ui.reject_example'),
])
@endsection

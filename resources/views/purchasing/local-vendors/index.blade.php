@extends('layouts.app')
@section('title', __('purchasing.closure.vendor_list_title'))
@section('page-title', __('local_procurement.labels.vendor_approval'))

@section('content')
@php
    $vendorTabs = [
        [
            'id' => 'purchasingLocalVendorsPane',
            'label' => __('local_procurement.labels.vendor_register'),
            'icon' => 'building-2',
        ],
        [
            'id' => 'purchasingVendorRequestsPane',
            'label' => __('common.final_review.pending_vendor_changes'),
            'icon' => 'clock',
            'count' => (int) ($pendingRequestCount ?? 0),
            'tone' => 'warning',
        ],
    ];
@endphp

<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('finance.copy_review.vendor_master')" />

    <x-ui.tab-list
        :label="__('finance.copy_review.vendor_master')"
        :tabs="$vendorTabs"
        active="purchasingLocalVendorsPane"
    />

    {{-- Each grid lives in its own [role="tabpanel"] so the primary Local Vendors grid stays sole grid in its section (`records` mode). --}}
    <div id="purchasingLocalVendorsPane" role="tabpanel" aria-labelledby="purchasingLocalVendorsPane-tab" class="tab-pane show active">
        <x-ui.ag-grid
            id="purchasingLocalVendorsGrid"
            :title="__('local_procurement.labels.vendor_register')"
            variant="index"
            table-key="purchasing.local_vendors"
            drill-action="detail"
            :data-url="route('purchasing.local-vendors.grid-data')"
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
                <x-ui.grid-command-item icon="arrow-left" :href="\App\Support\PurchasingNavigation::listUrl('purchasing.dashboard')">
                    {{ __('common.labels_review.dashboard') }}
                </x-ui.grid-command-item>
            </x-slot:references>
            <x-slot:help>{{ __('local_procurement.labels.vendor_help') }}</x-slot:help>
        </x-ui.ag-grid>
    </div>

    <div id="purchasingVendorRequestsPane" role="tabpanel" aria-labelledby="purchasingVendorRequestsPane-tab" class="tab-pane" hidden>
        <x-ui.ag-grid
            id="purchasingVendorChangeRequestsGrid"
            :title="__('common.final_review.pending_vendor_changes')"
            variant="index"
            table-key="purchasing.local_vendor_change_requests"
            drill-action="detail"
            :data-url="route('purchasing.local-vendors.change-requests.grid-data')"
            :columns="$changeRequestColumns"
            :page-size="$changeRequestPageSize"
            :views-endpoint="$changeRequestViewPayload['views_endpoint']"
            :initial-view="$changeRequestViewPayload['initial_view']"
            :saved-views="$changeRequestViewPayload['saved_views']"
            :can-share-team-views="$changeRequestViewPayload['can_share_team_views']"
            :empty-description="__('finance.copy_review.purchasing_vendor_help')"
            command-bar
            searchable
            :search-placeholder="__('table.search.vendor_change_requests_placeholder')"
            :search-label="__('table.search.vendor_change_requests_label')"
        >
            <x-slot:help>{{ __('finance.copy_review.purchasing_vendor_help') }}</x-slot:help>
        </x-ui.ag-grid>
    </div>
</div>

@include('partials.vendor-change-request-modals', [
    'gridId' => 'purchasingVendorChangeRequestsGrid',
    'masterGridId' => 'purchasingLocalVendorsGrid',
    'rejectPlaceholder' => __('finance.copy_review.vendor_reject'),
])
@endsection

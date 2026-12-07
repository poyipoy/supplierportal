@extends('layouts.app')

@section('title', __('supplier.titles.requisitions', ['period' => $period->display_label]))
@section('page-title', __('supplier.titles.requisitions_page', ['period' => $period->display_label]))

@section('content')
<div class="tw:grid tw:gap-4">
    {{-- 1. Breadcrumb & Compact Page Header --}}
    <x-ui.breadcrumb :items="[
        __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
        __('purchasing.breadcrumbs.quotation_periods') => route('supplier.quotations.index'),
        $period->display_label => null,
    ]" />

    <x-ui.page-header
        :title="__('supplier.titles.requisitions_page', ['period' => $period->display_label])"
        :eyebrow="__('supplier.copy.supplier_opportunities')"
        :description="__('supplier.copy.review_requisitions_and_manage_quotations_assigned_to_your_supplier_account')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('supplier.quotations.index')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" />
                <span>{{ __('supplier.copy.back_to_periods') }}</span>
            </x-ui.button>
            <x-export.advanced-modal
                export-key="supplier.quotations"
                :action="route('supplier.export.quotations')"
                :periods="collect([$period])"
                :initial-filters="['period_id' => $period->id]"
                :filter-selectors="[
                    'search' => '#filter_pr_number',
                    'status' => '#filter_status',
                ]"
                trigger-id="exportSupplierQuotationsBtn"
            />
        </x-slot:actions>
    </x-ui.page-header>

    {{-- 2. Operational Filter Bar (Single Search Input) --}}
    <x-ui.filter-bar
        id="supplierPeriodFilterBar"
        mode="live"
        :sticky="true"
        reset-id="resetFilter"
        :reset-label="__('supplier.copy.reset_filters')"
    >
        <x-slot:search>
            <label for="filter_pr_number" class="tw:sr-only">{{ __('supplier.copy.pr_number') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                type="search"
                id="filter_pr_number"
                name="search"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
                placeholder="{{ __('supplier.copy.e_g_req_05_2026_001') }}"
                autocomplete="off"
                aria-label="{{ __('supplier.copy.pr_number') }}"
                value="{{ request('search', request('pr_number')) }}"
            >
        </x-slot:search>

        <x-slot:filters>
            <label for="filter_status" class="tw:sr-only">{{ __('supplier.copy.my_quotation_status') }}</label>
            <select id="filter_status" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-52" aria-label="{{ __('supplier.copy.my_quotation_status') }}">
                <option value="">{{ __('supplier.copy.all_statuses') }}</option>
                <option value="unresponded" @selected(request('status') === 'unresponded')>{{ __('supplier.copy.awaiting_quotation') }}</option>
                <option value="draft" @selected(request('status') === 'draft')>{{ __('supplier.copy.draft') }}</option>
                <option value="revision_requested" @selected(request('status') === 'revision_requested')>{{ __('supplier.copy.revision_requested') }}</option>
                <option value="submitted" @selected(request('status') === 'submitted')>{{ __('supplier.copy.submitted') }}</option>
                <option value="all_unavailable" @selected(request('status') === 'all_unavailable')>{{ __('supplier.copy.all_unavailable') }}</option>
                <option value="accepted" @selected(request('status') === 'accepted')>{{ __('supplier.copy.accepted') }}</option>
                <option value="rejected" @selected(request('status') === 'rejected')>{{ __('supplier.copy.rejected') }}</option>
                <option value="cancelled" @selected(request('status') === 'cancelled')>{{ __('status.pr.cancelled') }}</option>
            </select>
        </x-slot:filters>

        <x-slot:chips>
            <x-ui.filter-chips id="filterChips" />
        </x-slot:chips>
    </x-ui.filter-bar>

    {{-- 3. ADASI AG Grid --}}
    <x-ui.ag-grid
        id="supplierQuotationsPeriodGrid"
        variant="index"
        mode="paginated"
        table-key="supplier.quotations.period"
        :title="__('supplier.copy.requisition_list')"
        :description="__('supplier.copy.filter_by_pr_number_or_your_quotation_status')"
        :data-url="route('supplier.quotations.period.grid-data', $period)"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        filter-bar-selector="#supplierPeriodFilterBar"
        filter-chips-selector="#filterChips"
    />
</div>
@endsection

@push('scripts')
<script>
(() => {
    const bootSupplierQuotationsPeriodFilterChips = () => {
        if (typeof window.AdasiFilterBar?.bindLive !== 'function') return;

        window.AdasiFilterBar.bindLive('#supplierPeriodFilterBar', {
            fields: [
                { key: 'search', label: @json(__('supplier.copy.pr_number')), selector: '#filter_pr_number', type: 'search' },
                { key: 'status', label: @json(__('supplier.copy.my_quotation_status')), selector: '#filter_status', type: 'select' },
            ],
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootSupplierQuotationsPeriodFilterChips, { once: true });
    } else {
        bootSupplierQuotationsPeriodFilterChips();
    }
})();
</script>
@endpush

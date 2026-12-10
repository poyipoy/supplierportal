@extends('layouts.app')

@section('title', __('supplier.titles.requisitions', ['period' => $period->display_label]))
@section('page-title', __('supplier.titles.requisitions_page', ['period' => $period->display_label]))

@section('content')
<div class="tw:grid tw:gap-4">
    {{-- 1. Compact Page Header --}}
    <x-ui.grid-page-title :title="__('supplier.titles.requisitions_page', ['period' => $period->display_label])" />

    {{-- 2. ADASI AG Grid --}}
    <x-ui.ag-grid
        id="supplierQuotationsPeriodGrid"
        variant="index"
        table-key="supplier.quotations.period"
        drill-action="detail"
        :title="__('supplier.copy.requisition_list')"
        :data-url="route('supplier.quotations.period.grid-data', $period)"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch ?? ''"
        :initial-filters="$initialFilters ?? []"
        command-bar
        searchable
        search-name="search"
        :search-placeholder="__('supplier.copy.e_g_req_05_2026_001')"
        :search-label="__('table.search.supplier_period_quotations_label')"
    >
        <x-slot:export>
            <x-export.grid-menu export-key="supplier.quotations" />
        </x-slot:export>
        <x-slot:references>
            <x-ui.grid-command-item :href="route('supplier.quotations.index')" icon="arrow-left">{{ __('supplier.copy.back_to_periods') }}</x-ui.grid-command-item>
        </x-slot:references>
        <x-slot:help>{{ __('supplier.copy.review_requisitions_and_manage_quotations_assigned_to_your_supplier_account') }}</x-slot:help>
    </x-ui.ag-grid>

    <x-export.advanced-modal
        export-key="supplier.quotations"
        :action="route('supplier.export.quotations')"
        :periods="collect([$period])"
        :initial-filters="['period_id' => $period->id]"
        triggers="external"
        grid-source="#supplierQuotationsPeriodGrid"
        :grid-map="['status' => 'status']"
    />
</div>
@endsection

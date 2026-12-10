@extends('layouts.app')

@section('title', __('purchasing.copy.quotation_list_adasi_portal'))
@section('page-title', __('purchasing.copy.supplier_quotations'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('purchasing.copy.supplier_quotations')" />

    {{-- Grid-First Workspace: the grid command bar carries search and export; the Status, Currency
         and PR No. filter cells and the scope chips replace the former filter bar. --}}
    <x-ui.ag-grid
        drill-action="detail"
        id="purchasingQuotationsGrid"
        :title="__('purchasing.copy.supplier_quotations')"
        variant="index"
        table-key="purchasing.quotations"
        :data-url="route('purchasing.quotations.grid-data')"
        :columns="$gridColumns"
        :initial-rows="$gridInitialRows"
        :initial-pagination="$gridInitialPagination"
        :page-size="$gridPageSize"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :scope-chips="$scopeChips"
        command-bar
        searchable
        :search-placeholder="__('purchasing.copy.search_quotations_placeholder')"
        :search-label="__('purchasing.copy.search_quotations_label')"
        :empty-title="__('purchasing.copy.no_quotations_received')"
        :empty-description="__('purchasing.copy.submitted_supplier_quotations_will_appear_here')"
    >
        <x-slot:export>
            <x-export.grid-menu export-key="purchasing.quotations" />
        </x-slot:export>
        <x-slot:help>{{ __('purchasing.copy.review_submitted_supplier_offers_validity_currency_and_workflow_status_across_requisitions') }}</x-slot:help>
    </x-ui.ag-grid>

    {{-- Rendered outside the grid section so grid shortcuts never fire from inside the dialog. --}}
    <x-export.advanced-modal
        export-key="purchasing.quotations"
        :action="route('purchasing.export.quotations')"
        :suppliers="$suppliers"
        :periods="\App\Models\Period::orderByDesc('year')->get()"
        triggers="external"
        grid-source="#purchasingQuotationsGrid"
        :grid-map="['status' => 'status', 'currency' => 'currency']"
    />
</div>
@endsection

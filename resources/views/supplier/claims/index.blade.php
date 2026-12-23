@extends('layouts.app')

@section('title', __('claims.copy.material_claims_adasi_portal'))
@section('page-title', __('claims.copy.material_claims'))

@section('content')
<div class="tw:grid tw:gap-4">
    {{-- Page Title --}}
    <x-ui.grid-page-title :title="__('claims.copy.material_claims')" />

    {{-- Claims AG Grid --}}
    <x-ui.ag-grid
        id="claimTable"
        variant="index"
        table-key="supplier.claims"
        drill-action="detail"
        :title="__('claims.copy.discrepancy_claims_from_adasi')"
        :data-url="route('supplier.claims.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        command-bar
        searchable
        search-name="search"
        :search-label="__('table.search.supplier_claims_label')"
        :search-placeholder="__('table.search.supplier_claims_placeholder')"
    >
        <x-slot:help>{{ __('claims.copy.review_and_respond_to_ng_quality_discrepancy_claims_assigned_to_your_supplier_purchase_orders') }}</x-slot:help>
    </x-ui.ag-grid>
</div>
@endsection

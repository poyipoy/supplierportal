@extends('layouts.app')

@section('title', __('claims.copy.material_claims_adasi_portal'))
@section('page-title', __('claims.copy.material_claims'))

@section('content')
<div class="tw:grid tw:gap-4">
    {{-- Breadcrumb & Compact Page Header --}}
    <x-ui.breadcrumb :items="[
        __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
        __('purchasing.breadcrumbs.material_claims') => null,
    ]" />

    <x-ui.page-header
        :title="__('claims.copy.material_claims')"
        :eyebrow="__('claims.copy.quality_management')"
        :description="__('claims.copy.review_and_respond_to_ng_quality_discrepancy_claims_assigned_to_your_supplier_purchase_orders')"
    />

    <x-ui.alert tone="warning" :title="__('claims.copy.response_required')">{{ __('claims.copy.claims_marked_as') }} <strong>{{ __('claims.copy.pending') }}</strong> {{ __('claims.copy.require_your_official_response_and_proposed_resolution_before_the_stated_deadline') }}</x-ui.alert>

    {{-- Claims AG Grid --}}
    <x-ui.ag-grid
        id="claimTable"
        variant="index"
        mode="paginated"
        table-key="supplier.claims"
        :title="__('claims.copy.discrepancy_claims_from_adasi')"
        :description="__('claims.copy.the_list_is_scoped_strictly_to_purchase_orders_issued_to_your_company')"
        :data-url="route('supplier.claims.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
    />
</div>
@endsection

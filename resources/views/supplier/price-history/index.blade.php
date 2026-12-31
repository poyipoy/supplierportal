@extends('layouts.app')

@section('title', __('supplier.copy.price_history_adasi_portal'))
@section('page-title', __('supplier.copy.material_price_history'))

@section('content')
<div class="tw:grid tw:gap-4">
    {{-- Compact Page Header --}}
    <x-ui.page-header
        :title="__('supplier.copy.purchase_price_history')"
        :description="__('supplier.copy.monitor_original_quoted_prices_by_material_and_transaction_currency_for_your_company')"
    />

    {{-- Tabs --}}
    <x-supplier.price-history-tabs active="overview" />

    {{-- Price History AG Grid (InfiniteRowModel) --}}
    <x-ui.ag-grid
        id="overviewTable"
        variant="index"
        mode="records"
        height="clamp(24rem, 58dvh, 44rem)"
        table-key="supplier.price_history"
        drill-action="detail"
        :title="__('supplier.copy.materials_and_latest_pricing')"
        :description="__('supplier.copy.original_price_ranges_grouped_by_material_and_transaction_currency')"
        :data-url="route('supplier.price-history.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        command-bar
    />
</div>
@endsection

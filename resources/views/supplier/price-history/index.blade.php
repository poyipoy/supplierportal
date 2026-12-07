@extends('layouts.app')

@section('title', __('supplier.copy.price_history_adasi_portal'))
@section('page-title', __('supplier.copy.material_price_history'))

@section('content')
<div class="tw:grid tw:gap-4">
    {{-- Breadcrumb & Compact Page Header --}}
    <x-ui.breadcrumb :items="[
        __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
        __('purchasing.breadcrumbs.price_history') => null,
    ]" />

    <x-ui.page-header
        :title="__('supplier.copy.purchase_price_history')"
        :eyebrow="__('supplier.copy.commercial_intelligence')"
        :description="__('supplier.copy.monitor_original_quoted_prices_by_material_and_transaction_currency_for_your_company')"
    />

    {{-- Tabs --}}
    <x-supplier.price-history-tabs active="overview" />

    {{-- 2 Metrics Strip --}}
    <div class="tw:grid tw:gap-px tw:overflow-hidden tw:rounded-ui-md tw:border tw:border-outline tw:bg-outline-variant tw:shadow-ui-surface tw:sm:grid-cols-2">
        <x-ui.metric-card
            flat
            :label="__('supplier.copy.materials_offered')"
            :value="number_format($stats['total_materials'] ?? 0, 0, ',', '.')"
            icon="package"
            tone="primary"
        />
        <x-ui.metric-card
            flat
            :label="__('supplier.copy.total_quotation_items')"
            :value="number_format($stats['total_quotations'] ?? 0, 0, ',', '.')"
            icon="receipt"
            tone="success"
        />
    </div>

    {{-- Price History AG Grid (InfiniteRowModel) --}}
    <x-ui.ag-grid
        id="overviewTable"
        variant="index"
        mode="infinite"
        height="clamp(24rem, 58dvh, 44rem)"
        table-key="supplier.price_history"
        :title="__('supplier.copy.materials_and_latest_pricing')"
        :description="__('supplier.copy.original_price_ranges_grouped_by_material_and_transaction_currency')"
        :data-url="route('supplier.price-history.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
    />
</div>
@endsection

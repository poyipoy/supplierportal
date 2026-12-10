@extends('layouts.app')
@section('title', __('finance.closure.ga_title', ['audience' => 'Purchasing']))
@section('page-title', __('finance.drp.ga_heading'))

@section('content')
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-3 tw:min-w-0">
    <x-ui.grid-page-title :title="__('finance.drp.general_affairs')">
        <x-slot:status>
            <x-ui.alert tone="info" :title="__('finance.drp_surface.ga_monitor')">
                {{ __('finance.copy_review.ga_read_only') }}
            </x-ui.alert>
        </x-slot:status>
    </x-ui.grid-page-title>

    <x-ui.ag-grid
        id="purchasingDrpGaGrid"
        :title="__('finance.drp.ga_list')"
        variant="index"
        :selectable="false"
        table-key="purchasing.drp.ga"
        drill-action="detail"
        :data-url="route('purchasing.drp.ga.grid-data')"
        :columns="$batchGridColumns"
        :initial-rows="$batchGridInitialRows"
        :initial-pagination="$batchGridInitialPagination"
        :initial-totals="$batchGridInitialTotals"
        :page-size="$batchGridPageSize"
        :views-endpoint="$batchTableViewPayload['views_endpoint']"
        :initial-view="$batchTableViewPayload['initial_view']"
        :saved-views="$batchTableViewPayload['saved_views']"
        :can-share-team-views="$batchTableViewPayload['can_share_team_views']"
        :empty-description="__('finance.drp.empty_ga')"
        command-bar
    >
        <x-slot:references>
            <x-ui.grid-command-item icon="layout-dashboard" :href="\App\Support\PurchasingNavigation::listUrl('purchasing.dashboard')">
                {{ __('common.labels_review.dashboard') }}
            </x-ui.grid-command-item>
            <x-ui.grid-command-item icon="wallet" :href="\App\Support\PurchasingNavigation::listUrl('purchasing.drp.supplier')">
                {{ __('navigation.drp_supplier') }}
            </x-ui.grid-command-item>
            <x-ui.grid-command-item icon="badge-check" :href="\App\Support\PurchasingNavigation::listUrl('purchasing.drp.paid.index')">
                {{ __('navigation.drp_paid') }}
            </x-ui.grid-command-item>
        </x-slot:references>
        <x-slot:help>{{ __('finance.drp_surface.ga_monitor_help') }}</x-slot:help>
    </x-ui.ag-grid>
</div>
@endsection

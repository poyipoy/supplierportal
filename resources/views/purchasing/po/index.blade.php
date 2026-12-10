@extends('layouts.app')

@section('title', __('purchasing.copy.purchase_order_list_adasi_portal'))
@section('page-title', __('purchasing.copy.purchase_orders'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('purchasing.copy.purchase_orders')" />

    {{-- Grid-First Workspace: the grid command bar carries search, export and page commands; the
         Status filter cell and the scope chips replace the former filter bar. --}}
    <x-ui.mmt-workspace
        id="poMmtWorkspace"
        satellite-id="po-mmt-satellite"
        :master-label="__('purchasing.mmt.master_label')"
        :satellite-title="__('purchasing.mmt.satellite_title')"
        :satellite-empty-title="__('purchasing.mmt.satellite_empty_title')"
        :satellite-empty="__('purchasing.mmt.satellite_empty')"
        :master-frameless="true"
        :resizable="true"
        :initial-split-ratio="(int) ($tableViewPayload['initial_view']['state']['mmt_split_ratio'] ?? 55)"
        :initial-orientation="(string) ($tableViewPayload['initial_view']['state']['mmt_orientation'] ?? 'vertical')"
    >
        <x-ui.ag-grid
            drill-action="detail"
            id="poGrid"
            variant="index"
            table-key="purchasing.purchase_orders"
            :title="__('purchasing.copy.purchase_orders')"
            :data-url="route('purchasing.purchase-orders.grid-data')"
            :views-endpoint="$tableViewPayload['views_endpoint']"
            :initial-view="$tableViewPayload['initial_view']"
            :saved-views="$tableViewPayload['saved_views']"
            :can-share-team-views="$tableViewPayload['can_share_team_views']"
            :columns="$gridColumns"
            :page-size="$pageSize"
            :initial-search="$initialSearch"
            :initial-filters="$initialFilters"
            :scope-chips="$scopeChips"
            command-bar
            searchable
            :search-placeholder="__('purchasing.copy.e_g_po_05_2026_001_or_supplier_name')"
            :search-label="__('purchasing.copy.search_po_supplier_or_pr')"
            mmt-workspace-selector="#poMmtWorkspace"
        >
            <x-slot:export>
                <x-export.grid-menu export-key="purchasing.po" />
            </x-slot:export>
            <x-slot:commands>
                <x-ui.grid-command-item :href="route('purchasing.purchase-orders.consolidate-awards')" icon="layers">{{ __('purchasing.copy.consolidate_selected_items') }}</x-ui.grid-command-item>
            </x-slot:commands>
            <x-slot:help>{{ __('purchasing.copy.track_supplier_orders_reference_requisitions_arrival_targets_and_workflow_statuses') }}</x-slot:help>
        </x-ui.ag-grid>
    </x-ui.mmt-workspace>

    {{-- Rendered outside the grid section so grid shortcuts never fire from inside the dialog. --}}
    <x-export.advanced-modal
        export-key="purchasing.po"
        :action="route('purchasing.export.purchase-orders')"
        :suppliers="$suppliers"
        triggers="external"
        grid-source="#poGrid"
        :grid-map="['status' => 'status']"
    />
</div>
@endsection

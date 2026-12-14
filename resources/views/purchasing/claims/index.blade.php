@extends('layouts.app')

@section('title', __('claims.copy.material_claims_adasi_portal'))
@section('page-title', __('claims.copy.material_claims'))

@section('content')
<div class="tw:grid tw:gap-4">
    {{-- 1. Page Title --}}
    <x-ui.grid-page-title :title="__('claims.copy.material_claims')" />

    {{-- 2. Queue Tabs --}}
    <x-ui.tab-list
        :label="__('claims.copy.claim_queues')"
        active="action"
        :tabs="[
            ['id' => 'action', 'label' => __('claims.copy.action_required'), 'icon' => 'triangle-alert', 'count' => $actionCount, 'tone' => 'error'],
            ['id' => 'history', 'label' => __('claims.copy.claim_history'), 'icon' => 'history', 'count' => $historyCount],
        ]"
    />

    {{-- 3. Queue Panes --}}
    <div id="claimTabsContent">
        {{-- Tab 1: Action Required --}}
        <div class="active" id="action" role="tabpanel" aria-labelledby="action-tab" tabindex="0">
            <div class="tw:grid tw:gap-3">
                <x-ui.alert tone="warning" :title="__('claims.copy.claim_initiation_required')">{{ __('claims.copy.the_purchase_orders_below_failed_qc_inspection_with_an_ng_result_submit_a_formal_claim_to_initiate_r') }}</x-ui.alert>

                <x-ui.ag-grid
                    id="actionTable"
                    variant="index"
                    table-key="purchasing.claims.action_needed"
                    drill-action="detail"
                    :title="__('claims.copy.action_required')"
                    :data-url="route('purchasing.claims.action-needed.grid-data')"
                    :views-endpoint="$actionTableViewPayload['views_endpoint']"
                    :initial-view="$actionTableViewPayload['initial_view']"
                    :saved-views="$actionTableViewPayload['saved_views']"
                    :can-share-team-views="$actionTableViewPayload['can_share_team_views']"
                    :columns="$actionGridColumns"
                    :page-size="$pageSize"
                    command-bar
                    searchable
                    search-name="search"
                    :search-label="__('table.search.purchasing_claims_action_label')"
                    :search-placeholder="__('table.search.purchasing_claims_action_placeholder')"
                >
                    <x-slot:help>{{ __('claims.copy.submit_claims_for_ng_quality_inspections_and_monitor_supplier_resolution_progress') }}</x-slot:help>
                </x-ui.ag-grid>
            </div>
        </div>

        {{-- Tab 2: Claim History --}}
        <div id="history" role="tabpanel" aria-labelledby="history-tab" tabindex="0" hidden>
            <x-ui.ag-grid
                id="historyTable"
                variant="index"
                table-key="purchasing.claims.history"
                drill-action="detail"
                :title="__('claims.copy.claim_history')"
                :data-url="route('purchasing.claims.history.grid-data')"
                :views-endpoint="$historyTableViewPayload['views_endpoint']"
                :initial-view="$historyTableViewPayload['initial_view']"
                :saved-views="$historyTableViewPayload['saved_views']"
                :can-share-team-views="$historyTableViewPayload['can_share_team_views']"
                :columns="$historyGridColumns"
                :page-size="$pageSize"
                command-bar
                searchable
                search-name="search"
                :search-label="__('table.search.purchasing_claims_history_label')"
                :search-placeholder="__('table.search.purchasing_claims_history_placeholder')"
            >
                <x-slot:help>{{ __('claims.copy.submit_claims_for_ng_quality_inspections_and_monitor_supplier_resolution_progress') }}</x-slot:help>
            </x-ui.ag-grid>
        </div>
    </div>
</div>
@endsection

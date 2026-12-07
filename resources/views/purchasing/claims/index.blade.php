@extends('layouts.app')

@section('title', __('claims.copy.material_claims_adasi_portal'))
@section('page-title', __('claims.copy.material_claims'))

@section('content')
<div class="tw:grid tw:gap-4">
    {{-- 1. Compact Page Header --}}
    <x-ui.page-header
        :title="__('claims.copy.material_claims')"
        :eyebrow="__('claims.copy.purchasing')"
        :description="__('claims.copy.submit_claims_for_ng_quality_inspections_and_monitor_supplier_resolution_progress')"
    />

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
                    mode="paginated"
                    table-key="purchasing.claims.action_needed"
                    :aria-label="__('claims.copy.action_required')"
                    :data-url="route('purchasing.claims.action-needed.grid-data')"
                    :views-endpoint="$actionTableViewPayload['views_endpoint']"
                    :initial-view="$actionTableViewPayload['initial_view']"
                    :saved-views="$actionTableViewPayload['saved_views']"
                    :can-share-team-views="$actionTableViewPayload['can_share_team_views']"
                    :columns="$actionGridColumns"
                    :page-size="$pageSize"
                />
            </div>
        </div>

        {{-- Tab 2: Claim History --}}
        <div id="history" role="tabpanel" aria-labelledby="history-tab" tabindex="0" hidden>
            <x-ui.ag-grid
                id="historyTable"
                variant="index"
                mode="paginated"
                table-key="purchasing.claims.history"
                :aria-label="__('claims.copy.claim_history')"
                :data-url="route('purchasing.claims.history.grid-data')"
                :views-endpoint="$historyTableViewPayload['views_endpoint']"
                :initial-view="$historyTableViewPayload['initial_view']"
                :saved-views="$historyTableViewPayload['saved_views']"
                :can-share-team-views="$historyTableViewPayload['can_share_team_views']"
                :columns="$historyGridColumns"
                :page-size="$pageSize"
            />
        </div>
    </div>
</div>
@endsection

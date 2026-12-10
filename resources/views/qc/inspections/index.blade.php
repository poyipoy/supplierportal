@extends('layouts.app')

@section('title', __('qc.copy.qc_inspections_adasi_portal'))
@section('page-title', __('qc.copy.qc_inspections'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('qc.copy.qc_inspections')" />

    {{-- Queue Tabs: a deep link with History criteria opens the History tab server-side. --}}
    <x-ui.tab-list
        :label="__('qc.copy.inspection_queues')"
        :active="$activeTab"
        :tabs="[
            ['id' => 'waiting', 'label' => __('qc.copy.waiting_for_inspection'), 'icon' => 'clock', 'count' => $waitingCount, 'tone' => 'warning'],
            ['id' => 'history', 'label' => __('qc.copy.inspection_history'), 'icon' => 'history', 'count' => $historyCount],
        ]"
    />

    {{-- Grid-First Workspace: each pane's grid carries its own command bar; only History exports. --}}
    <div class="tab-content" id="inspectionTabsContent">
        <div @class(['tab-pane', 'active' => $activeTab === 'waiting']) id="waiting" role="tabpanel" aria-labelledby="waiting-tab" tabindex="0" @if($activeTab !== 'waiting') hidden @endif>
            <div class="tw:grid tw:gap-3">
                <x-ui.alert tone="info">{{ __('qc.copy.shipments_in_this_queue_have_arrived_at_the_warehouse_and_require_physical_qc_inspection') }}</x-ui.alert>

                <x-ui.ag-grid
                    drill-action="detail"
                    id="waitingTable"
                    variant="index"
                    table-key="qc.inspections.waiting"
                    :title="__('qc.copy.waiting_for_inspection')"
                    :data-url="route('qc.inspections.waiting.grid-data')"
                    :views-endpoint="$waitingTableViewPayload['views_endpoint']"
                    :initial-view="$waitingTableViewPayload['initial_view']"
                    :saved-views="$waitingTableViewPayload['saved_views']"
                    :can-share-team-views="$waitingTableViewPayload['can_share_team_views']"
                    :columns="$waitingGridColumns"
                    :page-size="$pageSize"
                    command-bar
                    searchable
                    :search-placeholder="__('qc.copy.search_waiting_placeholder')"
                    :search-label="__('qc.copy.search_waiting_label')"
                >
                    <x-slot:help>{{ __('qc.copy.process_arrived_shipments_waiting_for_quality_evaluation_and_review_completed_inspection_history') }}</x-slot:help>
                </x-ui.ag-grid>
            </div>
        </div>

        <div @class(['tab-pane', 'active' => $activeTab === 'history']) id="history" role="tabpanel" aria-labelledby="history-tab" tabindex="0" @if($activeTab !== 'history') hidden @endif>
            <x-ui.ag-grid
                drill-action="detail"
                id="historyTable"
                variant="index"
                table-key="qc.inspections.history"
                :title="__('qc.copy.inspection_history')"
                :data-url="route('qc.inspections.history.grid-data')"
                :views-endpoint="$historyTableViewPayload['views_endpoint']"
                :initial-view="$historyTableViewPayload['initial_view']"
                :saved-views="$historyTableViewPayload['saved_views']"
                :can-share-team-views="$historyTableViewPayload['can_share_team_views']"
                :columns="$historyGridColumns"
                :page-size="$pageSize"
                :initial-filters="$historyInitialFilters"
                :scope-chips="$historyScopeChips"
                command-bar
                searchable
                :search-placeholder="__('qc.copy.search_history_placeholder')"
                :search-label="__('qc.copy.search_history_label')"
            >
                <x-slot:export>
                    <x-export.grid-menu export-key="qc.inspections" />
                </x-slot:export>
                <x-slot:help>{{ __('qc.copy.process_arrived_shipments_waiting_for_quality_evaluation_and_review_completed_inspection_history') }}</x-slot:help>
            </x-ui.ag-grid>
        </div>
    </div>

    {{-- Rendered outside the grid section so grid shortcuts never fire from inside the dialog. --}}
    <x-export.advanced-modal
        export-key="qc.inspections"
        :action="route('qc.export.inspections')"
        triggers="external"
        grid-source="#historyTable"
        :grid-map="['status' => 'status']"
    />
</div>
@endsection

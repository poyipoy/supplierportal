{{-- The queue and the latest results: the same grids as the QC Inspections page. --}}
@php($recentGrid = \App\Support\Grid\QcLocalGrids::recentInspections($recentInspections, $regionalFormatter))

<div class="ui-qc-lists">
    <x-ui.tab-list
        :label="__('qc.copy.inspection_queues')"
        active="qcDashboardWaiting"
        :tabs="[
            ['id' => 'qcDashboardWaiting', 'label' => __('qc.copy.waiting_for_inspection'), 'icon' => 'clock', 'count' => $waitingInspections, 'tone' => 'warning'],
            ['id' => 'qcDashboardRecent', 'label' => __('qc.copy.recent_inspection_activity'), 'icon' => 'history'],
        ]"
    />

    <div class="tab-content">
        <div class="tab-pane active" id="qcDashboardWaiting" role="tabpanel" aria-labelledby="qcDashboardWaiting-tab" tabindex="0">
            <x-ui.ag-grid
                drill-action="start_inspection"
                id="qcDashboardWaitingGrid"
                variant="index"
                table-key="qc.inspections.waiting"
                :title="__('qc.copy.waiting_for_inspection')"
                :data-url="route('qc.inspections.waiting.grid-data')"
                :views-endpoint="$waitingTableView['views_endpoint']"
                :initial-view="$waitingTableView['initial_view']"
                :saved-views="$waitingTableView['saved_views']"
                :can-share-team-views="$waitingTableView['can_share_team_views']"
                :columns="$waitingGridColumns"
                :page-size="$pageSize"
                :empty-title="__('qc.dashboard.nothing_waiting')"
                :empty-description="__('qc.dashboard.nothing_waiting_detail')"
                command-bar
                searchable
                :search-placeholder="__('qc.copy.search_waiting_placeholder')"
                :search-label="__('qc.copy.search_waiting_label')"
            >
                <x-slot:help>{{ __('qc.copy.process_arrived_shipments_waiting_for_quality_evaluation_and_review_completed_inspection_history') }}</x-slot:help>
            </x-ui.ag-grid>
        </div>

        <div class="tab-pane" id="qcDashboardRecent" role="tabpanel" aria-labelledby="qcDashboardRecent-tab" tabindex="0" hidden>
            <x-ui.ag-grid
                drill-action="detail"
                id="qcDashboardRecentGrid"
                variant="detail"
                mode="local"
                :qbe="false"
                :title="__('qc.copy.recent_inspection_activity')"
                :columns="$recentGrid['columns']"
                :initial-rows="$recentGrid['rows']"
                :local-total="$recentGrid['total']"
                :local-truncated="$totalInspections > $recentGrid['total']"
                :empty-title="__('qc.copy.no_inspections_recorded_yet')"
                :empty-description="__('qc.copy.completed_quality_inspections_will_appear_here')"
                command-bar
            >
                <x-slot:tools>
                    <x-ui.grid-command :href="route('qc.inspections.index', ['tab' => 'history'])" icon="history" :label="__('qc.copy.view_full_history')" />
                </x-slot:tools>
            </x-ui.ag-grid>
        </div>
    </div>
</div>

@extends('layouts.app')
@section('title', __('local_procurement.register.title'))
@section('page-title', __('local_procurement.register.title'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('local_procurement.register.title')" />

    {{-- Resizable Multi Main Table Workspace (AG Grid Master + Satellite Preview) --}}
    <x-ui.mmt-workspace
        id="localPoMmtWorkspace"
        satellite-id="local-po-mmt-satellite"
        :master-label="__('local_procurement.mmt.master_label')"
        :satellite-title="__('local_procurement.mmt.satellite_title')"
        :satellite-empty-title="__('local_procurement.mmt.satellite_empty_title')"
        :satellite-empty="__('local_procurement.mmt.satellite_empty')"
        :master-frameless="true"
        :resizable="true"
        :initial-split-ratio="(int) ($tableViewPayload['initial_view']['state']['mmt_split_ratio'] ?? 55)"
        :initial-orientation="(string) ($tableViewPayload['initial_view']['state']['mmt_orientation'] ?? 'vertical')"
    >
        <x-ui.ag-grid
            :id="$gridId ?? 'localPoGrid'"
            variant="index"
            :title="__('local_procurement.list.local')"
            :aria-label="__('local_procurement.list.local')"
            :table-key="$gridTableKey"
            drill-action="detail"
            :data-url="$gridDataUrl"
            :views-endpoint="$tableViewPayload['views_endpoint'] ?? null"
            :initial-view="$tableViewPayload['initial_view'] ?? null"
            :saved-views="$tableViewPayload['saved_views'] ?? []"
            :can-share-team-views="$tableViewPayload['can_share_team_views'] ?? false"
            :columns="$gridColumns"
            :initial-rows="$gridInitialRows"
            :initial-pagination="$gridInitialPagination"
            :initial-totals="$gridInitialTotals"
            :page-size="$gridPageSize"
            :initial-search="$initialSearch ?? ''"
            :initial-filters="$initialFilters ?? []"
            :scope-chips="$scopeChips ?? []"
            command-bar
            searchable
            search-name="q"
            :search-placeholder="__('local_procurement.filters.po_search')"
            :search-label="__('table.search.local_po_label')"
            :empty-title="__('local_procurement.list.local')"
            :empty-description="__('local_procurement.empty.po')"
            mmt-workspace-selector="#localPoMmtWorkspace"
        >
            <x-slot:create>
                <x-ui.grid-command
                    create
                    :href="route($routePrefix.'.create')"
                    :label="__('local_procurement.actions.new_po_short')"
                    :aria-label="__('local_procurement.actions.new_po_command')"
                />
            </x-slot:create>
            <x-slot:commands>
                <x-ui.grid-command-item icon="file-up" modal="#uploadPoDocumentModal">
                    {{ __('local_procurement.actions.upload_po_command') }}
                </x-ui.grid-command-item>
                <x-ui.grid-command-item icon="file-up" modal="#uploadGrBulkModal">
                    {{ __('local_procurement.gr_documents.command') }}
                </x-ui.grid-command-item>
                <x-ui.grid-command-item separator />
                <x-ui.grid-command-item icon="file-spreadsheet" modal="#localPoImportModal">
                    {{ __('local_procurement.import.po_command') }}
                </x-ui.grid-command-item>
                <x-ui.grid-command-item icon="package-check" modal="#localGrImportModal">
                    {{ __('local_procurement.import.gr_command') }}
                </x-ui.grid-command-item>
            </x-slot:commands>
            <x-slot:help>{{ __('local_procurement.register.help') }}</x-slot:help>
        </x-ui.ag-grid>
    </x-ui.mmt-workspace>
</div>

@include('finance.local-procurement._import_po_modal')
@include('finance.local-procurement._import_gr_modal')
@include('finance.local-procurement._upload_po_modal')
@include('finance.local-procurement._upload_gr_modal')
@endsection

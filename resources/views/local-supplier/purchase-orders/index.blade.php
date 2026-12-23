@extends('layouts.app')
@section('title', __('local_procurement.closure.po_title'))
@section('page-title', __('local_procurement.closure.po_title'))

@section('content')
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-3 tw:min-w-0">
    <x-ui.grid-page-title :title="__('local_procurement.list.title')">
        @if($supplierAuditInvoiceBlock ?? null)
            <x-slot:status>
                @include('local-supplier.supplier-audits._invoice-block-banner')
            </x-slot:status>
        @endif
    </x-ui.grid-page-title>

    {{-- Resizable Multi Main Table Workspace (AG Grid Master + Satellite Preview) --}}
    <p id="supplier-local-po-mmt-hint" class="tw:sr-only">{{ __('local_procurement.mmt.row_hint') }}</p>
    <x-ui.mmt-workspace
        id="supplierLocalPoMmtWorkspace"
        satellite-id="supplier-local-po-mmt-satellite"
        :master-label="__('local_procurement.mmt.master_label')"
        :satellite-title="__('local_procurement.mmt.satellite_title')"
        :satellite-empty-title="__('local_procurement.mmt.satellite_empty_title')"
        :satellite-empty="__('local_procurement.mmt.satellite_empty')"
        :master-frameless="true"
        :resizable="true"
        :initial-split-ratio="$tableViewPayload['initial_view']['state']['mmt_split_ratio'] ?? null"
        :initial-orientation="(string) ($tableViewPayload['initial_view']['state']['mmt_orientation'] ?? 'vertical')"
    >
        <x-ui.ag-grid
            :id="$gridId ?? 'supplierLocalPoGrid'"
            variant="index"
            :title="__('local_procurement.review.registered')"
            :aria-label="__('local_procurement.review.registered')"
            aria-describedby="supplier-local-po-mmt-hint"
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
            command-bar
            searchable
            search-name="q"
            :search-placeholder="__('local_procurement.filters.po_search')"
            :search-label="__('table.search.local_po_label')"
            :empty-title="__('local_procurement.review.registered')"
            :empty-description="!empty($initialSearch) || !empty($initialFilters) ? __('local_procurement.empty.po_filtered') : __('local_procurement.empty.po')"
            mmt-workspace-selector="#supplierLocalPoMmtWorkspace"
        >
            <x-slot:create>
                <x-ui.grid-command
                    create
                    :href="route('local-supplier.invoices.create')"
                    :disabled="(bool) ($supplierAuditInvoiceBlock ?? null)"
                    :aria-label="__('local_invoice.actions.new_invoice_command')"
                    :title="$supplierAuditInvoiceBlockReason ?? null"
                    :data-ui-tooltip="$supplierAuditInvoiceBlockReason ?? null"
                    :aria-describedby="($supplierAuditInvoiceBlock ?? null) ? 'supplierAuditInvoiceBlockMessage' : null"
                />
            </x-slot:create>
            <x-slot:references>
                <x-ui.grid-command-item icon="arrow-left" :href="route('local-supplier.dashboard')">
                    {{ __('common.labels_review.dashboard') }}
                </x-ui.grid-command-item>
                @if($supplierAuditInvoiceBlock ?? null)
                    <x-ui.grid-command-item icon="clipboard-check" :href="route('local-supplier.supplier-audits.edit', $supplierAuditInvoiceBlock)">
                        {{ __('supplier_audit.invoice_block.banner_action') }}
                    </x-ui.grid-command-item>
                @endif
            </x-slot:references>
            <x-slot:help>{{ __('local_procurement.review.po_help') }}</x-slot:help>
        </x-ui.ag-grid>
    </x-ui.mmt-workspace>
</div>
@endsection

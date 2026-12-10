@php
    $isSupplierGrid = ($poShowRouteName ?? '') === 'supplier.purchase-orders.show';
    $gridId = $gridId ?? ($isSupplierGrid ? 'supplierOutstandingMaterialsGrid' : 'purchasingOutstandingMaterialsGrid');
    $tableKey = $tableKey ?? ($isSupplierGrid ? 'supplier.outstanding_materials' : 'purchasing.outstanding_materials');
    $gridDataUrl = $gridDataUrl ?? ($isSupplierGrid
        ? route('supplier.outstanding-materials.grid-data')
        : route('purchasing.outstanding-materials.grid-data'));
@endphp

<x-ui.ag-grid
    :id="$gridId"
    :title="__('purchasing.outstanding_materials.title')"
    variant="index"
    :table-key="$tableKey"
    drill-action="detail"
    :data-url="$gridDataUrl"
    :columns="$gridColumns"
    :initial-rows="$gridInitialRows"
    :initial-pagination="$gridInitialPagination"
    :initial-search="$initialSearch ?? ''"
    :initial-filters="$initialFilters ?? []"
    :scope-chips="$scopeChips ?? []"
    :page-size="$gridPageSize"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :empty-title="__('purchasing.outstanding_materials.empty_title')"
    :empty-description="__('purchasing.outstanding_materials.empty_description')"
    command-bar
    searchable
    search-name="search"
    :search-placeholder="$isSupplierGrid ? __('table.search.outstanding_supplier_placeholder') : __('purchasing.outstanding_materials.search_placeholder')"
    :search-label="__('table.search.outstanding_label')"
>
    <x-slot:help>{{ __('purchasing.outstanding_materials.subtitle') }}</x-slot:help>
</x-ui.ag-grid>

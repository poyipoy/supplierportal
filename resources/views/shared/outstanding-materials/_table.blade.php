@php
    $isSupplierGrid = ($poShowRouteName ?? '') === 'supplier.purchase-orders.show';
    $gridId = $gridId ?? ($isSupplierGrid ? 'supplierOutstandingMaterialsGrid' : 'purchasingOutstandingMaterialsGrid');
    $tableKey = $tableKey ?? ($isSupplierGrid ? 'supplier.outstanding_materials' : 'purchasing.outstanding_materials');
    $gridDataUrl = $gridDataUrl ?? ($isSupplierGrid
        ? route('supplier.outstanding-materials.grid-data')
        : route('purchasing.outstanding-materials.grid-data'));
    $filterBarSelector = $filterBarSelector ?? ($isSupplierGrid ? '#supplierOutstandingFilterForm' : '#outstandingFilterForm');
    $initialExtraParams = array_filter([
        'status' => $filters['status'] ?? null,
        'supplier_id' => $isSupplierGrid ? null : ($filters['supplier_id'] ?? null),
    ], static fn ($value) => $value !== null && $value !== '');
@endphp

<x-ui.ag-grid
    :id="$gridId"
    :title="__('purchasing.outstanding_materials.title')"
    variant="index"
    mode="paginated"
    :table-key="$tableKey"
    :data-url="$gridDataUrl"
    :filter-bar-selector="$filterBarSelector"
    :columns="$gridColumns"
    :initial-rows="$gridInitialRows"
    :initial-pagination="$gridInitialPagination"
    :initial-extra-params="$initialExtraParams"
    :page-size="$gridPageSize"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :empty-title="__('purchasing.outstanding_materials.empty_title')"
    :empty-description="__('purchasing.outstanding_materials.empty_description')"
/>

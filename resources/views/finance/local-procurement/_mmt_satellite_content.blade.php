@php
    $invoiceRoute = match ($routePrefix) {
        'purchasing.local-procurement' => 'purchasing.local-invoices.show',
        'local-supplier.purchase-orders' => 'local-supplier.invoices.show',
        default => 'finance.invoices.show',
    };
@endphp

@if($activeTab === 'goods-receipts')
    @if($goodsReceipts->isEmpty())
        <x-ui.empty-state icon="package-check" :title="__('local_procurement.mmt.empty.goods_receipts')" class="tw:py-6" />
    @else
        @php
            $grGrid = \App\Support\Grid\MmtSatelliteLocalGrids::localGoodsReceipts($goodsReceipts, $invoiceRoute, $regionalFormatter, request());
        @endphp
        <div class="ui-focus-ring" role="region" tabindex="0" aria-label="{{ __('local_procurement.mmt.table_regions.goods_receipts') }}">
            <x-ui.ag-grid
                id="localPoSatelliteGrGrid"
                variant="detail"
                mode="local"
                :columns="$grGrid['columns']"
                :initial-rows="$grGrid['rows']"
                :local-total="$grGrid['total']"
                :local-truncated="$grGrid['truncated']"
                :aria-label="__('local_procurement.mmt.table_regions.goods_receipts')"
                :qbe-open="false"
            />
        </div>
    @endif
@elseif($activeTab === 'invoices')
    @if($invoices->isEmpty())
        <x-ui.empty-state icon="receipt" :title="__('local_procurement.mmt.empty.invoices')" class="tw:py-6" />
    @else
        @php
            $invGrid = \App\Support\Grid\MmtSatelliteLocalGrids::localInvoices($invoices, $invoiceRoute, $regionalFormatter, request());
        @endphp
        <div class="ui-focus-ring" role="region" tabindex="0" aria-label="{{ __('local_procurement.mmt.table_regions.invoices') }}">
            <x-ui.ag-grid
                id="localPoSatelliteInvoicesGrid"
                variant="detail"
                mode="local"
                drill-action="detail"
                :columns="$invGrid['columns']"
                :initial-rows="$invGrid['rows']"
                :local-total="$invGrid['total']"
                :local-truncated="$invGrid['truncated']"
                :aria-label="__('local_procurement.mmt.table_regions.invoices')"
                :qbe-open="false"
            />
        </div>
    @endif
@else
    @if($documents->isEmpty())
        <x-ui.empty-state icon="file-text" :title="__('local_procurement.mmt.empty.documents')" class="tw:py-6" />
    @else
        @php
            $docGrid = \App\Support\Grid\MmtSatelliteLocalGrids::localDocuments($documents, $regionalFormatter, request());
        @endphp
        <div class="ui-focus-ring" role="region" tabindex="0" aria-label="{{ __('local_procurement.mmt.table_regions.documents') }}">
            <x-ui.ag-grid
                id="localPoSatelliteDocumentsGrid"
                variant="detail"
                mode="local"
                drill-action="detail"
                :columns="$docGrid['columns']"
                :initial-rows="$docGrid['rows']"
                :local-total="$docGrid['total']"
                :local-truncated="$docGrid['truncated']"
                :aria-label="__('local_procurement.mmt.table_regions.documents')"
                :qbe-open="false"
            />
        </div>
    @endif
@endif

@if($activeTab === 'items')
    @if($orderedLines->isEmpty())
        <x-ui.empty-state icon="package" :title="__('purchasing.mmt.empty.items')" class="tw:py-6" />
    @else
        @php
            $itemsGrid = \App\Support\Grid\MmtSatelliteLocalGrids::poItems($po, $orderedLines, $regionalFormatter);
        @endphp
        <x-ui.ag-grid
            id="poSatelliteItemsGrid"
            variant="detail"
            mode="local"
            :columns="$itemsGrid['columns']"
            :initial-rows="$itemsGrid['rows']"
            :local-total="$itemsGrid['total']"
            :local-truncated="$itemsGrid['truncated']"
            :aria-label="__('purchasing.copy.material')"
            :qbe-open="false"
        />
    @endif
@elseif($activeTab === 'shipments')
    @if($shipments->isEmpty())
        <x-ui.empty-state icon="truck" :title="__('purchasing.mmt.empty.shipments')" class="tw:py-6" />
    @else
        @php
            $shipmentsGrid = \App\Support\Grid\MmtSatelliteLocalGrids::poShipments($shipments, $regionalFormatter, request());
        @endphp
        <x-ui.ag-grid
            id="poSatelliteShipmentsGrid"
            variant="detail"
            mode="local"
            drill-action="detail"
            :columns="$shipmentsGrid['columns']"
            :initial-rows="$shipmentsGrid['rows']"
            :local-total="$shipmentsGrid['total']"
            :local-truncated="$shipmentsGrid['truncated']"
            :aria-label="__('shipments.copy.shipment_no')"
            :qbe-open="false"
        />
    @endif
@else
    @if($claims->isEmpty())
        <x-ui.empty-state icon="alert-triangle" :title="__('purchasing.mmt.empty.claims')" class="tw:py-6" />
    @else
        @php
            $claimsGrid = \App\Support\Grid\MmtSatelliteLocalGrids::poClaims($claims, $regionalFormatter, request());
        @endphp
        <x-ui.ag-grid
            id="poSatelliteClaimsGrid"
            variant="detail"
            mode="local"
            drill-action="detail"
            :columns="$claimsGrid['columns']"
            :initial-rows="$claimsGrid['rows']"
            :local-total="$claimsGrid['total']"
            :local-truncated="$claimsGrid['truncated']"
            :aria-label="__('claims.copy.claim_id')"
            :qbe-open="false"
        />
    @endif
@endif

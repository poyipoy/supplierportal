<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Support\HashidCodec;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

trait ShowsShipmentLine
{
    protected function renderShipmentLine(
        Shipment $shipment,
        ShipmentItem $shipmentItem,
        Request $request,
        bool $isSupplier,
    ): View {
        Gate::authorize('view', $shipment);

        if ($isSupplier) {
            abort_unless((int) $shipment->supplier_id === (int) auth()->id(), 403);
        }

        abort_unless((int) $shipmentItem->shipment_id === (int) $shipment->id, 404);

        $shipment->loadMissing('supplier.supplier');
        $shipmentItem->load([
            'purchaseOrder',
            'quotationItem.prItem.purchaseRequisition',
            'award',
        ]);

        $prefix = $isSupplier ? 'supplier.shipments' : 'purchasing.shipments';
        $poRoute = $isSupplier ? 'supplier.purchase-orders.show' : 'purchasing.purchase-orders.show';

        $orderedIds = $shipment->items()->orderBy('id')->pluck('id')->all();
        $recordNav = PurchasingNavigation::siblingLineNavigation(
            $orderedIds,
            $shipmentItem->id,
            static fn (string|int $id): string => PortalPath::routePath(
                $prefix.'.lines.show',
                ['shipment' => $shipment, 'shipmentItem' => HashidCodec::encode((int) $id)],
                $request,
            ),
        );

        $po = $shipmentItem->purchaseOrder;
        $poUrl = $po && (! $isSupplier || (int) $po->supplier_id === (int) auth()->id())
            ? PortalPath::routePath($poRoute, $po, $request)
            : null;

        return view('shipments.line-show', [
            'shipment' => $shipment,
            'item' => $shipmentItem,
            'prItem' => $shipmentItem->quotationItem?->prItem,
            'pr' => $shipmentItem->quotationItem?->prItem?->purchaseRequisition,
            'po' => $po,
            'poUrl' => $poUrl,
            'shipmentUrl' => PortalPath::routePath($prefix.'.show', $shipment, $request),
            'recordNav' => $recordNav,
            'isSupplier' => $isSupplier,
        ]);
    }
}

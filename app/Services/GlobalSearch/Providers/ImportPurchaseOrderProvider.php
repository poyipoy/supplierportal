<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\User;
use App\Services\GlobalSearch\SearchProvider;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Import purchase orders. Quality control has no order page: an order waiting for inspection opens
 * its entry form, an inspected one its latest inspection.
 */
final class ImportPurchaseOrderProvider extends SearchProvider
{
    public function type(): string
    {
        return 'import_po';
    }

    protected function pages(User $user): ?array
    {
        return match ($user->role) {
            'purchasing' => ['list' => 'purchasing.purchase-orders.index', 'show' => 'purchasing.purchase-orders.show'],
            'qc' => ['list' => 'qc.inspections.index', 'show' => 'qc.inspections.show', 'create' => 'qc.inspections.create'],
            'supplier' => $user->isImportEligible()
                ? ['list' => 'supplier.purchase-orders.index', 'show' => 'supplier.purchase-orders.show']
                : null,
            default => null,
        };
    }

    protected function query(User $user): Builder
    {
        $query = PurchaseOrder::query();

        if ($user->role === 'qc') {
            return $query->with(['supplier.supplier', 'shipmentItems.shipment', 'qcInspections:id,po_id,shipment_id'])
                ->where(fn (Builder $visible) => $visible
                    ->where(fn (Builder $waiting) => $waiting->awaitingQcInspection())
                    ->orWhereHas('qcInspections'));
        }

        $query->select('purchase_orders.*')->withExists([
            'shipmentItems as has_shipment_items',
            'shipmentItems as has_active_shipments' => fn (Builder $item) => $item->whereHas(
                'shipment',
                fn (Builder $shipment) => $shipment->whereIn('status', [Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED]),
            ),
        ]);

        return $user->role === 'supplier'
            ? $query->where('purchase_orders.supplier_id', $user->id)
            : $query->with('supplier.supplier');
    }

    protected function matching(Builder $query, User $user, string $term): void
    {
        $this->matchNumber(
            $query,
            $term,
            ['purchase_orders.po_number'],
            $user->role === 'supplier' ? null : fn (Builder $match) => $this->orSupplierName($match, $term),
        );
    }

    protected function prepare(Collection $documents, User $user): void
    {
        if ($user->role !== 'qc') {
            return;
        }

        $waiting = PurchaseOrder::query()->awaitingQcInspection()->whereKey($documents->modelKeys())->pluck('id')->flip();
        $documents->each(fn (PurchaseOrder $order) => $order->setAttribute('awaits_inspection', $waiting->has($order->id)));
    }

    protected function item(Model $document, User $user, array $pages): array
    {
        /** @var PurchaseOrder $document */
        return [
            'number' => (string) $document->po_number,
            'name' => $user->role === 'supplier' ? null : $this->supplierName($document->supplier),
            'status' => $this->status(
                StatusHelper::poLabel($document->status, $document->is_overdue, $document->has_active_shipments),
                StatusHelper::poTone($document->status, $document->is_overdue, $document->has_active_shipments),
            ),
            'url' => $user->role === 'qc'
                ? $this->inspectionUrl($document, $pages)
                : $this->url($pages['show'], $document),
        ];
    }

    /**
     * The same link the QC waiting and history lists offer.
     *
     * @param  array<string, string>  $pages
     */
    private function inspectionUrl(PurchaseOrder $order, array $pages): string
    {
        if (! $order->getAttribute('awaits_inspection')) {
            return $this->url($pages['show'], $order->qcInspections->sortByDesc('id')->first());
        }

        $inspected = $order->qcInspections->pluck('shipment_id')->all();
        $shipment = $order->shipments()->first(
            fn (Shipment $shipment): bool => $shipment->status === Shipment::STATUS_ARRIVED && ! in_array($shipment->id, $inspected, true),
        );

        return $this->url($pages['create'], $shipment ? ['po_id' => $order, 'shipment_id' => $shipment] : $order);
    }
}

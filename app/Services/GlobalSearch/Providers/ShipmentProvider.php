<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\Shipment;
use App\Models\User;
use App\Services\GlobalSearch\SearchProvider;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ShipmentProvider extends SearchProvider
{
    public function type(): string
    {
        return 'shipment';
    }

    protected function pages(User $user): ?array
    {
        return match ($user->role) {
            'purchasing' => ['list' => 'purchasing.shipments.index', 'show' => 'purchasing.shipments.show'],
            'supplier' => $user->isImportEligible()
                ? ['list' => 'supplier.shipments.index', 'show' => 'supplier.shipments.show']
                : null,
            default => null,
        };
    }

    protected function query(User $user): Builder
    {
        return $user->role === 'supplier'
            ? Shipment::query()->where('shipments.supplier_id', $user->id)
            : Shipment::query()->with('supplier.supplier');
    }

    protected function matching(Builder $query, User $user, string $term): void
    {
        $this->matchNumber(
            $query,
            $term,
            ['shipments.shipment_number'],
            $user->role === 'supplier' ? null : fn (Builder $match) => $this->orSupplierName($match, $term),
        );
    }

    protected function item(Model $document, User $user, array $pages): array
    {
        /** @var Shipment $document */
        return [
            'number' => (string) $document->shipment_number,
            'name' => $user->role === 'supplier' ? null : $this->supplierName($document->supplier),
            'status' => $this->status(StatusHelper::shipmentLabel($document->status), StatusHelper::shipmentTone($document->status)),
            'url' => $this->url($pages['show'], $document),
        ];
    }
}

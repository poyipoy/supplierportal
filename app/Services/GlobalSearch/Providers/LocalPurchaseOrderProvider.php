<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\LocalPurchaseOrder;
use App\Models\User;
use App\Services\GlobalSearch\SearchProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class LocalPurchaseOrderProvider extends SearchProvider
{
    public function type(): string
    {
        return 'local_po';
    }

    protected function pages(User $user): ?array
    {
        return match ($user->role) {
            'purchasing' => ['list' => 'purchasing.local-procurement.index', 'show' => 'purchasing.local-procurement.show'],
            'finance' => ['list' => 'finance.local-procurement.index', 'show' => 'finance.local-procurement.show'],
            'supplier' => $user->isLocalEligible()
                ? ['list' => 'local-supplier.purchase-orders.index', 'show' => 'local-supplier.purchase-orders.show']
                : null,
            default => null,
        };
    }

    protected function query(User $user): Builder
    {
        return $user->role === 'supplier'
            ? LocalPurchaseOrder::query()->where('local_purchase_orders.supplier_id', $user->id)
            : LocalPurchaseOrder::query()->with('supplier.supplier');
    }

    protected function matching(Builder $query, User $user, string $term): void
    {
        $this->matchNumber(
            $query,
            $term,
            ['local_purchase_orders.po_number'],
            $user->role === 'supplier' ? null : fn (Builder $match) => $this->orSupplierName($match, $term),
        );
    }

    protected function item(Model $document, User $user, array $pages): array
    {
        /** @var LocalPurchaseOrder $document */
        return [
            'number' => (string) $document->po_number,
            'name' => $user->role === 'supplier' ? null : $this->supplierName($document->supplier),
            'status' => $this->financeStatus($document->status),
            'url' => $this->url($pages['show'], $document),
        ];
    }
}

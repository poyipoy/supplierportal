<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\MaterialClaim;
use App\Models\User;
use App\Services\GlobalSearch\SearchProvider;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;

/**
 * Material claims, found by order number (their page title) or by claim number. A claim number is
 * derived from the record hash, so it is only computed for a term with the start of one, such as "CLM-AB".
 */
final class MaterialClaimProvider extends SearchProvider
{
    public function type(): string
    {
        return 'material_claim';
    }

    protected function pages(User $user): ?array
    {
        return match ($user->role) {
            'purchasing' => ['list' => 'purchasing.claims.index', 'show' => 'purchasing.claims.show'],
            'supplier' => $user->isImportEligible()
                ? ['list' => 'supplier.claims.index', 'show' => 'supplier.claims.show']
                : null,
            default => null,
        };
    }

    protected function query(User $user): Builder
    {
        $query = MaterialClaim::query()
            ->join('purchase_orders', fn (JoinClause $join) => $join
                ->on('purchase_orders.id', '=', 'material_claims.po_id')
                ->whereNull('purchase_orders.deleted_at'))
            ->select('material_claims.*', 'purchase_orders.po_number as order_number');

        return $user->role === 'supplier'
            ? $query->where('material_claims.supplier_id', $user->id)
            : $query->with('supplier.supplier');
    }

    protected function matching(Builder $query, User $user, string $term): void
    {
        $supplierId = $user->role === 'supplier' ? (int) $user->id : null;

        $this->matchNumber($query, $term, ['purchase_orders.po_number'], function (Builder $match) use ($term, $supplierId): void {
            if ($supplierId === null) {
                $this->orSupplierName($match, $term);
            }
            if (preg_match('/^CLM-[A-Z0-9]{2}/i', $term) === 1) {
                $match->orWhereIn('material_claims.id', GridEloquentFilters::matchClaimNumberIds($term, GridFilterCriterion::OP_CONTAINS, $supplierId));
            }
        });
    }

    protected function item(Model $document, User $user, array $pages): array
    {
        /** @var MaterialClaim $document */
        $supplier = $user->role === 'supplier' ? null : $this->supplierName($document->supplier);

        return [
            'number' => (string) $document->claim_number,
            'name' => implode(' · ', array_filter([$document->getAttribute('order_number'), $supplier])),
            'status' => $this->status(StatusHelper::claimLabel($document->status), StatusHelper::claimTone($document->status)),
            'url' => $this->url($pages['show'], $document),
        ];
    }
}

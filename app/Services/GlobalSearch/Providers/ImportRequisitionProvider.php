<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\GlobalSearch\SearchProvider;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/** Purchase requests, by number only: nothing about offers is searched or returned. */
final class ImportRequisitionProvider extends SearchProvider
{
    public function type(): string
    {
        return 'import_pr';
    }

    protected function pages(User $user): ?array
    {
        return match ($user->role) {
            'purchasing' => ['list' => 'purchasing.requisitions.index', 'show' => 'purchasing.requisitions.show'],
            // Admin has a detail page (opened from notifications) and no list.
            'admin' => ['show' => 'admin.requisitions.show'],
            'supplier' => $user->isImportEligible()
                ? ['list' => 'supplier.requests.index', 'show' => 'supplier.requests.show']
                : null,
            default => null,
        };
    }

    protected function query(User $user): Builder
    {
        $query = PurchaseRequisition::query()->with('period:id,name');

        if ($user->role === 'supplier') {
            $query->accessibleBySupplier((int) $user->id)
                ->with(['quotations' => fn (Relation $own) => $own->where('supplier_id', $user->id)])
                ->withExists([
                    'cancelledInvitedSuppliers as is_cancelled_invitation' => fn (Builder $supplier) => $supplier->where('users.id', $user->id),
                ]);
        }

        return $query;
    }

    protected function matching(Builder $query, User $user, string $term): void
    {
        $this->matchNumber($query, $term, ['purchase_requisitions.pr_number']);
    }

    protected function item(Model $document, User $user, array $pages): array
    {
        /** @var PurchaseRequisition $document */
        return [
            'number' => (string) $document->pr_number,
            'name' => $document->period?->name,
            'status' => $user->role === 'supplier'
                ? $this->ownState($document)
                : $this->status(StatusHelper::prLabel($document->status), StatusHelper::prTone($document->status)),
            'url' => $this->url($pages['show'], $document),
        ];
    }

    /**
     * What the supplier's own request list shows: the state of their quotation, not of the request.
     *
     * @return array{label: string, tone: string}
     */
    private function ownState(PurchaseRequisition $pr): array
    {
        $quotation = $pr->quotations->first();

        return match (true) {
            (bool) $pr->getAttribute('is_cancelled_invitation') => $this->status(__('status.pr.cancelled'), 'error'),
            $quotation !== null => $this->status(StatusHelper::quotationLabel($quotation->status), StatusHelper::quotationTone($quotation->status)),
            default => $this->status(__('supplier_requests.not_responded'), 'error'),
        };
    }
}

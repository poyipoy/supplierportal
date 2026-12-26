<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\LocalInvoice;
use App\Models\User;
use App\Services\GlobalSearch\SearchProvider;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class LocalInvoiceProvider extends SearchProvider
{
    public function type(): string
    {
        return 'local_invoice';
    }

    protected function pages(User $user): ?array
    {
        return match ($user->role) {
            // Purchasing has no invoice list: its invoice page belongs to the Local Vendors menu.
            'purchasing' => ['list' => 'purchasing.local-vendors.index', 'show' => 'purchasing.local-invoices.show'],
            'finance' => ['list' => 'finance.invoices.index', 'show' => 'finance.invoices.show'],
            // The accounting sidebar shows invoices only with the Finance invoice permission.
            'accounting' => app(MenuAccessService::class)->canAccessSlug($user, 'finance.invoices')
                ? ['list' => 'accounting.invoices.index', 'show' => 'accounting.invoices.show']
                : null,
            'supplier' => $user->isLocalEligible()
                ? ['list' => 'local-supplier.invoices.index', 'show' => 'local-supplier.invoices.show']
                : null,
            default => null,
        };
    }

    protected function query(User $user): Builder
    {
        return $user->role === 'supplier'
            ? LocalInvoice::query()->where('local_invoices.supplier_id', $user->id)
            : LocalInvoice::query()->with('supplier.supplier');
    }

    protected function matching(Builder $query, User $user, string $term): void
    {
        $this->matchNumber(
            $query,
            $term,
            ['local_invoices.invoice_number', 'local_invoices.submission_number'],
            $user->role === 'supplier' ? null : fn (Builder $match) => $this->orSupplierName($match, $term),
        );
    }

    protected function item(Model $document, User $user, array $pages): array
    {
        /** @var LocalInvoice $document */
        return [
            'number' => (string) $document->invoice_number,
            'name' => implode(' · ', array_filter([
                $document->submission_number,
                $user->role === 'supplier' ? null : $this->supplierName($document->supplier),
            ])) ?: null,
            'status' => $this->status(
                StatusHelper::localInvoiceLabel($document->status),
                StatusHelper::localInvoiceTone($document->status),
            ),
            'url' => $this->url($pages['show'], $document),
        ];
    }
}

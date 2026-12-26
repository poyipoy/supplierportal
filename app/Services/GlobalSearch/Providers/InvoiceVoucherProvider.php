<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\LocalInvoiceVoucher;
use App\Models\User;
use App\Services\GlobalSearch\SearchProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Supplier invoice vouchers. Only Finance has their page, gated by the menu of their batch. */
final class InvoiceVoucherProvider extends SearchProvider
{
    use AllowedPaymentBatches;

    public function type(): string
    {
        return 'invoice_voucher';
    }

    protected function pages(User $user): ?array
    {
        return $user->role === 'finance' && $this->allowedBatches($user) !== []
            ? ['show' => 'finance.vouchers.show']
            : null;
    }

    protected function query(User $user): Builder
    {
        $allowed = $this->allowedBatches($user);

        return LocalInvoiceVoucher::query()
            ->whereHas('batch', fn (Builder $batch) => $this->onlyAllowedBatches($batch, $allowed));
    }

    protected function matching(Builder $query, User $user, string $term): void
    {
        $this->matchNumber(
            $query,
            $term,
            ['local_invoice_vouchers.voucher_number'],
            fn (Builder $match) => $this->orContains($match, 'local_invoice_vouchers.supplier_name_snapshot', $term),
        );
    }

    protected function item(Model $document, User $user, array $pages): array
    {
        /** @var LocalInvoiceVoucher $document */
        return [
            'number' => (string) $document->voucher_number,
            'name' => $document->supplier_name_snapshot,
            'status' => $this->financeStatus((string) $document->status),
            'url' => $this->url($pages['show'], $document),
        ];
    }
}

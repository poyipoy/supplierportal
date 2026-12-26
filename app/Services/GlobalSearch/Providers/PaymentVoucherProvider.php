<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\GlobalSearch\SearchProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Payment and claim vouchers, restricted as PaymentVoucherPolicy::view restricts their page. */
final class PaymentVoucherProvider extends SearchProvider
{
    public function type(): string
    {
        return 'payment_voucher';
    }

    protected function pages(User $user): ?array
    {
        return match ($user->role) {
            'finance', 'purchasing', 'ga' => [
                'list' => $user->role.'.payment-vouchers.index',
                'show' => $user->role.'.payment-vouchers.show',
            ],
            default => null,
        };
    }

    protected function query(User $user): Builder
    {
        $query = PaymentVoucher::query();

        if ($user->role === 'finance') {
            return $query;
        }

        return $query->where(function (Builder $allowed) use ($user): void {
            $allowed->where('payment_vouchers.created_by', $user->id)
                ->orWhere(
                    'payment_vouchers.source_department',
                    $user->role === 'ga' ? PaymentVoucher::DEPT_GA : PaymentVoucher::DEPT_PURCHASING,
                );

            if ($user->role === 'ga') {
                $allowed->orWhereNotNull('payment_vouchers.ga_claim_id');
            }
        });
    }

    protected function matching(Builder $query, User $user, string $term): void
    {
        $this->matchNumber(
            $query,
            $term,
            ['payment_vouchers.voucher_number'],
            fn (Builder $match) => $this->orContains($match, 'payment_vouchers.payee_name_snapshot', $term),
        );
    }

    protected function item(Model $document, User $user, array $pages): array
    {
        /** @var PaymentVoucher $document */
        return [
            'number' => (string) $document->voucher_number,
            'name' => $document->payee_name_snapshot,
            'status' => $this->financeStatus((string) $document->status),
            'url' => $this->url($pages['show'], $document),
        ];
    }
}

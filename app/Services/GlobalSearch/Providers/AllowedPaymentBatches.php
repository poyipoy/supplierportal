<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\PaymentBatch;
use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use Illuminate\Database\Eloquent\Builder;

/**
 * The DRP menu rule (MenuAccessService::canAccessPaymentBatch) as a query condition: it is asked
 * for every type and status, so the rule itself is not repeated here.
 */
trait AllowedPaymentBatches
{
    /** @return array<string, list<string>> batch type => statuses the user may open */
    private function allowedBatches(User $user): array
    {
        $menus = app(MenuAccessService::class);
        $allowed = [];

        foreach ([PaymentBatch::TYPE_SUPPLIER, PaymentBatch::TYPE_GA] as $type) {
            foreach ([
                PaymentBatch::STATUS_DRAFT,
                PaymentBatch::STATUS_FINALIZED,
                PaymentBatch::STATUS_PARTIALLY_PAID,
                PaymentBatch::STATUS_PAID,
                PaymentBatch::STATUS_CANCELLED,
            ] as $status) {
                $batch = new PaymentBatch(['batch_type' => $type, 'status' => $status]);

                if ($menus->canAccessPaymentBatch($user, $batch, $user->role, allowPaidView: true)) {
                    $allowed[$type][] = $status;
                }
            }
        }

        return $allowed;
    }

    /** @param array<string, list<string>> $allowed */
    private function onlyAllowedBatches(Builder $query, array $allowed): void
    {
        $query->where(function (Builder $any) use ($allowed): void {
            $any->whereRaw('1 = 0');

            foreach ($allowed as $type => $statuses) {
                $any->orWhere(fn (Builder $one) => $one
                    ->where('payment_batches.batch_type', $type)
                    ->whereIn('payment_batches.status', $statuses));
            }
        });
    }
}

<?php

namespace App\Services\Payment;

use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use App\Models\SupplierBankAccount;
use App\Models\User;
use App\Services\Ga\GaVerificationService;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class PaymentTransferGuard
{
    public const ELIGIBLE_BATCH_TYPES = [
        PaymentBatch::TYPE_SUPPLIER,
        PaymentBatch::TYPE_GA,
    ];

    public const ELIGIBLE_STATUSES = [
        PaymentBatch::STATUS_FINALIZED,
        PaymentBatch::STATUS_PARTIALLY_PAID,
        PaymentBatch::STATUS_PAID,
    ];

    public function lockedBatches(array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $batches = PaymentBatch::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        if (count($ids) !== $batches->count()) {
            throw ValidationException::withMessages(['batch_ids' => __('finance_controls.transfer_status')]);
        }
        foreach ($batches as $batch) {
            $groups = $batch->groups()->orderBy('id')->lockForUpdate()->get();
            foreach ($groups as $group) {
                $group->setRelation('items', $group->items()->where('status', PaymentItem::STATUS_ACTIVE)->orderBy('id')->lockForUpdate()->get());
            }
            $batch->setRelation('groups', $groups);
        }
        $this->assertEligible($batches);

        return $batches->sortBy([['created_at', 'asc'], ['id', 'asc']])->values();
    }

    public function assertEligible(Collection $batches): void
    {
        $items = new EloquentCollection($batches->flatMap(fn ($batch) => $batch->groups->flatMap(fn ($group) => $group->items))->all());
        $items->loadMissing([
            'payable' => static function (MorphTo $morphTo): void {
                $morphTo->morphWith([
                    GaClaim::class => ['employee', 'bankAccount', 'paymentVoucher'],
                ]);
            },
        ]);

        $gaVerification = app(GaVerificationService::class);

        foreach ($batches as $batch) {
            if (
                ! in_array($batch->batch_type, self::ELIGIBLE_BATCH_TYPES, true)
                || ! in_array($batch->status, self::ELIGIBLE_STATUSES, true)
            ) {
                throw ValidationException::withMessages(['batch_ids' => __('finance_controls.transfer_status')]);
            }

            $expectedPayableType = $batch->batch_type === PaymentBatch::TYPE_SUPPLIER
                ? LocalInvoice::class
                : GaClaim::class;

            $available = false;
            foreach ($batch->groups as $group) {
                if ($group->status === PaymentGroup::STATUS_CANCELLED) {
                    continue;
                }
                $active = $group->items->where('status', PaymentItem::STATUS_ACTIVE);
                if ($active->isEmpty()) {
                    continue;
                }
                foreach ($active as $item) {
                    if (
                        $item->payable_type !== $expectedPayableType
                        || ! $item->payable
                        || (! $item->payable->isReadyToPay() && ! $item->payable->isPaid())
                    ) {
                        throw ValidationException::withMessages(['batch_ids' => __('finance_controls.transfer_partial')]);
                    }

                    if ($item->payable instanceof GaClaim && $item->payable->isReadyToPay()) {
                        $employee = $item->payable->employee;
                        if (! $employee) {
                            throw ValidationException::withMessages(['batch_ids' => __('finance_controls.bank_snapshot')]);
                        }
                        $gaVerification->assertBankSnapshot($item->payable, $employee, $item->payable->bankAccount);
                    } elseif ($item->payable instanceof LocalInvoice && $item->payable->isReadyToPay()) {
                        $activeBank = SupplierBankAccount::findActiveVerifiedForSupplier((int) $item->payable->supplier_id, true);
                        if (! SupplierBankAccount::matchesPaymentGroupSnapshot($activeBank, $group)) {
                            throw ValidationException::withMessages(['batch_ids' => __('finance_controls.bank_snapshot')]);
                        }
                    }
                }
                $available = true;
            }
            if (! $available) {
                throw ValidationException::withMessages(['batch_ids' => __('finance_controls.transfer_empty')]);
            }
        }
    }

    public function markExported(Collection $batches, User $actor): void
    {
        foreach ($batches as $batch) {
            if (! $batch->transfer_exported_at) {
                $batch->update(['transfer_exported_at' => now(), 'transfer_exported_by' => $actor->id]);
            }
            app(LocalFinanceAuditService::class)->record($batch, 'transfer_export_requested', $actor, metadata: ['group_ids' => $batch->groups->where('status', '!=', PaymentGroup::STATUS_CANCELLED)->filter(fn ($group) => $group->items->where('status', PaymentItem::STATUS_ACTIVE)->isNotEmpty())->pluck('id')->all()]);
        }
    }
}

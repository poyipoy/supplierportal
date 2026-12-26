<?php

namespace App\Services\Payment;

use App\Enums\PaymentBatchStatus;
use App\Enums\PaymentGroupStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use App\Models\SupplierBankAccount;
use App\Models\User;
use App\Services\Ga\GaVerificationService;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Services\LocalInvoice\MakerCheckerService;
use App\Support\BankTransferMapping;
use App\Support\BusinessTime;
use App\Support\FinanceConfigurationGuard;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentBatchService
{
    /**
     * Create a DRP batch for Supplier invoices.
     */
    public function createSupplierBatch(User $actor, array $invoiceIds, ?string $notes = null): PaymentBatch
    {
        $this->assertFinanceActor($actor, 'finance.batch_validation.supplier_role');

        if (empty($invoiceIds)) {
            throw new BusinessRuleArgumentException(__('finance.batch_validation.invoice_select'));
        }

        return DB::transaction(function () use ($actor, $invoiceIds, $notes) {
            $year = BusinessTime::now()->year;
            DB::table('local_invoice_sequences')->insertOrIgnore(['year' => $year, 'last_number' => 0]);
            $seq = DB::table('local_invoice_sequences')->where('year', $year)->lockForUpdate()->first();
            $num = $seq->last_number + 1;
            DB::table('local_invoice_sequences')->where('year', $year)->update(['last_number' => $num]);
            $batchNumber = 'DRP-'.$year.'-'.str_pad((string) $num, 5, '0', STR_PAD_LEFT);

            $batch = PaymentBatch::create([
                'batch_number' => $batchNumber,
                'batch_type' => PaymentBatch::TYPE_SUPPLIER,
                'status' => PaymentBatch::STATUS_DRAFT,
                'created_by' => $actor->id,
                'notes' => $notes,
            ]);

            // Lock and validate invoices
            $invoices = LocalInvoice::whereIn('id', $invoiceIds)->lockForUpdate()->get();

            if ($invoices->count() !== count($invoiceIds)) {
                throw new BusinessRuleArgumentException(__('finance.batch_validation.invoice_missing'));
            }

            // Check if any invoice is already in an active (non-cancelled, non-paid) payment item
            $alreadyBatched = PaymentItem::where('payable_type', LocalInvoice::class)
                ->whereIn('payable_id', $invoiceIds)
                ->where('status', PaymentItem::STATUS_ACTIVE)
                ->whereHas('group', fn ($g) => $g->where('status', PaymentGroup::STATUS_UNPAID)
                    ->whereHas('batch', fn ($q) => $q->whereIn('status', PaymentBatch::ACTIVE_STATUSES))
                )
                ->exists();

            if ($alreadyBatched) {
                throw new BusinessRuleException(__('finance.batch_validation.invoice_reserved'));
            }

            // Group by Supplier + Active Bank Account
            $grouped = [];
            foreach ($invoices as $invoice) {
                if (! $invoice->isReadyToPay()) {
                    throw new BusinessRuleException(__('finance.batch_validation.invoice_status', ['number' => $invoice->invoice_number, 'status' => $invoice->status]));
                }

                $supplierUser = $invoice->supplier;
                $activeBank = $supplierUser->activeSupplierBankAccount;

                if (! $activeBank) {
                    throw new BusinessRuleException(__('finance.batch_validation.supplier_bank', ['name' => $supplierUser->name]));
                }

                $groupKey = $supplierUser->id.'_'.$activeBank->id;

                if (! isset($grouped[$groupKey])) {
                    $grouped[$groupKey] = [
                        'payee_id' => $supplierUser->id,
                        'payee_name' => $supplierUser->supplier?->company_name ?: $supplierUser->name,
                        'bank_name' => $activeBank->bank_name,
                        'account_number' => $activeBank->account_number,
                        'account_holder_name' => $activeBank->account_holder_name,
                        'is_bca' => $activeBank->isBca(),
                        'invoices' => [],
                    ];
                }

                $grouped[$groupKey]['invoices'][] = $invoice;
            }

            $totalSubtotal = Money::ZERO;
            $totalFee = Money::ZERO;
            $totalNet = Money::ZERO;

            foreach ($grouped as $groupData) {
                $subtotal = Money::ZERO;
                $itemAmounts = [];
                foreach ($groupData['invoices'] as $inv) {
                    // Net payable calculated from verification if available, else invoice_amount + tax_amount
                    $verification = $inv->currentVerification;
                    $amount = $verification
                        ? $verification->netPayableExact($inv->invoice_amount)
                        : Money::add($inv->invoice_amount, $inv->tax_amount);
                    $itemAmounts[$inv->id] = $amount;
                    $subtotal = Money::add($subtotal, $amount);
                }

                $fee = $this->defaultSupplierFee((string) $groupData['bank_name'], $subtotal);
                $net = Money::atLeastZero(Money::subtract($subtotal, $fee));

                $group = $batch->groups()->create([
                    'payee_type' => 'supplier',
                    'payee_id' => $groupData['payee_id'],
                    'payee_name' => $groupData['payee_name'],
                    'bank_name' => $groupData['bank_name'],
                    'account_number' => $groupData['account_number'],
                    'account_holder_name' => $groupData['account_holder_name'],
                    'subtotal_amount' => $subtotal,
                    'bank_fee' => $fee,
                    'net_payment_amount' => $net,
                    'status' => PaymentGroup::STATUS_UNPAID,
                ]);

                foreach ($groupData['invoices'] as $inv) {
                    // Reuse the amount the subtotal was built from. Recomputing
                    // it here is how a group total could drift from its items.
                    $group->items()->create([
                        'payable_type' => LocalInvoice::class,
                        'payable_id' => $inv->id,
                        'amount' => $itemAmounts[$inv->id],
                        'status' => PaymentItem::STATUS_ACTIVE,
                    ]);
                }

                $totalSubtotal = Money::add($totalSubtotal, $subtotal);
                $totalFee = Money::add($totalFee, $fee);
                $totalNet = Money::add($totalNet, $net);
            }

            $batch->update([
                'total_subtotal' => $totalSubtotal,
                'total_bank_fee' => $totalFee,
                'total_net_amount' => $totalNet,
            ]);

            return $batch->fresh(['groups.items']);
        });
    }

    /**
     * Create a DRP batch for GA claims.
     */
    public function createGaBatch(User $actor, array $claimIds, ?string $notes = null): PaymentBatch
    {
        $this->assertFinanceActor($actor, 'finance.batch_validation.ga_role');

        if (empty($claimIds)) {
            throw new BusinessRuleArgumentException(__('finance.batch_validation.claim_select'));
        }

        return DB::transaction(function () use ($actor, $claimIds, $notes) {
            $employeeIds = GaClaim::whereIn('id', $claimIds)->pluck('employee_id')->unique()->sort()->values()->all();
            $employees = Employee::whereIn('id', $employeeIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lockedBankAccounts = EmployeeBankAccount::whereIn('employee_id', $employeeIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $bankAccountsById = $lockedBankAccounts->keyBy('id');
            $primaryBankAccountsByEmployee = $lockedBankAccounts
                ->where('is_primary', true)
                ->keyBy('employee_id');
            $year = BusinessTime::now()->year;
            DB::table('local_invoice_sequences')->insertOrIgnore(['year' => $year, 'last_number' => 0]);
            $seq = DB::table('local_invoice_sequences')->where('year', $year)->lockForUpdate()->first();
            $num = $seq->last_number + 1;
            DB::table('local_invoice_sequences')->where('year', $year)->update(['last_number' => $num]);
            $batchNumber = 'DRP-CLM-'.$year.'-'.str_pad((string) $num, 5, '0', STR_PAD_LEFT);

            $batch = PaymentBatch::create([
                'batch_number' => $batchNumber,
                'batch_type' => PaymentBatch::TYPE_GA,
                'status' => PaymentBatch::STATUS_DRAFT,
                'created_by' => $actor->id,
                'notes' => $notes,
            ]);

            $claims = GaClaim::whereIn('id', $claimIds)->with('paymentVoucher')->lockForUpdate()->get();

            if ($claims->count() !== count($claimIds)) {
                throw new BusinessRuleArgumentException(__('finance.batch_validation.claim_missing'));
            }

            $alreadyBatched = PaymentItem::where('payable_type', GaClaim::class)
                ->whereIn('payable_id', $claimIds)
                ->where('status', PaymentItem::STATUS_ACTIVE)
                ->whereHas('group', fn ($g) => $g->where('status', PaymentGroup::STATUS_UNPAID)
                    ->whereHas('batch', fn ($q) => $q->whereIn('status', PaymentBatch::ACTIVE_STATUSES))
                )
                ->exists();

            if ($alreadyBatched) {
                throw new BusinessRuleException(__('finance.batch_validation.claim_reserved'));
            }

            // Group by Employee + Bank details
            $grouped = [];
            foreach ($claims as $claim) {
                if ($claim->status !== GaClaim::STATUS_READY_TO_PAY) {
                    throw new BusinessRuleException(__('finance.batch_validation.claim_status', ['number' => $claim->claim_number, 'status' => $claim->status]));
                }
                if ($claim->paymentVoucher !== null && ! $claim->paymentVoucher->isFinal()) {
                    throw new BusinessRuleException(__('finance.batch_validation.claim_status', ['number' => $claim->claim_number, 'status' => $claim->status]));
                }

                $employee = $employees->get($claim->employee_id);
                $bankAccount = $claim->employee_bank_account_id !== null
                    ? $bankAccountsById->get($claim->employee_bank_account_id)
                    : $primaryBankAccountsByEmployee->get($claim->employee_id);

                $sourceDetails = $bankAccount ? $bankAccount->bankDetails() : ($employee ? $employee->bankDetails() : []);
                $mirrorBlank = $bankAccount && $bankAccount->is_primary && $employee && in_array('', $employee->bankDetails(), true);
                if (! $employee || ($bankAccount !== null && $bankAccount->employee_id !== $employee->id) || empty($sourceDetails) || in_array('', $sourceDetails, true) || $mirrorBlank) {
                    throw new BusinessRuleException(__('finance.batch_validation.employee_bank', ['number' => $claim->claim_number]));
                }
                $snapshot = app(GaVerificationService::class)->assertBankSnapshot($claim, $employee, $bankAccount);
                app(FinanceConfigurationGuard::class)->amount($claim->amount, 'ga_claim_max_amount', 'amount', '0.01');
                $groupKey = $employee->id.'_'.($claim->employee_bank_account_id ?? $claim->approved_bank_hash);

                if (! isset($grouped[$groupKey])) {
                    $grouped[$groupKey] = [
                        'payee_id' => $employee->id,
                        'payee_name' => $employee->name,
                        'bank_name' => $snapshot['bank_name'],
                        'account_number' => $snapshot['account_number'],
                        'account_holder_name' => $snapshot['account_holder_name'],
                        'claims' => [],
                    ];
                }

                $grouped[$groupKey]['claims'][] = $claim;
            }

            $totalSubtotal = Money::ZERO;
            $totalFee = Money::ZERO;
            $totalNet = Money::ZERO;

            foreach ($grouped as $groupData) {
                $subtotal = Money::sum(collect($groupData['claims'])->pluck('amount'));

                // Rule: Claim batch bank fee is ALWAYS Rp 0 for all banks
                $fee = Money::ZERO;
                $net = $subtotal;

                $vouchers = collect($groupData['claims'])
                    ->map(static fn (GaClaim $clm) => $clm->paymentVoucher)
                    ->filter()
                    ->unique('id')
                    ->values();
                $singleVoucher = $vouchers->count() === 1 ? $vouchers->first() : null;

                $group = $batch->groups()->create([
                    'payee_type' => 'employee',
                    'payee_id' => $groupData['payee_id'],
                    'payee_name' => $groupData['payee_name'],
                    'bank_name' => $groupData['bank_name'],
                    'account_number' => $groupData['account_number'],
                    'account_holder_name' => $groupData['account_holder_name'],
                    'subtotal_amount' => $subtotal,
                    'bank_fee' => $fee,
                    'net_payment_amount' => $net,
                    'voucher_number' => $singleVoucher?->voucher_number,
                    'voucher_date' => $singleVoucher?->voucher_date?->toDateString(),
                    'status' => PaymentGroup::STATUS_UNPAID,
                ]);

                foreach ($groupData['claims'] as $clm) {
                    $group->items()->create([
                        'payable_type' => GaClaim::class,
                        'payable_id' => $clm->id,
                        'amount' => Money::normalize($clm->amount),
                        'status' => PaymentItem::STATUS_ACTIVE,
                    ]);
                }

                $totalSubtotal = Money::add($totalSubtotal, $subtotal);
                $totalFee = Money::add($totalFee, $fee);
                $totalNet = Money::add($totalNet, $net);
            }

            $batch->update([
                'total_subtotal' => $totalSubtotal,
                'total_bank_fee' => $totalFee,
                'total_net_amount' => $totalNet,
            ]);

            return $batch->fresh(['groups.items']);
        });
    }

    /**
     * Remove an item from a DRP batch while in DRAFT status.
     * The item returns to the Ready to Pay candidate pool.
     */
    public function removeItem(PaymentItem $item, User $actor, string $reason): void
    {
        $this->assertFinanceActor($actor, 'finance.batch_validation.finalize_role');

        if (trim($reason) === '') {
            throw new BusinessRuleArgumentException(__('finance.batch_validation.removal_reason'));
        }

        DB::transaction(function () use ($item, $actor, $reason) {
            /** @var PaymentItem $it */
            $it = PaymentItem::where('id', $item->id)->lockForUpdate()->firstOrFail();
            $group = $it->group()->lockForUpdate()->firstOrFail();
            $batch = $group->batch()->lockForUpdate()->firstOrFail();
            if ($batch->transfer_exported_at) {
                throw new BusinessRuleException(__('finance_controls.transfer_locked'));
            }

            if ($batch->status !== PaymentBatch::STATUS_DRAFT) {
                throw new BusinessRuleException(__('finance.batch_validation.removal_draft', ['status' => $batch->status]));
            }

            if ($it->status !== PaymentItem::STATUS_ACTIVE) {
                return;
            }

            $it->update([
                'status' => PaymentItem::STATUS_REMOVED,
                'removed_by' => $actor->id,
                'removed_at' => now(),
                'removal_reason' => trim($reason),
            ]);

            // Recalculate group
            $activeItems = $group->activeItems;
            $newSubtotal = Money::sum($activeItems->pluck('amount'));
            $newFee = $activeItems->isEmpty() ? Money::ZERO : Money::normalize($group->bank_fee);
            // A default (non-overridden) supplier fee follows the transfer type, which depends on the subtotal.
            if ($activeItems->isNotEmpty() && $group->payee_type === 'supplier' && blank($group->fee_override_reason)) {
                $newFee = $this->defaultSupplierFee((string) $group->bank_name, $newSubtotal);
            }
            $newNet = Money::atLeastZero(Money::subtract($newSubtotal, $newFee));

            $groupAttributes = [
                'subtotal_amount' => $newSubtotal,
                'bank_fee' => $newFee,
                'net_payment_amount' => $newNet,
            ];

            if ($activeItems->isEmpty() && $group->statusEnum() !== PaymentGroupStatus::CANCELLED) {
                app(PaymentGroupStateEngine::class)->transition(
                    model: $group,
                    target: PaymentGroupStatus::CANCELLED,
                    actor: $actor,
                    reason: trim($reason),
                    metadata: ['attributes' => $groupAttributes]
                );
            } else {
                $group->update($groupAttributes);
            }

            // Recalculate batch
            $allActiveGroups = $batch->groups()->where('status', '!=', PaymentGroup::STATUS_CANCELLED)->get();
            $totals = [
                'total_subtotal' => Money::sum($allActiveGroups->pluck('subtotal_amount')),
                'total_bank_fee' => Money::sum($allActiveGroups->pluck('bank_fee')),
                'total_net_amount' => Money::sum($allActiveGroups->pluck('net_payment_amount')),
            ];

            if ($allActiveGroups->isEmpty()) {
                app(PaymentBatchStateEngine::class)->transition(
                    model: $batch,
                    target: PaymentBatchStatus::CANCELLED,
                    actor: $actor,
                    reason: trim($reason),
                    metadata: ['attributes' => $totals]
                );
            } else {
                $batch->update($totals);
            }
        });
    }

    /**
     * Cancel an entire DRP batch while in DRAFT status.
     * All items return to the Ready to Pay candidate pool.
     */
    public function cancelBatch(PaymentBatch $batch, User $actor, string $reason): PaymentBatch
    {
        $this->assertFinanceActor($actor, 'finance.batch_validation.cancel_role');

        if (trim($reason) === '') {
            throw new BusinessRuleArgumentException(__('finance.batch_validation.cancel_reason'));
        }

        return DB::transaction(function () use ($batch, $actor, $reason) {
            /** @var PaymentBatch $b */
            $b = PaymentBatch::where('id', $batch->id)->lockForUpdate()->firstOrFail();
            if ($b->transfer_exported_at) {
                throw new BusinessRuleException(__('finance_controls.transfer_locked'));
            }

            if ($b->status !== PaymentBatch::STATUS_DRAFT) {
                throw new BusinessRuleException(__('finance.batch_validation.cancel_draft', ['status' => $b->status]));
            }

            // Lock and cancel all active items in all groups
            foreach ($b->groups as $group) {
                $group->items()->where('status', PaymentItem::STATUS_ACTIVE)->update([
                    'status' => PaymentItem::STATUS_REMOVED,
                    'removed_by' => $actor->id,
                    'removed_at' => now(),
                    'removal_reason' => trim($reason),
                ]);

                $groupAttributes = [
                    'subtotal_amount' => Money::ZERO,
                    'bank_fee' => Money::ZERO,
                    'net_payment_amount' => Money::ZERO,
                ];

                if ($group->statusEnum() !== PaymentGroupStatus::CANCELLED) {
                    app(PaymentGroupStateEngine::class)->transition(
                        model: $group,
                        target: PaymentGroupStatus::CANCELLED,
                        actor: $actor,
                        reason: trim($reason),
                        metadata: ['attributes' => $groupAttributes]
                    );
                } else {
                    $group->update($groupAttributes);
                }
            }

            $b = app(PaymentBatchStateEngine::class)->transition(
                model: $b,
                target: PaymentBatchStatus::CANCELLED,
                actor: $actor,
                reason: trim($reason),
                metadata: [
                    'attributes' => [
                        'total_subtotal' => Money::ZERO,
                        'total_bank_fee' => Money::ZERO,
                        'total_net_amount' => Money::ZERO,
                    ],
                ]
            );

            return $b->fresh(['groups.items']);
        });
    }

    /**
     * Default supplier bank fee by transfer type: BCA = 0, LLG = 2.500, RTGS (non-BCA above the
     * LLG limit) = finance.bank_transfer.rtgs_fee. Always validated against bank_fee_max_amount.
     */
    private function defaultSupplierFee(string $bankName, string $subtotal): string
    {
        $fee = match (BankTransferMapping::transferType($bankName, $subtotal)) {
            BankTransferMapping::TRANSFER_TYPE_BCA => Money::ZERO,
            BankTransferMapping::TRANSFER_TYPE_RTGS => Money::normalize(config('finance.bank_transfer.rtgs_fee', '25000.00')),
            default => Money::normalize(2500),
        };

        return app(FinanceConfigurationGuard::class)->amount($fee, 'bank_fee_max_amount', 'bank_fee');
    }

    /**
     * Override bank fee for a group while in DRAFT status.
     */
    public function overrideGroupFee(PaymentGroup $group, string|int|float $newFee, string $reason, User $actor): PaymentGroup
    {
        $this->assertFinanceActor($actor, 'finance.batch_validation.finalize_role');

        if (trim($reason) === '') {
            throw new BusinessRuleArgumentException(__('finance.batch_validation.fee_reason'));
        }

        return DB::transaction(function () use ($group, $newFee, $reason, $actor) {
            /** @var PaymentGroup $grp */
            $grp = PaymentGroup::where('id', $group->id)->lockForUpdate()->firstOrFail();
            $batch = $grp->batch()->lockForUpdate()->firstOrFail();
            if ($batch->transfer_exported_at) {
                throw new BusinessRuleException(__('finance_controls.transfer_locked'));
            }

            if ($batch->status !== PaymentBatch::STATUS_DRAFT) {
                throw new BusinessRuleException(__('finance.batch_validation.fee_draft'));
            }

            $fee = app(FinanceConfigurationGuard::class)->amount($newFee, 'bank_fee_max_amount', 'bank_fee');
            if ($grp->payee_type === 'employee' && Money::compare($fee, Money::ZERO) !== 0) {
                throw ValidationException::withMessages(['bank_fee' => __('finance_controls.ga_zero_fee')]);
            }
            $before = $grp->only(['bank_fee', 'net_payment_amount', 'fee_override_reason']);
            $net = Money::atLeastZero(Money::subtract($grp->subtotal_amount, $fee));

            $grp->update([
                'bank_fee' => $fee,
                'net_payment_amount' => $net,
                'fee_override_reason' => trim($reason).' (by '.$actor->name.')',
            ]);

            $allActiveGroups = $batch->groups()->where('status', '!=', PaymentGroup::STATUS_CANCELLED)->get();
            $batch->update([
                'total_bank_fee' => Money::sum($allActiveGroups->pluck('bank_fee')),
                'total_net_amount' => Money::sum($allActiveGroups->pluck('net_payment_amount')),
            ]);
            app(LocalFinanceAuditService::class)->record($grp, 'bank_fee_overridden', $actor, $before, $grp->only(array_keys($before)), ['reason' => trim($reason)]);

            return $grp->fresh();
        });
    }

    /**
     * Finalize a DRP batch. Locks membership, grouping, and fee snapshot.
     */
    public function finalizeBatch(PaymentBatch $batch, User $actor, ?string $overrideReason = null): PaymentBatch
    {
        $this->assertFinanceActor($actor, 'finance.batch_validation.finalize_role');

        return DB::transaction(function () use ($batch, $actor) {
            /** @var PaymentBatch $b */
            $b = PaymentBatch::where('id', $batch->id)->lockForUpdate()->firstOrFail();

            if ($b->status !== PaymentBatch::STATUS_DRAFT) {
                throw new BusinessRuleException(__('finance.batch_validation.finalize_draft', ['status' => $b->status]));
            }
            app(MakerCheckerService::class)->assertActorsRecorded('batch_finalize', $b, $actor, [$b->created_by], $b->actor_tracking_required);

            // P5-07 revalidation:
            // 1. Must have active items
            $activeItems = PaymentItem::whereHas('group', fn ($g) => $g->where('payment_batch_id', $b->id)->where('status', '!=', PaymentGroup::STATUS_CANCELLED))
                ->where('status', PaymentItem::STATUS_ACTIVE)
                ->lockForUpdate()->get();

            if ($activeItems->isEmpty()) {
                throw new BusinessRuleException(__('finance.batch_validation.finalize_empty'));
            }

            // 2. Each payable must still be in READY_TO_PAY status
            foreach ($activeItems as $item) {
                if ($item->payable_type === LocalInvoice::class) {
                    $inv = LocalInvoice::whereKey($item->payable_id)->lockForUpdate()->first();
                    if (! $inv || ! $inv->isReadyToPay()) {
                        throw new BusinessRuleException(__('finance.batch_validation.finalize_invoice', ['number' => $inv?->invoice_number ?? $item->payable_id]));
                    }
                    $lockedBank = SupplierBankAccount::findActiveVerifiedForSupplier((int) $inv->supplier_id, true);
                    if (! SupplierBankAccount::matchesPaymentGroupSnapshot($lockedBank, $item->group)) {
                        throw new BusinessRuleException(__('finance_controls.bank_snapshot'));
                    }
                } elseif ($item->payable_type === GaClaim::class) {
                    $employeeId = GaClaim::whereKey($item->payable_id)->value('employee_id');
                    $employee = Employee::whereKey($employeeId)->lockForUpdate()->first();
                    $clm = GaClaim::whereKey($item->payable_id)->lockForUpdate()->first();
                    if (! $clm || $clm->status !== GaClaim::STATUS_READY_TO_PAY) {
                        throw new BusinessRuleException(__('finance.batch_validation.finalize_claim', ['number' => $clm?->claim_number ?? $item->payable_id]));
                    }
                    if (! $employee) {
                        throw new BusinessRuleException(__('finance_controls.bank_snapshot'));
                    }
                    $lockedBank = $clm->employee_bank_account_id
                        ? EmployeeBankAccount::whereKey($clm->employee_bank_account_id)->where('employee_id', $employee->id)->lockForUpdate()->first()
                        : $employee->primaryBankAccount()->lockForUpdate()->first();
                    $snapshot = app(GaVerificationService::class)->assertBankSnapshot($clm, $employee, $lockedBank);
                    $group = $item->group;
                    foreach (Employee::BANK_FIELDS as $field) {
                        if ((string) $group->{$field} !== $snapshot[$field]) {
                            throw new BusinessRuleException(__('finance_controls.bank_snapshot'));
                        }
                    }
                }
            }

            $b = app(PaymentBatchStateEngine::class)->transition(
                model: $b,
                target: PaymentBatchStatus::FINALIZED,
                actor: $actor,
                metadata: [
                    'attributes' => [
                        'finalized_by' => $actor->id,
                        'finalized_at' => now(),
                    ],
                ]
            );

            return $b->fresh(['groups.items']);
        });
    }

    private function assertFinanceActor(User $actor, string $messageKey): void
    {
        if (! $actor->isAuthenticationEligible() || (! $actor->isFinance() && ! $actor->isAdmin())) {
            throw new BusinessRuleArgumentException(__($messageKey));
        }
    }
}

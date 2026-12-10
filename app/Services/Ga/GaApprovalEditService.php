<?php

namespace App\Services\Ga;

use App\Enums\GaAdvanceSettlementStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Services\Payment\PaymentVoucherService;
use App\Support\BusinessTime;
use App\Support\FinanceConfigurationGuard;
use App\Support\Ga\ClaimRules;
use App\Support\Money;
use App\Support\Pdf\FormDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Direct inline editing by GA during PENDING_GA approval on both:
 *  - Pending claims (Entertainment Sales, UPD Employee, UPD Sales, Business Travel)
 *  - Pending Entertainment advance settlements
 *
 * Sets `ga_edited_by` / `ga_edited_at` ONLY when at least one field genuinely changed,
 * keeps linked PENDING_APPROVAL vouchers synchronized, records before/after audit diffs,
 * and enforces Segregation of Duties under canonical row locks.
 */
class GaApprovalEditService
{
    public function __construct(
        private GaApprovalService $gaApproval,
        private GaAdvanceSettlementService $settlements,
    ) {}

    /**
     * Edit a PENDING_GA claim directly and optionally approve it in the same request.
     *
     * @param  array<string, mixed>  $data
     * @return array{claim: GaClaim, changed: bool, approved: bool}
     */
    public function updatePendingClaim(
        GaClaim $claim,
        User $actor,
        array $data,
        bool $approveAfter = false,
        ?string $approveNotes = null,
    ): array {
        if (! $this->gaApproval->isGaApprover($actor)) {
            throw new BusinessRuleArgumentException(__('ga.ga_approval.unauthorized'));
        }

        $claimType = (string) $claim->claim_type;
        $isEntertainment = $claimType === GaClaim::TYPE_ENTERTAINMENT_SALES;
        $isUpd = in_array($claimType, [GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES], true);

        $rules = [
            'claim_date' => [$isEntertainment || $isUpd ? 'nullable' : 'required', 'date_format:Y-m-d'],
            'company_branch' => ClaimRules::companyBranch(),
            'description' => ['nullable', 'string', 'max:1000'],
        ];

        if ($isEntertainment) {
            $data['entertainment_items'] = ClaimRules::normalizeEntertainmentItems($data);
            $rules += ClaimRules::entertainment();
        } elseif ($isUpd) {
            $data['upd_items'] = ClaimRules::normalizeUpdItems($data);
            $rules += ClaimRules::upd();
        } else {
            $rules['amount'] = ['required', ClaimRules::AMOUNT_REGEX];
        }

        Validator::make($data, $rules, ClaimRules::messages())->validate();

        $companyBranch = FormDocument::normalizeBranch(
            isset($data['company_branch']) && is_scalar($data['company_branch']) ? (string) $data['company_branch'] : $claim->company_branch
        );
        $description = filled($data['description'] ?? null) ? trim((string) $data['description']) : null;
        $claimDate = filled($data['claim_date'] ?? null)
            ? trim((string) $data['claim_date'])
            : ($claim->claim_date?->toDateString() ?? '');

        if ($isEntertainment) {
            $rawAmount = ClaimRules::sumEntertainmentAmounts((array) $data['entertainment_items']);
            $earliest = ClaimRules::earliestEntertainmentDate((array) $data['entertainment_items']);
            $existingEarliest = $claim->entertainmentDetails()->min('given_on');
            if ($earliest !== null && ! filled($data['claim_date'] ?? null) && ($claimDate === '' || $existingEarliest !== $earliest)) {
                $claimDate = $earliest;
            }
        } elseif ($isUpd) {
            $rawAmount = ClaimRules::sumUpdAmounts((array) $data['upd_items']);
            $earliest = ClaimRules::earliestUpdDate((array) $data['upd_items']);
            $existingEarliest = $claim->updItems()->min('item_date');
            if ($earliest !== null && ! filled($data['claim_date'] ?? null) && ($claimDate === '' || $existingEarliest !== $earliest)) {
                $claimDate = $earliest;
            }
        } else {
            $rawAmount = (string) ($data['amount'] ?? '');
        }

        $amount = app(FinanceConfigurationGuard::class)->amount($rawAmount, 'ga_claim_max_amount', 'amount', '0.01');
        $updPeriod = $isUpd ? trim((string) ($data['upd_period'] ?? '')) : null;
        $updNpk = $isUpd && filled($data['upd_npk'] ?? null) ? trim((string) $data['upd_npk']) : null;

        $changed = false;
        $editHistoryId = null;

        $updated = DB::transaction(function () use (
            $claim,
            $actor,
            $data,
            $isEntertainment,
            $isUpd,
            $companyBranch,
            $description,
            $claimDate,
            $amount,
            $updPeriod,
            $updNpk,
            &$changed,
            &$editHistoryId,
        ): GaClaim {
            // Canonical lock order: employees -> employee_bank_accounts -> ga_claims -> payment_vouchers.
            $claimant = Employee::query()->with('user')->whereKey($claim->employee_id)->lockForUpdate()->firstOrFail();
            if ($claim->employee_bank_account_id !== null) {
                EmployeeBankAccount::query()
                    ->whereKey($claim->employee_bank_account_id)
                    ->where('employee_id', $claimant->id)
                    ->lockForUpdate()
                    ->first();
            }

            /** @var GaClaim $locked */
            $locked = GaClaim::query()
                ->with(['entertainmentDetails.relations', 'updItems'])
                ->whereKey($claim->id)
                ->lockForUpdate()
                ->firstOrFail();
            $locked->setRelation('employee', $claimant);

            if (! $locked->isPendingGa()) {
                throw new BusinessRuleException(__('ga.ga_approval.invalid_status', ['status' => (string) $locked->status]));
            }
            $this->gaApproval->assertCanDecide($actor, $locked);

            $beforeSnapshot = $this->claimSnapshot($locked);
            $afterSnapshot = [
                'claim_date' => $claimDate,
                'company_branch' => $companyBranch,
                'amount' => $amount,
                'description' => $description,
                'upd_period' => $isUpd ? $updPeriod : $locked->upd_period,
                'upd_npk' => $isUpd ? $updNpk : $locked->upd_npk,
                'entertainment_items' => $isEntertainment ? $this->canonicalEntertainmentArray((array) $data['entertainment_items']) : [],
                'upd_items' => $isUpd ? $this->canonicalUpdArray((array) $data['upd_items']) : [],
            ];

            if ($beforeSnapshot === $afterSnapshot) {
                return $locked->fresh(['paymentVoucher', 'entertainmentDetails.relations', 'updItems']);
            }

            $changed = true;
            $now = BusinessTime::now();

            $updateAttributes = [
                'claim_date' => $claimDate,
                'company_branch' => $companyBranch,
                'amount' => $amount,
                'description' => $description,
                'ga_edited_by' => $actor->id,
                'ga_edited_at' => $now,
            ];
            if ($isUpd) {
                $updateAttributes['upd_period'] = $updPeriod;
                $updateAttributes['upd_npk'] = $updNpk;
            }
            $locked->update($updateAttributes);

            if ($isEntertainment) {
                app(GaEntertainmentDetailWriter::class)->replace($locked, (array) $data['entertainment_items'], $actor, $description);
            } elseif ($isUpd) {
                app(GaUpdItemWriter::class)->replace($locked, (array) $data['upd_items']);
            }

            /** @var PaymentVoucher|null $voucher */
            $voucher = PaymentVoucher::query()->where('ga_claim_id', $locked->id)->lockForUpdate()->first();
            if ($voucher instanceof PaymentVoucher && $voucher->isPendingApproval()) {
                $numbers = app(PaymentVoucherService::class);
                $voucherDesc = implode(' - ', array_filter([
                    GaClaim::claimTypeLabel((string) $locked->claim_type, 'en'),
                    filled($description) ? $description : null,
                ]));
                $voucher->update([
                    'company_branch' => $companyBranch,
                    'description' => $voucherDesc,
                    'dpp_amount' => $amount,
                    'net_amount' => $amount,
                    'terbilang_snapshot' => $numbers->terbilangFromDecimal($amount),
                ]);
            }

            $editHistory = $locked->statusHistories()->create([
                'from_status' => GaClaim::STATUS_PENDING_GA,
                'to_status' => GaClaim::STATUS_PENDING_GA,
                'actor_id' => $actor->id,
                'event' => 'ga_edited',
                'notes' => __('ga.history.ga_edited', ['actor' => $actor->name]),
                'created_at' => $now,
            ]);
            $editHistoryId = $editHistory->id;

            app(LocalFinanceAuditService::class)->record(
                $locked,
                'ga_claim_edited_by_ga',
                $actor,
                $beforeSnapshot,
                $afterSnapshot,
                ['voucher_number' => $voucher?->voucher_number]
            );

            return $locked->fresh(['paymentVoucher', 'entertainmentDetails.relations', 'updItems', 'gaEditor']);
        });

        if ($changed && $editHistoryId !== null) {
            app(GaClaimService::class)->notifyClaimantEvent(
                $updated,
                'ga_claim.ga_edited',
                'ga-claim:ga-edited:'.$editHistoryId,
                'ga.notifications.claim_ga_edited_title',
                'ga.notifications.claim_ga_edited_body',
                [
                    'number' => (string) $updated->claim_number,
                    'actor' => (string) $actor->name,
                ],
                'edit',
            );
        }

        $approved = false;
        if ($approveAfter) {
            $updated = $this->gaApproval->approve($updated, $actor, $approveNotes);
            $approved = true;
        }

        return [
            'claim' => $updated,
            'changed' => $changed,
            'approved' => $approved,
        ];
    }

    /**
     * Edit a PENDING_GA Entertainment advance settlement directly.
     * Supports save-only ('save'), save + approve ('save_and_approve'), and
     * save + return to user ('save_and_return', useful when outcome shifts to REFUND without proof).
     *
     * @param  array<string, mixed>  $data
     * @return array{settlement: GaAdvanceSettlement, changed: bool, outcome: string}
     */
    public function updatePendingSettlement(
        GaClaim $advance,
        User $actor,
        array $data,
        string $saveAction = 'save',
        ?string $notes = null,
    ): array {
        if (! $this->gaApproval->isGaApprover($actor)) {
            throw new BusinessRuleArgumentException(__('ga.ga_approval.unauthorized'));
        }

        if (! in_array($saveAction, ['save', 'save_and_approve', 'save_and_return'], true)) {
            $saveAction = 'save';
        }

        if ($saveAction === 'save_and_return' && trim((string) $notes) === '') {
            throw ValidationException::withMessages([
                'reason' => __('ga.ga_approval.reject_reason_required'),
            ]);
        }

        $data['entertainment_items'] = ClaimRules::normalizeEntertainmentItems($data);
        Validator::make($data, [
            ...ClaimRules::entertainment(),
            'remarks' => ['nullable', 'string', 'max:1000'],
            'shortfall_note' => ['nullable', 'string', 'max:1000'],
            'shortfall_bank_account_id' => ['nullable', 'integer'],
            'refund_transfer_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ], ClaimRules::messages())->validate();

        $computedRealization = ClaimRules::sumEntertainmentAmounts((array) $data['entertainment_items']);
        $realization = Money::normalize((string) ($computedRealization ?? '0'));
        $advanceAmount = Money::normalize((string) $advance->amount);
        $newOutcome = GaAdvanceSettlementService::outcomeFor($advanceAmount, $realization);
        $difference = Money::compare($realization, $advanceAmount) >= 0
            ? Money::subtract($realization, $advanceAmount)
            : Money::subtract($advanceAmount, $realization);

        if ($newOutcome === GaAdvanceSettlement::OUTCOME_SHORTFALL) {
            app(FinanceConfigurationGuard::class)->amount($difference, 'ga_claim_max_amount', 'realization_amount', '0.01');
        }

        $remarks = filled($data['remarks'] ?? null) ? trim((string) $data['remarks']) : null;
        $shortfallNote = $newOutcome === GaAdvanceSettlement::OUTCOME_SHORTFALL && filled($data['shortfall_note'] ?? null)
            ? trim((string) $data['shortfall_note'])
            : null;
        $refundDate = $newOutcome === GaAdvanceSettlement::OUTCOME_REFUND && filled($data['refund_transfer_date'] ?? null)
            ? trim((string) $data['refund_transfer_date'])
            : null;

        $changed = false;
        $editHistoryId = null;

        $settlement = DB::transaction(function () use (
            $advance,
            $actor,
            $data,
            $realization,
            $advanceAmount,
            $newOutcome,
            $difference,
            $remarks,
            $shortfallNote,
            $refundDate,
            $saveAction,
            &$changed,
            &$editHistoryId,
        ): GaAdvanceSettlement {
            $current = GaAdvanceSettlement::where('advance_claim_id', $advance->id)->firstOrFail();

            // Canonical lock order: employees -> employee_bank_accounts -> ga_claims (asc) -> ga_advance_settlements -> payment_vouchers.
            $employee = Employee::query()->with('user')->whereKey($advance->employee_id)->lockForUpdate()->firstOrFail();

            $bankAccountId = null;
            if ($newOutcome === GaAdvanceSettlement::OUTCOME_SHORTFALL) {
                $candidateBankId = $data['shortfall_bank_account_id'] ?? $current->shortfall_bank_account_id ?? $advance->employee_bank_account_id;
                $bank = $candidateBankId !== null && $candidateBankId !== ''
                    ? EmployeeBankAccount::whereKey((int) $candidateBankId)->where('employee_id', $employee->id)->where('is_active', true)->lockForUpdate()->first()
                    : null;
                if (! $bank instanceof EmployeeBankAccount) {
                    $bank = $employee->primaryActiveBankAccount(lock: true);
                }
                if (! $bank instanceof EmployeeBankAccount || ! $bank->hasCompleteBankDetails()) {
                    throw ValidationException::withMessages([
                        'shortfall_bank_account_id' => __('ga.validation.bank_account_invalid'),
                    ]);
                }
                $bankAccountId = $bank->id;
            }

            $claimIds = array_values(array_unique(array_filter([$advance->id, $current->shortfall_claim_id])));
            sort($claimIds, SORT_NUMERIC);
            GaClaim::query()->whereKey($claimIds)->orderBy('id')->lockForUpdate()->get();

            /** @var GaClaim $lockedAdvance */
            $lockedAdvance = GaClaim::query()->with('entertainmentDetails.relations')->whereKey($advance->id)->firstOrFail();
            /** @var GaAdvanceSettlement $lockedSettlement */
            $lockedSettlement = GaAdvanceSettlement::query()->whereKey($current->id)->lockForUpdate()->firstOrFail();
            $lockedAdvance->setRelation('employee', $employee);
            $lockedAdvance->setRelation('advanceSettlement', $lockedSettlement);

            if (! $lockedSettlement->isPendingGa()) {
                throw new BusinessRuleException(__('ga.ga_approval.invalid_status', ['status' => $lockedSettlement->statusEnum()->label()]));
            }
            $this->gaApproval->assertCanDecide($actor, $lockedAdvance);

            if ($saveAction === 'save_and_approve' && $newOutcome === GaAdvanceSettlement::OUTCOME_REFUND && $refundDate === null) {
                throw ValidationException::withMessages([
                    'save_action' => __('ga.ga_approval.edit.refund_date_missing_for_approve'),
                ]);
            }

            $beforeSnapshot = $this->settlementSnapshot($lockedAdvance, $lockedSettlement);
            $afterSnapshot = [
                'outcome' => $newOutcome,
                'realization_amount' => $realization,
                'difference_amount' => $difference,
                'refund_transfer_date' => $refundDate,
                'shortfall_bank_account_id' => $bankAccountId,
                'shortfall_note' => $shortfallNote,
                'remarks' => $remarks,
                'entertainment_items' => $this->canonicalEntertainmentArray((array) $data['entertainment_items']),
            ];

            if ($beforeSnapshot === $afterSnapshot) {
                return $lockedSettlement->fresh(['advanceClaim', 'shortfallClaim.paymentVoucher']);
            }

            $changed = true;
            $now = BusinessTime::now();
            $hadShortfallId = $lockedSettlement->shortfall_claim_id;

            $lockedSettlement->update([
                'outcome' => $newOutcome,
                'advance_amount' => $advanceAmount,
                'realization_amount' => $realization,
                'difference_amount' => $difference,
                'refund_transfer_date' => $refundDate,
                'shortfall_bank_account_id' => $bankAccountId,
                'shortfall_note' => $shortfallNote,
                'remarks' => $remarks,
                'ga_edited_by' => $actor->id,
                'ga_edited_at' => $now,
            ]);

            app(GaEntertainmentDetailWriter::class)->replace(
                $lockedAdvance,
                (array) $data['entertainment_items'],
                $actor,
                $remarks
            );

            // Synchronize early PENDING_APPROVAL shortfall claim/voucher with the edited outcome.
            if ($newOutcome === GaAdvanceSettlement::OUTCOME_SHORTFALL) {
                if ($hadShortfallId !== null) {
                    $this->settlements->syncPendingShortfallClaimLocked($lockedAdvance, $lockedSettlement, $employee, $actor);
                } else {
                    $createdShortfall = $this->settlements->createPendingShortfallClaimLocked($lockedAdvance, $lockedSettlement, $employee, $actor);
                    $createdShortfall->update(['ga_edited_by' => $actor->id, 'ga_edited_at' => $now]);
                }
            } elseif ($hadShortfallId !== null) {
                $this->settlements->cancelPendingShortfallClaimLocked(
                    $lockedSettlement,
                    $actor,
                    __('ga.ga_approval.edit.shortfall_voided_outcome_changed'),
                    'ga_settlement_shortfall_outcome_changed'
                );
                $lockedSettlement->update(['shortfall_claim_id' => null]);
            }

            $editHistory = $lockedSettlement->histories()->create([
                'from_status' => GaAdvanceSettlementStatus::PENDING_GA->value,
                'to_status' => GaAdvanceSettlementStatus::PENDING_GA->value,
                'event' => 'ga_edited',
                'actor_id' => $actor->id,
                'notes' => __('ga.history.ga_edited', ['actor' => $actor->name]),
                'snapshot' => $lockedSettlement->only(['outcome', 'advance_amount', 'realization_amount', 'difference_amount', 'refund_transfer_date', 'shortfall_claim_id', 'revision_number']),
                'created_at' => $now,
            ]);
            $editHistoryId = $editHistory->id;

            app(LocalFinanceAuditService::class)->record(
                $lockedSettlement,
                'ga_settlement_edited_by_ga',
                $actor,
                $beforeSnapshot,
                $afterSnapshot,
                ['advance_claim_id' => $lockedAdvance->id]
            );

            return $lockedSettlement->fresh(['advanceClaim', 'shortfallClaim.paymentVoucher', 'gaEditor']);
        });

        if ($changed && $editHistoryId !== null && $settlement->advanceClaim !== null) {
            app(GaClaimService::class)->notifyClaimantEvent(
                $settlement->advanceClaim,
                'ga_claim.settlement_ga_edited',
                'ga-settlement:ga-edited:'.$advance->id.':'.$editHistoryId,
                'ga.notifications.settlement_ga_edited_title',
                'ga.notifications.settlement_ga_edited_body',
                [
                    'number' => (string) $advance->claim_number,
                    'actor' => (string) $actor->name,
                ],
                'edit',
            );
        }

        if ($saveAction === 'save_and_approve') {
            $settlement = $this->settlements->gaDecide($actor, $advance, true, $notes);
        } elseif ($saveAction === 'save_and_return') {
            $settlement = $this->settlements->gaDecide($actor, $advance, false, (string) $notes);
        }

        return [
            'settlement' => $settlement,
            'changed' => $changed,
            'outcome' => (string) $settlement->outcome,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function claimSnapshot(GaClaim $claim): array
    {
        $isEntertainment = $claim->isEntertainmentSales();
        $isUpd = $claim->isUpd();

        return [
            'claim_date' => $claim->claim_date?->toDateString() ?? '',
            'company_branch' => $claim->resolvedCompanyBranch(),
            'amount' => Money::normalize((string) $claim->amount),
            'description' => filled($claim->description) ? trim((string) $claim->description) : null,
            'upd_period' => $claim->upd_period,
            'upd_npk' => filled($claim->upd_npk) ? trim((string) $claim->upd_npk) : null,
            'entertainment_items' => $isEntertainment
                ? $this->canonicalEntertainmentFromModels($claim)
                : [],
            'upd_items' => $isUpd
                ? $this->canonicalUpdFromModels($claim)
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function settlementSnapshot(GaClaim $advance, GaAdvanceSettlement $settlement): array
    {
        return [
            'outcome' => (string) $settlement->outcome,
            'realization_amount' => Money::normalize((string) $settlement->realization_amount),
            'difference_amount' => Money::normalize((string) $settlement->difference_amount),
            'refund_transfer_date' => $settlement->refund_transfer_date?->toDateString(),
            'shortfall_bank_account_id' => $settlement->shortfall_bank_account_id !== null ? (int) $settlement->shortfall_bank_account_id : null,
            'shortfall_note' => filled($settlement->shortfall_note) ? trim((string) $settlement->shortfall_note) : null,
            'remarks' => filled($settlement->remarks) ? trim((string) $settlement->remarks) : null,
            'entertainment_items' => $this->canonicalEntertainmentFromModels($advance),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function canonicalEntertainmentArray(array $items): array
    {
        $other = (string) config('ga_claims.entertainment_other_type', 'other');

        return array_values(array_map(static function (array $item) use ($other): array {
            $type = trim((string) ($item['type'] ?? ''));

            return [
                'given_on' => trim((string) ($item['given_on'] ?? '')),
                'type' => $type,
                'type_note' => $type === $other ? trim((string) ($item['type_note'] ?? '')) : '',
                'venue_name' => trim((string) ($item['venue_name'] ?? '')),
                'venue_address' => trim((string) ($item['venue_address'] ?? '')),
                'amount' => Money::normalize((string) ($item['amount'] ?? '0')),
                'total_person' => (int) ($item['total_person'] ?? 1),
                'relations' => ClaimRules::relationRows($item['relations'] ?? []),
            ];
        }, $items));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function canonicalEntertainmentFromModels(GaClaim $claim): array
    {
        $other = (string) config('ga_claims.entertainment_other_type', 'other');

        return $claim->entertainmentDetails->map(static function ($detail) use ($other): array {
            $type = trim((string) ($detail->entertainment_type ?? ''));

            return [
                'given_on' => $detail->given_on?->toDateString() ?? '',
                'type' => $type,
                'type_note' => $type === $other ? trim((string) ($detail->entertainment_type_note ?? '')) : '',
                'venue_name' => trim((string) ($detail->venue_name ?? '')),
                'venue_address' => trim((string) ($detail->venue_address ?? '')),
                'amount' => Money::normalize((string) ($detail->amount ?? '0')),
                'total_person' => (int) ($detail->total_person ?? max(1, $detail->relations->count())),
                'relations' => $detail->relations->map(static fn ($rel): array => [
                    'name' => trim((string) $rel->relation_name),
                    'position' => trim((string) $rel->position),
                    'company' => trim((string) $rel->company_name),
                    'business_type' => trim((string) $rel->business_type),
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function canonicalUpdArray(array $items): array
    {
        return array_values(array_map(static fn (array $item): array => [
            'item_date' => trim((string) ($item['item_date'] ?? '')),
            'claim_description' => trim((string) ($item['claim_description'] ?? '')),
            'destination' => trim((string) ($item['destination'] ?? '')),
            'eligibility_code' => strtoupper(trim((string) ($item['eligibility_code'] ?? 'E'))),
            'km_over_60' => trim((string) ($item['km_over_60'] ?? '')),
            'km_before' => ClaimRules::normalizeKmValue($item['km_before'] ?? null),
            'km_after' => ClaimRules::normalizeKmValue($item['km_after'] ?? null),
            'km_net' => ClaimRules::normalizeKmValue($item['km_net'] ?? null),
            'amount' => Money::normalize((string) ($item['amount'] ?? '0')),
        ], $items));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function canonicalUpdFromModels(GaClaim $claim): array
    {
        return $claim->updItems->map(static fn ($item): array => [
            'item_date' => $item->item_date?->toDateString() ?? '',
            'claim_description' => trim((string) ($item->claim_description ?? '')),
            'destination' => trim((string) ($item->destination ?? '')),
            'eligibility_code' => strtoupper(trim((string) ($item->eligibility_code ?? 'E'))),
            'km_over_60' => trim((string) ($item->km_over_60 ?? '')),
            'km_before' => $item->km_before !== null ? Money::normalize((string) $item->km_before, 2) : null,
            'km_after' => $item->km_after !== null ? Money::normalize((string) $item->km_after, 2) : null,
            'km_net' => $item->km_net !== null ? Money::normalize((string) $item->km_net, 2) : null,
            'amount' => Money::normalize((string) ($item->amount ?? '0')),
        ])->values()->all();
    }
}

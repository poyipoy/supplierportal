<?php

namespace App\Services\Ga;

use App\Enums\GaAdvanceSettlementStatus;
use App\Enums\GaClaimStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\FormDraft;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Drafts\FormDraftService;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Services\NotificationService;
use App\Services\Payment\PaymentVoucherService;
use App\Support\BusinessTime;
use App\Support\FinanceConfigurationGuard;
use App\Support\Ga\ClaimRules;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Pertanggungjawaban (settlement) of a disbursed Advance Payment request.
 *
 * The outcome is derived from the realization: REFUND (remaining funds returned by
 * the employee), SHORTFALL (company pays the difference through a new claim that is
 * always born READY_TO_PAY with its voucher) or BALANCED. ENTERTAINMENT shortfalls get
 * their voucher at submission; PERSONAL shortfalls when Finance approves.
 *
 * GA approval (4 Dec 2026): while ga_claims.ga_approval.enabled is on, an ENTERTAINMENT
 * settlement is born PENDING_GA instead; gaDecide() then issues the shortfall voucher or
 * hands a refund/balanced settlement to Finance, or returns it for revision.
 *
 * Lock order on every path: employees, ga_claims (ascending id), ga_advance_settlements, form_drafts.
 */
class GaAdvanceSettlementService
{
    private const FILE_FIELDS = ['settlement_receipt', 'refund_proof'];

    public function __construct(
        private GaClaimService $claims,
        private GaVerificationService $verification,
        private FileInspectionService $files,
        private FormDraftService $drafts,
    ) {}

    public static function outcomeFor(string $advanceAmount, string $realization): string
    {
        $cmp = Money::compare($realization, $advanceAmount);

        return $cmp < 0 ? GaAdvanceSettlement::OUTCOME_REFUND
            : ($cmp > 0 ? GaAdvanceSettlement::OUTCOME_SHORTFALL : GaAdvanceSettlement::OUTCOME_BALANCED);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $uploads
     * @param  list<string>  $keptIds
     */
    public function submit(User $actor, GaClaim $advance, array $data, array $uploads, ?FormDraft $draft = null, array $keptIds = []): GaAdvanceSettlement
    {
        Gate::forUser($actor)->authorize('settle', $advance);
        $isEntertainment = $advance->advance_category === GaClaim::ADVANCE_ENTERTAINMENT;

        if ($isEntertainment) {
            $data['entertainment_items'] = ClaimRules::normalizeEntertainmentItems(
                $data,
                isset($data['realization_amount']) && is_scalar($data['realization_amount'])
                    ? (string) $data['realization_amount']
                    : null
            );
            Validator::make($data, ClaimRules::entertainment(), ClaimRules::messages())->validate();
            $computedRealization = ClaimRules::sumEntertainmentAmounts((array) $data['entertainment_items']);
            if ($computedRealization !== null) {
                $data['realization_amount'] = $computedRealization;
            }
            if (! filled($data['remarks'] ?? null) && filled($data['entertainment']['business_purpose'] ?? null)) {
                $data['remarks'] = trim((string) $data['entertainment']['business_purpose']);
            }
        }

        Validator::make($data, ['realization_amount' => ['required', ClaimRules::AMOUNT_REGEX]])->validate();

        $realization = Money::normalize((string) ($data['realization_amount'] ?? '0'));
        $outcome = self::outcomeFor(Money::normalize((string) $advance->amount), $realization);
        $newFiles = $this->collectUploads($uploads);
        $kept = FormDraftService::parseKeptIds($keptIds);
        $keptDraftByField = $this->keptDraftCounts($draft, $keptIds);
        $keptGaByField = $this->keptGaCounts($advance, $kept['g']);

        $receiptCount = count($newFiles['settlement_receipt']) + ($keptDraftByField['settlement_receipt'] ?? 0) + ($keptGaByField['settlement_receipt'] ?? 0);
        $proofCount = count($newFiles['refund_proof']) + ($keptDraftByField['refund_proof'] ?? 0) + ($keptGaByField['refund_proof'] ?? 0);
        $fileRules = ['file', 'mimes:pdf,jpg,jpeg,png,xlsx,xls,doc,docx', 'max:10240'];

        $rules = [
            'realization_amount' => ['required', ClaimRules::AMOUNT_REGEX],
            'refund_transfer_date' => [Rule::requiredIf($outcome === GaAdvanceSettlement::OUTCOME_REFUND), 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'shortfall_bank_account_id' => [Rule::requiredIf($outcome === GaAdvanceSettlement::OUTCOME_SHORTFALL), 'nullable', 'integer'],
            'shortfall_note' => ['nullable', 'string', 'max:1000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'settlement_receipt' => [Rule::requiredIf($receiptCount === 0), 'array', 'max:'.(int) config('ga_claims.settlement_receipt_max_files', 10)],
            'settlement_receipt.*' => $fileRules,
            'refund_proof' => [Rule::requiredIf($outcome === GaAdvanceSettlement::OUTCOME_REFUND && $proofCount === 0), 'array', 'max:'.(int) config('ga_claims.refund_proof_max_files', 2)],
            'refund_proof.*' => $fileRules,
        ];
        Validator::make([...$data, ...$newFiles], $rules, [
            'settlement_receipt.required' => __('ga.settlement.receipts_required'),
            'refund_proof.required' => __('ga.settlement.refund_proof_required'),
            'shortfall_bank_account_id.required' => __('ga.settlement.shortfall_bank_required'),
            ...ClaimRules::messages(),
        ])->validate();

        foreach ($newFiles as $field => $list) {
            foreach ($list as $file) {
                $this->files->inspectUpload($file, 'ga', $field);
            }
        }

        $written = [];
        $orphanDraftFiles = [];
        $shortfallClaim = null;
        $gaGated = false;

        try {
            $settlement = DB::transaction(function () use ($actor, $advance, $data, $realization, $outcome, $isEntertainment, $newFiles, $draft, $keptIds, &$written, &$orphanDraftFiles, &$shortfallClaim, &$gaGated): GaAdvanceSettlement {
                $employee = Employee::whereKey($advance->employee_id)->lockForUpdate()->firstOrFail();
                /** @var GaClaim $lockedAdvance */
                $lockedAdvance = GaClaim::whereKey($advance->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('settle', $lockedAdvance);

                $existing = GaAdvanceSettlement::where('advance_claim_id', $lockedAdvance->id)->lockForUpdate()->first();
                if (! $lockedAdvance->isAdvanceRequest() || $lockedAdvance->status !== GaClaim::STATUS_PAID
                    || ($existing !== null && $existing->status !== GaAdvanceSettlementStatus::NEED_REVISION->value)) {
                    throw new BusinessRuleException(__('ga.settlement.not_allowed'));
                }

                $advanceAmount = Money::normalize((string) $lockedAdvance->amount);
                $difference = Money::compare($realization, $advanceAmount) >= 0
                    ? Money::subtract($realization, $advanceAmount)
                    : Money::subtract($advanceAmount, $realization);
                $bankAccountId = null;
                if ($outcome === GaAdvanceSettlement::OUTCOME_SHORTFALL) {
                    app(FinanceConfigurationGuard::class)->amount($difference, 'ga_claim_max_amount', 'realization_amount', '0.01');
                    $bankAccountId = $this->lockActiveBankAccount($employee, $data['shortfall_bank_account_id'] ?? null)->id;
                }

                $revision = $existing === null ? 1 : (int) $existing->revision_number + 1;
                $gaGated = $lockedAdvance->requiresGaSettlementApproval();
                $initialStatus = $gaGated ? GaAdvanceSettlementStatus::PENDING_GA : GaAdvanceSettlementStatus::SUBMITTED;
                $attributes = [
                    'status' => $initialStatus->value,
                    'outcome' => $outcome,
                    'advance_amount' => $advanceAmount,
                    'realization_amount' => $realization,
                    'difference_amount' => $difference,
                    'refund_transfer_date' => $outcome === GaAdvanceSettlement::OUTCOME_REFUND ? $data['refund_transfer_date'] : null,
                    'shortfall_bank_account_id' => $bankAccountId,
                    'shortfall_note' => $outcome === GaAdvanceSettlement::OUTCOME_SHORTFALL && filled($data['shortfall_note'] ?? null) ? trim((string) $data['shortfall_note']) : null,
                    'shortfall_claim_id' => null,
                    'remarks' => filled($data['remarks'] ?? null) ? trim((string) $data['remarks']) : null,
                    'revision_number' => $revision,
                    'revision_reason' => null,
                    'submitted_by' => $actor->id,
                    'submitted_at' => BusinessTime::now(),
                    'ga_approved_by' => null,
                    'ga_approved_at' => null,
                    'ga_edited_by' => null,
                    'ga_edited_at' => null,
                    'verified_by' => null,
                    'verified_at' => null,
                    'completed_at' => null,
                ];
                $from = $existing?->status;
                $settlement = $existing !== null
                    ? tap($existing)->update($attributes)
                    : GaAdvanceSettlement::create(['advance_claim_id' => $lockedAdvance->id, ...$attributes]);

                foreach ($newFiles as $field => $list) {
                    foreach ($list as $file) {
                        $path = 'ga-claims/'.$lockedAdvance->id.'/settlement/'.$revision.'/'.$file->hashName(); // biz-time:ignore storage path
                        $written[] = $path;
                        $stored = $this->files->storeUpload($file, 'ga', $path, $field);
                        $lockedAdvance->documents()->create([
                            'ga_advance_settlement_id' => $settlement->id,
                            'revision_number' => $revision,
                            'document_type' => $field,
                            'file_path' => $stored['file_path'],
                            'original_filename' => $stored['file_name'],
                            'mime_type' => $stored['file_type'],
                            'file_size' => $stored['file_size'],
                            'file_inspection_id' => $stored['file_inspection_id'],
                            'uploaded_by' => $actor->id,
                        ]);
                    }
                }

                if ($isEntertainment) {
                    app(GaEntertainmentDetailWriter::class)->replace(
                        $lockedAdvance,
                        (array) $data['entertainment_items'],
                        $actor,
                        $settlement->remarks
                    );
                }

                $this->history($settlement, $from, $initialStatus, $existing === null ? 'submitted' : 'resubmitted', $actor);

                if ($outcome === GaAdvanceSettlement::OUTCOME_SHORTFALL) {
                    if ($isEntertainment && ! $gaGated) {
                        $shortfallClaim = $this->createShortfallClaimLocked($lockedAdvance, $settlement, $employee, $actor, 'auto_shortfall_voucher');
                    } else {
                        // Issue pending shortfall claim + PENDING_APPROVAL voucher right at submission so
                        // the employee can print/download the shortfall voucher during approval/verification.
                        $this->createPendingShortfallClaimLocked($lockedAdvance, $settlement, $employee, $actor);
                    }
                }

                if ($draft !== null) {
                    $locked = $this->drafts->lockForSubmit($draft);
                    $promoted = [];
                    foreach (self::FILE_FIELDS as $field) {
                        foreach ($this->drafts->keptDocuments($locked, $keptIds, $field) as $doc) {
                            $lockedAdvance->documents()->create([
                                'ga_advance_settlement_id' => $settlement->id,
                                'revision_number' => $revision,
                                'document_type' => $field,
                                'file_path' => $doc->file_path,
                                'original_filename' => $doc->original_filename,
                                'mime_type' => $doc->mime_type,
                                'file_size' => $doc->file_size,
                                'file_inspection_id' => $doc->file_inspection_id,
                                'uploaded_by' => $doc->uploaded_by,
                            ]);
                            $promoted[] = (int) $doc->id;
                        }
                    }
                    $orphanDraftFiles = $this->drafts->completeSubmit($locked, $promoted);
                }

                return $settlement->fresh(['advanceClaim', 'shortfallClaim.paymentVoucher']);
            });
        } catch (Throwable $e) {
            foreach ($written as $path) {
                Storage::disk('private')->delete($path);
            }
            throw $e;
        }

        $this->drafts->deleteFiles($orphanDraftFiles);

        if ($shortfallClaim instanceof GaClaim) {
            $this->claims->notifyClaimantApproved($shortfallClaim, (string) $shortfallClaim->paymentVoucher?->voucher_number);
            $this->claims->notifyFinanceDrpReady($shortfallClaim);
        } elseif ($gaGated) {
            $this->claims->notifyGaPending($advance, settlement: true, revision: (int) $settlement->revision_number);
        } else {
            $this->notifyFinanceSubmitted($settlement);
        }

        return $settlement;
    }

    /**
     * GA decision on an Entertainment advance settlement waiting in PENDING_GA. Approve: a
     * shortfall gets its claim and FINAL voucher (AWAITING_PAYMENT); a refund or balanced
     * settlement moves on to Finance verification (SUBMITTED). Reject returns it to the
     * employee for revision with a mandatory reason. Lock order matches verify().
     */
    public function gaDecide(User $actor, GaClaim $advance, bool $approve, ?string $reason = null): GaAdvanceSettlement
    {
        $cleanReason = trim((string) $reason);
        if (! $approve && $cleanReason === '') {
            throw ValidationException::withMessages(['reason' => __('ga.ga_approval.reject_reason_required')]);
        }

        $shortfallClaim = null;
        $settlement = DB::transaction(function () use ($actor, $advance, $approve, $cleanReason, &$shortfallClaim): GaAdvanceSettlement {
            $current = GaAdvanceSettlement::where('advance_claim_id', $advance->id)->firstOrFail();
            $employee = Employee::whereKey($advance->employee_id)->lockForUpdate()->firstOrFail();
            $claimIds = array_values(array_filter([$advance->id, $current->shortfall_claim_id]));
            sort($claimIds);
            GaClaim::whereKey($claimIds)->orderBy('id')->lockForUpdate()->get();
            /** @var GaClaim $lockedAdvance */
            $lockedAdvance = GaClaim::findOrFail($advance->id);
            /** @var GaAdvanceSettlement $settlement */
            $settlement = GaAdvanceSettlement::whereKey($current->id)->lockForUpdate()->firstOrFail();
            $lockedAdvance->setRelation('employee', $employee);
            $lockedAdvance->setRelation('advanceSettlement', $settlement);

            if (! $settlement->isPendingGa()) {
                throw new BusinessRuleException(__('ga.ga_approval.invalid_status', ['status' => $settlement->statusEnum()->label()]));
            }
            app(GaApprovalService::class)->assertCanDecide($actor, $lockedAdvance);

            $from = GaAdvanceSettlementStatus::PENDING_GA->value;
            if (! $approve) {
                if ($settlement->shortfall_claim_id !== null) {
                    $this->cancelPendingShortfallClaimLocked($settlement, $actor, $cleanReason, 'ga_settlement_shortfall_voided');
                }
                $settlement->update([
                    'status' => GaAdvanceSettlementStatus::NEED_REVISION->value,
                    'revision_reason' => $cleanReason,
                    'shortfall_claim_id' => null,
                ]);
                $this->history($settlement, $from, GaAdvanceSettlementStatus::NEED_REVISION, 'ga_rejected', $actor, $cleanReason);

                return $settlement->fresh(['advanceClaim']);
            }

            if ($settlement->outcome === GaAdvanceSettlement::OUTCOME_REFUND
                && ($settlement->refund_transfer_date === null || ! $settlement->documents()->where('document_type', 'refund_proof')->exists())) {
                throw ValidationException::withMessages([
                    'refund_proof' => __('ga.ga_approval.edit.refund_proof_missing_for_approve'),
                ]);
            }

            $settlement->update(['ga_approved_by' => $actor->id, 'ga_approved_at' => BusinessTime::now()]);
            if ($settlement->outcome === GaAdvanceSettlement::OUTCOME_SHORTFALL) {
                $shortfallClaim = $settlement->shortfall_claim_id !== null
                    ? $this->finalizePendingShortfallClaimLocked($lockedAdvance, $settlement, $employee, $actor, 'ga_approved', $from)
                    : $this->createShortfallClaimLocked($lockedAdvance, $settlement, $employee, $actor, 'ga_approved', $from);
            } else {
                $settlement->update(['status' => GaAdvanceSettlementStatus::SUBMITTED->value]);
                $this->history($settlement, $from, GaAdvanceSettlementStatus::SUBMITTED, 'ga_approved', $actor);
            }

            return $settlement->fresh(['advanceClaim', 'shortfallClaim.paymentVoucher']);
        });

        $number = (string) $advance->claim_number;
        if (! $approve) {
            $this->claims->notifyClaimantEvent($advance, 'ga_settlement.revision_requested', 'ga-settlement:ga-rejected:'.$settlement->id.':'.$settlement->revision_number, 'ga.notifications.settlement_revision_title', 'ga.notifications.settlement_ga_rejected_body', ['number' => $number, 'reason' => $cleanReason], 'alert-triangle');

            return $settlement;
        }

        $this->claims->notifyClaimantEvent($advance, 'ga_settlement.ga_approved', 'ga-settlement:ga-approved:'.$settlement->id.':'.$settlement->revision_number, 'ga.notifications.settlement_ga_approved_title', 'ga.notifications.settlement_ga_approved_body', ['number' => $number], 'check-circle');
        if ($shortfallClaim instanceof GaClaim) {
            $this->claims->notifyClaimantApproved($shortfallClaim, (string) $shortfallClaim->paymentVoucher?->voucher_number);
            $this->claims->notifyFinanceDrpReady($shortfallClaim);
        } else {
            $this->notifyFinanceSubmitted($settlement);
        }

        return $settlement;
    }

    /**
     * Finance approves or returns a settlement.
     */
    public function verify(User $actor, GaClaim $advance, bool $approve, ?string $reason = null): GaAdvanceSettlement
    {
        if (! $actor->is_active || (! $actor->isFinance() && ! $actor->isAdmin())) {
            throw new BusinessRuleArgumentException(__('ga.validation.finance_role'));
        }
        $cleanReason = trim((string) $reason);
        if (! $approve && $cleanReason === '') {
            throw new BusinessRuleArgumentException(__('ga.validation.revision_reason'));
        }

        $shortfallClaim = null;
        $settlement = DB::transaction(function () use ($actor, $advance, $approve, $cleanReason, &$shortfallClaim): GaAdvanceSettlement {
            $current = GaAdvanceSettlement::where('advance_claim_id', $advance->id)->firstOrFail();
            $employee = Employee::whereKey($advance->employee_id)->lockForUpdate()->firstOrFail();
            $claimIds = array_values(array_filter([$advance->id, $current->shortfall_claim_id]));
            sort($claimIds);
            GaClaim::whereKey($claimIds)->orderBy('id')->lockForUpdate()->get();
            /** @var GaAdvanceSettlement $settlement */
            $settlement = GaAdvanceSettlement::whereKey($current->id)->lockForUpdate()->firstOrFail();
            $lockedAdvance = GaClaim::findOrFail($advance->id);
            $status = $settlement->statusEnum();

            if ($approve) {
                if ($status !== GaAdvanceSettlementStatus::SUBMITTED) {
                    throw new BusinessRuleException(__('ga.settlement.invalid_state', ['from' => $status->label(), 'to' => GaAdvanceSettlementStatus::COMPLETED->label()]));
                }
                $settlement->update(['verified_by' => $actor->id, 'verified_at' => BusinessTime::now()]);
                if ($settlement->outcome === GaAdvanceSettlement::OUTCOME_SHORTFALL) {
                    $this->history($settlement, $status->value, GaAdvanceSettlementStatus::SUBMITTED, 'verified', $actor);
                    $shortfallClaim = $settlement->shortfall_claim_id !== null
                        ? $this->finalizePendingShortfallClaimLocked($lockedAdvance, $settlement, $employee, $actor, 'shortfall_approved', $status->value)
                        : $this->createShortfallClaimLocked($lockedAdvance, $settlement, $employee, $actor, 'shortfall_approved');
                } else {
                    $settlement->update(['status' => GaAdvanceSettlementStatus::COMPLETED->value, 'completed_at' => BusinessTime::now()]);
                    $this->history($settlement, $status->value, GaAdvanceSettlementStatus::COMPLETED, 'verified', $actor);
                }

                return $settlement->fresh(['advanceClaim', 'shortfallClaim.paymentVoucher']);
            }

            if (! in_array($status, [GaAdvanceSettlementStatus::SUBMITTED, GaAdvanceSettlementStatus::AWAITING_PAYMENT], true)) {
                throw new BusinessRuleException(__('ga.settlement.invalid_state', ['from' => $status->label(), 'to' => GaAdvanceSettlementStatus::NEED_REVISION->label()]));
            }
            if ($settlement->shortfall_claim_id !== null) {
                $shortfall = GaClaim::find($settlement->shortfall_claim_id);
                if ($shortfall instanceof GaClaim) {
                    $shortfallStatus = GaClaimStatus::tryFromWithLegacyOrNull((string) $shortfall->status);
                    if ($shortfallStatus === GaClaimStatus::READY_TO_PAY) {
                        app(GaClaimCancellationService::class)->cancelLocked($shortfall->id, $actor, $cleanReason);
                        $this->history($settlement, $status->value, GaAdvanceSettlementStatus::AWAITING_PAYMENT, 'shortfall_cancelled', $actor, $cleanReason);
                    } elseif ($shortfallStatus === GaClaimStatus::SUBMITTED) {
                        $this->cancelPendingShortfallClaimLocked($settlement, $actor, $cleanReason, 'finance_settlement_shortfall_voided');
                        $this->history($settlement, $status->value, $status, 'shortfall_cancelled', $actor, $cleanReason);
                    }
                }
            }
            $settlement->update([
                'status' => GaAdvanceSettlementStatus::NEED_REVISION->value,
                'revision_reason' => $cleanReason,
                'shortfall_claim_id' => null,
            ]);
            $this->history($settlement, $status->value, GaAdvanceSettlementStatus::NEED_REVISION, 'revision_requested', $actor, $cleanReason);

            return $settlement->fresh(['advanceClaim']);
        });

        $number = (string) $advance->claim_number;
        if (! $approve) {
            $this->claims->notifyClaimantEvent($advance, 'ga_settlement.revision_requested', 'ga-settlement:revision:'.$settlement->id.':'.$settlement->revision_number, 'ga.notifications.settlement_revision_title', 'ga.notifications.settlement_revision_body', ['number' => $number, 'reason' => $cleanReason], 'alert-triangle');
        } elseif ($settlement->status === GaAdvanceSettlementStatus::COMPLETED->value) {
            $this->claims->notifyClaimantEvent($advance, 'ga_settlement.completed', 'ga-settlement:completed:'.$settlement->id, 'ga.notifications.settlement_completed_title', 'ga.notifications.settlement_completed_body', ['number' => $number], 'check-circle');
        } else {
            $this->claims->notifyClaimantEvent($advance, 'ga_settlement.verified', 'ga-settlement:verified:'.$settlement->id.':'.$settlement->revision_number, 'ga.notifications.settlement_verified_title', 'ga.notifications.settlement_verified_body', ['number' => $number], 'check-circle');
            if ($shortfallClaim instanceof GaClaim) {
                $this->claims->notifyClaimantApproved($shortfallClaim, (string) $shortfallClaim->paymentVoucher?->voucher_number);
            }
        }

        return $settlement;
    }

    /**
     * Hook from PaymentExecutionService::markGroupPaid (same transaction, claim already locked).
     */
    public function markShortfallPaidLocked(GaClaim $claim, User $actor): void
    {
        $settlement = GaAdvanceSettlement::where('shortfall_claim_id', $claim->id)->lockForUpdate()->first();
        if ($settlement === null || $settlement->status !== GaAdvanceSettlementStatus::AWAITING_PAYMENT->value) {
            return;
        }
        $settlement->update(['status' => GaAdvanceSettlementStatus::COMPLETED->value, 'completed_at' => BusinessTime::now()]);
        $this->history($settlement, GaAdvanceSettlementStatus::AWAITING_PAYMENT->value, GaAdvanceSettlementStatus::COMPLETED, 'completed', $actor);

        DB::afterCommit(function () use ($settlement): void {
            $advance = GaClaim::find($settlement->advance_claim_id);
            if ($advance instanceof GaClaim) {
                $this->claims->notifyClaimantEvent($advance, 'ga_settlement.completed', 'ga-settlement:completed:'.$settlement->id, 'ga.notifications.settlement_completed_title', 'ga.notifications.settlement_completed_body', ['number' => (string) $advance->claim_number], 'check-circle');
            }
        });
    }

    /**
     * Cascade when Finance cancels a shortfall claim directly (claim already locked).
     */
    public function shortfallCancelledLocked(GaClaim $claim, User $actor, string $reason): void
    {
        $settlement = GaAdvanceSettlement::where('shortfall_claim_id', $claim->id)->lockForUpdate()->first();
        if ($settlement === null || $settlement->status !== GaAdvanceSettlementStatus::AWAITING_PAYMENT->value) {
            return;
        }
        $settlement->update(['status' => GaAdvanceSettlementStatus::NEED_REVISION->value, 'revision_reason' => $reason]);
        $this->history($settlement, GaAdvanceSettlementStatus::AWAITING_PAYMENT->value, GaAdvanceSettlementStatus::NEED_REVISION, 'shortfall_cancelled', $actor, $reason);
    }

    private function createShortfallClaimLocked(GaClaim $advance, GaAdvanceSettlement $settlement, Employee $employee, User $actor, string $event, string $fromStatus = 'SUBMITTED'): GaClaim
    {
        $bankAccount = $this->lockActiveBankAccount($employee, $settlement->shortfall_bank_account_id);
        $amount = app(FinanceConfigurationGuard::class)->amount((string) $settlement->difference_amount, 'ga_claim_max_amount', 'realization_amount', '0.01');
        $suffix = $this->claims->allocateClaimSuffix();
        $now = BusinessTime::now();

        $claim = GaClaim::create([
            'claim_number' => 'CLM-'.$suffix,
            'employee_id' => $employee->id,
            'payee_user_id' => $employee->user_id,
            'department_id' => $employee->department_id,
            'employee_bank_account_id' => $bankAccount->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => $advance->advance_category,
            'advance_claim_id' => $advance->id,
            'company_branch' => $advance->resolvedCompanyBranch(),
            'claim_date' => BusinessTime::today()->toDateString(),
            'amount' => $amount,
            'description' => trim(__('ga.settlement.shortfall_description', ['number' => $advance->claim_number], 'en').' '.($settlement->shortfall_note ?? '')),
            'status' => GaClaim::STATUS_SUBMITTED,
            'revision_number' => 1,
            // Ownership follows the settlement submitter so the employee can view and print it.
            'submitted_by' => $settlement->submitted_by,
            'submitted_at' => $now,
        ]);
        $claim->receipt()->create(['receipt_number' => 'TT-GA-'.$suffix, 'issued_at' => $now]);
        $claim->statusHistories()->create([
            'from_status' => null,
            'to_status' => GaClaim::STATUS_SUBMITTED,
            'actor_id' => $actor->id,
            'event' => 'submitted',
            'notes' => __('ga.settlement.shortfall_description', ['number' => $advance->claim_number]),
            'created_at' => $now,
        ]);

        $approved = $this->verification->approveClaimLocked(
            clm: $claim,
            employee: $employee,
            bankAccount: $bankAccount,
            actor: $actor,
            event: 'approved',
            reason: __('ga.settlement.events.'.$event),
            sourceDepartment: ($actor->isEmployee() || $actor->isQc()) ? PaymentVoucher::DEPT_GA : PaymentVoucher::departmentForUser($actor),
        );

        $settlement->update(['shortfall_claim_id' => $claim->id, 'status' => GaAdvanceSettlementStatus::AWAITING_PAYMENT->value]);
        $this->history($settlement, $fromStatus, GaAdvanceSettlementStatus::AWAITING_PAYMENT, $event, $actor, $claim->claim_number);

        return $approved['claim']->fresh(['paymentVoucher', 'employee.user', 'submitter']);
    }

    /**
     * Issue a SUBMITTED shortfall claim + PENDING_APPROVAL voucher right at settlement submit (or
     * when GA edits a settlement into SHORTFALL) so the employee can print/download it immediately.
     * Cannot enter DRP or be verified independently until finalized through settlement approval.
     */
    public function createPendingShortfallClaimLocked(
        GaClaim $advance,
        GaAdvanceSettlement $settlement,
        Employee $employee,
        User $actor,
    ): GaClaim {
        $bankAccount = $this->lockActiveBankAccount($employee, $settlement->shortfall_bank_account_id);
        $amount = app(FinanceConfigurationGuard::class)->amount((string) $settlement->difference_amount, 'ga_claim_max_amount', 'realization_amount', '0.01');
        $suffix = $this->claims->allocateClaimSuffix();
        $now = BusinessTime::now();

        $claim = GaClaim::create([
            'claim_number' => 'CLM-'.$suffix,
            'employee_id' => $employee->id,
            'payee_user_id' => $employee->user_id,
            'department_id' => $employee->department_id,
            'employee_bank_account_id' => $bankAccount->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => $advance->advance_category,
            'advance_claim_id' => $advance->id,
            'company_branch' => $advance->resolvedCompanyBranch(),
            'claim_date' => BusinessTime::today()->toDateString(),
            'amount' => $amount,
            'description' => trim(__('ga.settlement.shortfall_description', ['number' => $advance->claim_number], 'en').' '.($settlement->shortfall_note ?? '')),
            'status' => GaClaim::STATUS_SUBMITTED,
            'approved_bank_snapshot' => $bankAccount->bankDetails(),
            'approved_bank_hash' => $bankAccount->bankFingerprint(),
            'revision_number' => 1,
            'submitted_by' => $settlement->submitted_by,
            'submitted_at' => $now,
        ]);
        $claim->receipt()->create(['receipt_number' => 'TT-GA-'.$suffix, 'issued_at' => $now]);
        $claim->statusHistories()->create([
            'from_status' => null,
            'to_status' => GaClaim::STATUS_SUBMITTED,
            'actor_id' => $actor->id,
            'event' => 'submitted',
            'notes' => __('ga.settlement.shortfall_description', ['number' => $advance->claim_number]),
            'created_at' => $now,
        ]);

        $this->verification->issueApprovedClaimVoucher(
            claim: $claim,
            employee: $employee,
            bankAccount: $bankAccount,
            financeActor: $actor,
            sourceDepartment: ($actor->isEmployee() || $actor->isQc()) ? PaymentVoucher::DEPT_GA : PaymentVoucher::departmentForUser($actor),
            initialStatus: PaymentVoucher::STATUS_PENDING_APPROVAL,
            auditEvent: 'ga_settlement_pending_shortfall_voucher_issued',
        );

        $settlement->update(['shortfall_claim_id' => $claim->id]);

        return $claim->fresh(['paymentVoucher', 'employee.user', 'submitter']);
    }

    /**
     * Synchronize an existing pending shortfall claim and its PENDING_APPROVAL voucher in-place
     * after GA edits the parent settlement's amounts, remarks, or shortfall destination account.
     */
    public function syncPendingShortfallClaimLocked(
        GaClaim $advance,
        GaAdvanceSettlement $settlement,
        Employee $employee,
        User $actor,
    ): ?GaClaim {
        if ($settlement->shortfall_claim_id === null) {
            return null;
        }

        /** @var GaClaim|null $shortfall */
        $shortfall = GaClaim::query()->whereKey($settlement->shortfall_claim_id)->lockForUpdate()->first();
        if (! $shortfall instanceof GaClaim || $shortfall->status !== GaClaim::STATUS_SUBMITTED) {
            return null;
        }

        $bankAccount = $this->lockActiveBankAccount($employee, $settlement->shortfall_bank_account_id);
        $amount = app(FinanceConfigurationGuard::class)->amount((string) $settlement->difference_amount, 'ga_claim_max_amount', 'realization_amount', '0.01');
        $description = trim(__('ga.settlement.shortfall_description', ['number' => $advance->claim_number], 'en').' '.($settlement->shortfall_note ?? ''));
        $bankDetails = $bankAccount->bankDetails();

        $shortfall->update([
            'employee_bank_account_id' => $bankAccount->id,
            'amount' => $amount,
            'description' => $description,
            'approved_bank_snapshot' => $bankDetails,
            'approved_bank_hash' => $bankAccount->bankFingerprint(),
            'ga_edited_by' => $actor->id,
            'ga_edited_at' => $settlement->ga_edited_at ?? BusinessTime::now(),
        ]);

        /** @var PaymentVoucher|null $voucher */
        $voucher = PaymentVoucher::query()->where('ga_claim_id', $shortfall->id)->lockForUpdate()->first();
        if ($voucher instanceof PaymentVoucher && $voucher->isPendingApproval()) {
            $numbers = app(PaymentVoucherService::class);
            $voucherDescription = implode(' - ', array_filter([
                GaClaim::claimTypeLabel((string) $shortfall->claim_type, 'en'),
                $description !== '' ? $description : null,
            ]));
            $voucher->update([
                'bank_name_snapshot' => $bankDetails['bank_name'],
                'bank_account_snapshot' => $bankDetails['account_number'],
                'bank_account_holder_snapshot' => $bankDetails['account_holder_name'],
                'description' => $voucherDescription,
                'dpp_amount' => $amount,
                'net_amount' => $amount,
                'terbilang_snapshot' => $numbers->terbilangFromDecimal($amount),
            ]);
        }

        return $shortfall->fresh(['paymentVoucher']);
    }

    /**
     * Cancel a SUBMITTED pending shortfall claim and void its PENDING_APPROVAL voucher when the
     * settlement is returned for revision or GA edits its outcome out of SHORTFALL.
     */
    public function cancelPendingShortfallClaimLocked(
        GaAdvanceSettlement $settlement,
        User $actor,
        string $reason,
        string $auditEvent = 'ga_settlement_shortfall_voided',
    ): void {
        if ($settlement->shortfall_claim_id === null) {
            return;
        }

        /** @var GaClaim|null $shortfall */
        $shortfall = GaClaim::query()->whereKey($settlement->shortfall_claim_id)->lockForUpdate()->first();
        if (! $shortfall instanceof GaClaim || $shortfall->status !== GaClaim::STATUS_SUBMITTED) {
            return;
        }

        $now = BusinessTime::now();
        app(GaClaimStateEngine::class)->transition(
            model: $shortfall,
            target: GaClaimStatus::CANCELLED,
            actor: $actor,
            reason: $reason,
            metadata: ['event' => 'cancelled'],
        );

        /** @var PaymentVoucher|null $voucher */
        $voucher = PaymentVoucher::query()->where('ga_claim_id', $shortfall->id)->lockForUpdate()->first();
        if ($voucher instanceof PaymentVoucher && $voucher->isPendingApproval()) {
            $before = $voucher->only(['status', 'voided_by', 'voided_at', 'void_reason']);
            $voucher->update([
                'status' => PaymentVoucher::STATUS_CANCELLED,
                'voided_by' => $actor->id,
                'voided_at' => $now,
                'void_reason' => $reason,
            ]);
            app(LocalFinanceAuditService::class)->record(
                $voucher,
                $auditEvent,
                $actor,
                $before,
                $voucher->only(array_keys($before)),
                ['ga_claim_id' => $shortfall->id, 'settlement_id' => $settlement->id]
            );
        }
    }

    /**
     * Finalize an already-issued SUBMITTED shortfall claim & PENDING_APPROVAL voucher upon GA or
     * Finance approval of the parent settlement.
     */
    private function finalizePendingShortfallClaimLocked(
        GaClaim $advance,
        GaAdvanceSettlement $settlement,
        Employee $employee,
        User $actor,
        string $event,
        string $fromStatus,
    ): GaClaim {
        /** @var GaClaim $shortfall */
        $shortfall = GaClaim::query()->whereKey($settlement->shortfall_claim_id)->lockForUpdate()->firstOrFail();
        $bankAccount = $this->lockActiveBankAccount($employee, $settlement->shortfall_bank_account_id);
        $amount = app(FinanceConfigurationGuard::class)->amount((string) $settlement->difference_amount, 'ga_claim_max_amount', 'realization_amount', '0.01');
        $this->verification->assertBankSnapshot($shortfall, $employee, $bankAccount);

        $now = BusinessTime::now();
        $shortfall = app(GaClaimStateEngine::class)->transition(
            model: $shortfall,
            target: GaClaimStatus::READY_TO_PAY,
            actor: $actor,
            reason: __('ga.settlement.events.'.$event),
            metadata: [
                'event' => 'approved',
                'from_status_override' => (string) $shortfall->status,
                'attributes' => [
                    'amount' => $amount,
                    'finance_verified_by' => $actor->id,
                    'finance_verified_at' => $now,
                    'ready_to_pay_at' => $now,
                    'ga_edited_by' => $settlement->ga_edited_by,
                    'ga_edited_at' => $settlement->ga_edited_at,
                ],
            ]
        );

        /** @var PaymentVoucher|null $voucher */
        $voucher = PaymentVoucher::query()->where('ga_claim_id', $shortfall->id)->lockForUpdate()->first();
        if ($voucher instanceof PaymentVoucher) {
            if (! $voucher->isPendingApproval() && ! $voucher->isFinal()) {
                throw new BusinessRuleException(__('ga.ga_approval.voucher_invalid_state'));
            }
            if ($voucher->isPendingApproval()) {
                $before = $voucher->only(['status']);
                $voucher->update(['status' => PaymentVoucher::STATUS_FINAL]);
                app(LocalFinanceAuditService::class)->record(
                    $voucher,
                    'ga_claim_voucher_finalized',
                    $actor,
                    $before,
                    ['status' => PaymentVoucher::STATUS_FINAL],
                    ['ga_claim_id' => $shortfall->id, 'settlement_id' => $settlement->id]
                );
            }
        } else {
            $this->verification->issueApprovedClaimVoucher(
                claim: $shortfall,
                employee: $employee,
                bankAccount: $bankAccount,
                financeActor: $actor,
                sourceDepartment: PaymentVoucher::departmentForUser($actor),
            );
        }

        $settlement->update(['status' => GaAdvanceSettlementStatus::AWAITING_PAYMENT->value]);
        $this->history($settlement, $fromStatus, GaAdvanceSettlementStatus::AWAITING_PAYMENT, $event, $actor, $shortfall->claim_number);

        return $shortfall->fresh(['paymentVoucher', 'employee.user', 'submitter']);
    }

    private function lockActiveBankAccount(Employee $employee, mixed $id): EmployeeBankAccount
    {
        $account = $id !== null && $id !== ''
            ? EmployeeBankAccount::whereKey((int) $id)->where('employee_id', $employee->id)->where('is_active', true)->lockForUpdate()->first()
            : null;
        if (! $account instanceof EmployeeBankAccount || ! $account->hasCompleteBankDetails()) {
            throw ValidationException::withMessages(['shortfall_bank_account_id' => __('ga.validation.bank_account_invalid')]);
        }

        return $account;
    }

    private function history(GaAdvanceSettlement $settlement, ?string $from, GaAdvanceSettlementStatus $to, string $event, User $actor, ?string $notes = null): void
    {
        $settlement->histories()->create([
            'from_status' => $from,
            'to_status' => $to->value,
            'event' => $event,
            'actor_id' => $actor->id,
            'notes' => $notes,
            'snapshot' => $settlement->only(['outcome', 'advance_amount', 'realization_amount', 'difference_amount', 'refund_transfer_date', 'shortfall_claim_id', 'revision_number']),
            'created_at' => BusinessTime::now(),
        ]);
    }

    private function notifyFinanceSubmitted(GaAdvanceSettlement $settlement): void
    {
        $advance = $settlement->advanceClaim;
        if (! $advance instanceof GaClaim || ! Route::has('finance.ga-claims.show')) {
            return;
        }
        $url = route('finance.ga-claims.show', $advance, absolute: false);
        User::query()->where('role', 'finance')->where('is_active', true)->each(function (User $finance) use ($settlement, $advance, $url): void {
            app(NotificationService::class)->send(
                recipients: $finance,
                event: 'ga_settlement.submitted',
                eventKey: 'ga-settlement:submitted:'.$settlement->id.':'.$settlement->revision_number.':'.$finance->id,
                title: 'ga.notifications.settlement_submitted_title',
                message: 'ga.notifications.settlement_submitted_body',
                url: $url,
                icon: 'file-search',
                data: ['category' => 'ga_claim', 'claim_id' => $advance->id],
                replace: ['number' => (string) $advance->claim_number, 'outcome' => GaAdvanceSettlement::outcomeLabel($settlement->outcome)],
            );
        });
    }

    /**
     * @param  array<string, mixed>  $uploads
     * @return array<string, list<UploadedFile>>
     */
    private function collectUploads(array $uploads): array
    {
        $out = [];
        foreach (self::FILE_FIELDS as $field) {
            $value = $uploads[$field] ?? [];
            $out[$field] = array_values(array_filter(is_array($value) ? $value : [$value], fn ($f): bool => $f instanceof UploadedFile));
        }

        return $out;
    }

    /**
     * @param  list<string>  $keptIds
     * @return array<string, int>
     */
    private function keptDraftCounts(?FormDraft $draft, array $keptIds): array
    {
        if ($draft === null) {
            return [];
        }
        $draft->loadMissing('documents');
        $counts = [];
        foreach (self::FILE_FIELDS as $field) {
            $counts[$field] = $this->drafts->keptDocuments($draft, $keptIds, $field)->count();
        }

        return $counts;
    }

    /**
     * Documents from earlier settlement revisions that the user kept.
     *
     * @param  list<int>  $ids
     * @return array<string, int>
     */
    private function keptGaCounts(GaClaim $advance, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $advance->documents()->reorder()->whereKey($ids)->whereNotNull('ga_advance_settlement_id')
            ->selectRaw('document_type, count(*) as aggregate')->groupBy('document_type')
            ->pluck('aggregate', 'document_type')->map(fn ($n) => (int) $n)->all();
    }
}

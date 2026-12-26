<?php

namespace App\Services\Ga;

use App\Enums\GaClaimStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\FormDraft;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Drafts\FormDraftService;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\NotificationService;
use App\Support\BusinessTime;
use App\Support\FinanceConfigurationGuard;
use App\Support\Ga\ClaimRules;
use App\Support\Pdf\FormDocument;
use App\Support\Pdf\UpdClaimPdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class GaClaimService
{
    /**
     * Submit a new employee claim (self-service or directly to DRP Claim via Payment Voucher).
     *
     * Entertainment Sales and Advance Payment requests receive their voucher at submission
     * even for self-service claimants (business decision 30 Nov 2026); Finance controls them
     * when building the DRP and can cancel them (GaClaimCancellationService).
     *
     * GA-gated types (GaClaim::GA_APPROVAL_CLAIM_TYPES) are born PENDING_GA: a claim that
     * would get its voucher now gets a PENDING_APPROVAL voucher that GA finalizes, the others
     * wait for GA before Finance verification (GaApprovalService).
     *
     * @param  list<string>  $keptDraftDocumentIds  kept_document_ids[] values ("d:<id>")
     */
    public function submitClaim(User $actor, array $data, array $files = [], bool $directToDrp = false, ?FormDraft $draft = null, array $keptDraftDocumentIds = []): GaClaim
    {
        if (
            ! $actor->is_active
            || (
                ! $actor->isAdmin()
                && ! $actor->isFinance()
                && ! $actor->isPurchasing()
                && ! $actor->isGa()
                && ! $actor->isEmployee()
            )
        ) {
            throw new BusinessRuleArgumentException(__('ga.validation.submit_role'));
        }

        if ($directToDrp && ! $actor->isFinance() && ! $actor->isPurchasing() && ! $actor->isGa() && ! $actor->isAdmin()) {
            throw new BusinessRuleArgumentException(__('ga.validation.submit_role'));
        }

        if ($actor->isEmployee()) {
            $employee = Employee::where('user_id', $actor->id)->where('is_active', true)->first();
        } else {
            $employee = Employee::where('id', $data['employee_id'] ?? null)->where('is_active', true)->first();
        }

        if (! $employee) {
            throw new BusinessRuleArgumentException(__('ga.validation.employee_active'));
        }

        $claimType = (string) ($data['claim_type'] ?? '');
        if ($claimType === GaClaim::TYPE_ENTERTAINMENT_SALES) {
            $items = ClaimRules::normalizeEntertainmentItems(
                $data,
                isset($data['amount']) && is_scalar($data['amount']) ? (string) $data['amount'] : null
            );
            $data['entertainment_items'] = $items;
            if (! filled($data['claim_date'] ?? null)) {
                $earliest = ClaimRules::earliestEntertainmentDate($items);
                if ($earliest !== null) {
                    $data['claim_date'] = $earliest;
                }
            }
            if (! filled($data['description'] ?? null) && filled($data['entertainment']['business_purpose'] ?? null)) {
                $data['description'] = trim((string) $data['entertainment']['business_purpose']);
            }
        } elseif (in_array($claimType, [GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES], true)) {
            $data['upd_items'] = ClaimRules::normalizeUpdItems($data);
            if (! filled($data['claim_date'] ?? null)) {
                $data['claim_date'] = ClaimRules::earliestUpdDate((array) $data['upd_items']) ?? BusinessTime::today()->toDateString();
            }
            if (! filled($data['description'] ?? null)) {
                $periodLabel = UpdClaimPdf::formatPeriod(isset($data['upd_period']) ? (string) $data['upd_period'] : null);
                $data['description'] = 'UPD '.$periodLabel.' ('.count((array) $data['upd_items']).' item)';
            }
        }

        $drafts = app(FormDraftService::class);
        $supportingFiles = $this->uploadedFiles($files, 'supporting');
        $keptDraftCount = $draft !== null ? $drafts->keptDocuments($draft->loadMissing('documents'), $keptDraftDocumentIds, 'supporting')->count() : 0;
        $this->validateSubmission($data, $supportingFiles, keptDocumentCount: $keptDraftCount);
        foreach ($supportingFiles as $supportingFile) {
            app(FileInspectionService::class)->inspectUpload($supportingFile, 'ga', 'supporting');
        }

        $isUpd = in_array($claimType, [GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES], true);
        if ($claimType === GaClaim::TYPE_ENTERTAINMENT_SALES) {
            $computedAmount = ClaimRules::sumEntertainmentAmounts((array) $data['entertainment_items']);
            if ($computedAmount !== null) {
                $data['amount'] = $computedAmount;
            }
        } elseif ($isUpd) {
            $computedAmount = ClaimRules::sumUpdAmounts((array) $data['upd_items']);
            if ($computedAmount !== null) {
                $data['amount'] = $computedAmount;
            }
        }
        $companyBranch = FormDocument::normalizeBranch(
            isset($data['company_branch']) && is_scalar($data['company_branch']) ? (string) $data['company_branch'] : null
        );

        $selfService = $actor->isEmployee();
        $requiresDeptHead = false;
        $requiresGa = GaClaim::requiresGaApproval($claimType);
        $issuesVoucherNow = $directToDrp || GaClaim::issuesVoucherOnSubmit($claimType);
        $immediate = false;
        $written = [];
        $orphanDraftFiles = [];
        $autoIssuedVoucherNumber = null;
        $lockedDepartment = null;
        $isDeptHeadEscalated = false;

        try {
            $created = DB::transaction(function () use ($actor, $employee, $data, $claimType, $isUpd, $companyBranch, $supportingFiles, $directToDrp, $requiresGa, $issuesVoucherNow, $selfService, $draft, $keptDraftDocumentIds, $drafts, &$requiresDeptHead, &$immediate, &$written, &$orphanDraftFiles, &$autoIssuedVoucherNumber, &$lockedDepartment, &$isDeptHeadEscalated) {
                // Canonical lock order: departments -> employees -> bank accounts -> ga_claims -> settlements -> payment_vouchers -> form_drafts.
                $preDeptId = Employee::whereKey($employee->id)->value('department_id');
                $lockedDepartment = $preDeptId !== null
                    ? Department::query()->whereKey($preDeptId)->lockForUpdate()->first()
                    : null;

                $employee = Employee::whereKey($employee->id)->where('is_active', true)->lockForUpdate()->first();
                if (! $employee) {
                    throw new BusinessRuleArgumentException(__('ga.validation.employee_active'));
                }

                if ($employee->department_id !== null && (int) $employee->department_id !== (int) ($lockedDepartment?->id ?? 0)) {
                    throw ValidationException::withMessages([
                        'claim_type' => __('ga.advance.department_changed_retry'),
                    ]);
                }

                $requiresDeptHead = app(DeptHeadApprovalPolicyService::class)->requiresFor(
                    claimType: $claimType,
                    department: $lockedDepartment,
                    advanceClaimId: null,
                    fresh: true,
                );

                if ($requiresDeptHead) {
                    if ($lockedDepartment === null || ! $lockedDepartment->is_active || $lockedDepartment->head_employee_id === null) {
                        throw ValidationException::withMessages([
                            'claim_type' => __('ga.advance.dept_head_required'),
                        ]);
                    }

                    $lockedDepartment->load('head.user');
                    if (! $lockedDepartment->hasValidHead()) {
                        throw ValidationException::withMessages([
                            'claim_type' => __('ga.advance.dept_head_inactive'),
                        ]);
                    }

                    $isDeptHeadEscalated = (int) $lockedDepartment->head_employee_id === (int) $employee->id;
                }

                $pendingVoucher = ($requiresDeptHead || $requiresGa) && $issuesVoucherNow;
                $immediate = $issuesVoucherNow && ! $requiresDeptHead && ! $requiresGa;
                $bankAccount = $this->resolveActiveBankAccount($employee, $data['employee_bank_account_id'] ?? null);
                $suffix = $this->allocateClaimSuffix();
                $initialStatus = match (true) {
                    $requiresDeptHead => GaClaim::STATUS_PENDING_DEPT_HEAD,
                    $requiresGa => GaClaim::STATUS_PENDING_GA,
                    default => GaClaim::STATUS_SUBMITTED,
                };

                $resolvedUpdNpk = $isUpd
                    ? (filled($data['upd_npk'] ?? null) ? trim((string) $data['upd_npk']) : (filled($employee->npk) ? trim((string) $employee->npk) : null))
                    : null;

                $claim = GaClaim::create([
                    'claim_number' => 'CLM-'.$suffix,
                    'employee_id' => $employee->id,
                    'payee_user_id' => $employee->user_id,
                    'department_id' => $employee->department_id,
                    'employee_bank_account_id' => $bankAccount->id,
                    'claim_type' => $claimType,
                    'advance_category' => $claimType === GaClaim::TYPE_ADVANCE_PAYMENT ? $data['advance_category'] : null,
                    'company_branch' => $companyBranch,
                    'upd_period' => $isUpd ? trim((string) $data['upd_period']) : null,
                    'upd_npk' => $resolvedUpdNpk,
                    'claim_date' => $data['claim_date'],
                    'amount' => app(FinanceConfigurationGuard::class)->amount($data['amount'], 'ga_claim_max_amount', 'amount', '0.01'),
                    'description' => $data['description'] ?? null,
                    'status' => $initialStatus,
                    'dept_head_escalated' => $isDeptHeadEscalated,
                    'approved_bank_snapshot' => $pendingVoucher ? $bankAccount->bankDetails() : null,
                    'approved_bank_hash' => $pendingVoucher ? $bankAccount->bankFingerprint() : null,
                    'revision_number' => 1,
                    'submitted_by' => $actor->id,
                    'submitted_at' => BusinessTime::now(),
                ]);

                foreach ($supportingFiles as $supportingFile) {
                    $path = 'ga-claims/'.$claim->id.'/revisions/1/'.$supportingFile->hashName(); // biz-time:ignore storage path
                    $written[] = $path;
                    $stored = app(FileInspectionService::class)->storeUpload($supportingFile, 'ga', $path, 'supporting');
                    $claim->documents()->create([
                        'revision_number' => 1,
                        'document_type' => 'supporting',
                        'file_path' => $stored['file_path'],
                        'original_filename' => $stored['file_name'],
                        'mime_type' => $stored['file_type'],
                        'file_size' => $stored['file_size'],
                        'file_inspection_id' => $stored['file_inspection_id'],
                        'uploaded_by' => $actor->id,
                    ]);
                }

                if ($draft !== null) {
                    $locked = $drafts->lockForSubmit($draft);
                    $kept = $drafts->keptDocuments($locked, $keptDraftDocumentIds, 'supporting');
                    foreach ($kept as $doc) {
                        // Same path and inspection id: FileAccessGuard requires both to match.
                        $claim->documents()->create([
                            'revision_number' => 1,
                            'document_type' => 'supporting',
                            'file_path' => $doc->file_path,
                            'original_filename' => $doc->original_filename,
                            'mime_type' => $doc->mime_type,
                            'file_size' => $doc->file_size,
                            'file_inspection_id' => $doc->file_inspection_id,
                            'uploaded_by' => $doc->uploaded_by,
                        ]);
                    }
                    $orphanDraftFiles = $drafts->completeSubmit($locked, $kept->pluck('id')->map(fn ($id) => (int) $id)->all());
                }

                if ($claimType === GaClaim::TYPE_ENTERTAINMENT_SALES) {
                    app(GaEntertainmentDetailWriter::class)->replace($claim, (array) $data['entertainment_items'], $actor, $claim->description);
                } elseif ($isUpd) {
                    app(GaUpdItemWriter::class)->replace($claim, (array) $data['upd_items']);
                }

                // Keep TT-GA record for historical/reporting schema compatibility (no physical handover required)
                $claim->receipt()->create([
                    'receipt_number' => 'TT-GA-'.$suffix,
                    'issued_at' => BusinessTime::now(),
                ]);

                $claim->statusHistories()->create([
                    'from_status' => null,
                    'to_status' => $initialStatus,
                    'actor_id' => $actor->id,
                    'event' => 'submitted',
                    'notes' => match (true) {
                        $requiresDeptHead && $isDeptHeadEscalated => __('ga.history.advance_submitted_escalated', ['employee' => $employee->name]),
                        $requiresDeptHead => __('ga.history.advance_submitted_pending_dept_head', ['employee' => $employee->name]),
                        $requiresGa => __('ga.history.submitted_pending_ga', ['employee' => $employee->name]),
                        default => __('ga.history.submitted', ['employee' => $employee->name]),
                    },
                    'created_at' => BusinessTime::now(),
                ]);

                if ($pendingVoucher) {
                    $pendingVoucherModel = app(GaVerificationService::class)->issueApprovedClaimVoucher(
                        claim: $claim,
                        employee: $employee,
                        bankAccount: $bankAccount,
                        financeActor: $actor,
                        sourceDepartment: $selfService ? PaymentVoucher::DEPT_GA : PaymentVoucher::departmentForUser($actor),
                        initialStatus: PaymentVoucher::STATUS_PENDING_APPROVAL,
                        auditEvent: 'ga_claim_pending_voucher_issued',
                    );
                    $autoIssuedVoucherNumber = $pendingVoucherModel->voucher_number;
                } elseif ($immediate) {
                    $approved = app(GaVerificationService::class)->approveClaimLocked(
                        clm: $claim,
                        employee: $employee,
                        bankAccount: $bankAccount,
                        actor: $actor,
                        event: 'approved',
                        reason: $directToDrp ? __('ga.history.direct_drp_approved') : __('ga.history.auto_voucher'),
                        sourceDepartment: $selfService ? PaymentVoucher::DEPT_GA : PaymentVoucher::departmentForUser($actor),
                    );
                    $claim = $approved['claim'];
                    $autoIssuedVoucherNumber = $approved['voucher']->voucher_number;
                }

                return $claim->fresh(['paymentVoucher', 'employee.user', 'submitter', 'bankAccount', 'department.head.user']);
            });
        } catch (Throwable $e) {
            foreach ($written as $path) {
                Storage::disk('private')->delete($path);
            }
            throw $e;
        }

        $drafts->deleteFiles($orphanDraftFiles);

        if ($requiresDeptHead && $lockedDepartment instanceof Department) {
            $this->notifyDeptHeadPending($created, $lockedDepartment, $isDeptHeadEscalated, $actor);
        } elseif ($requiresGa) {
            $this->notifyGaPending($created);
        } elseif ($immediate && $autoIssuedVoucherNumber !== null) {
            $this->notifyClaimantApproved($created, $autoIssuedVoucherNumber);
            if (! $actor->isFinance() && ! $actor->isAdmin()) {
                $this->notifyFinanceDrpReady($created);
            }
        }

        return $created;
    }

    /**
     * Resubmit a claim that requested revision.
     */
    public function resubmitClaim(User $actor, GaClaim $claim, array $data, array $files = []): GaClaim
    {
        if (
            ! $actor->isAdmin()
            && ! $actor->isEmployee()
            && ! $actor->isPurchasing()
            && ! $actor->isFinance()
            && ! $actor->isGa()
        ) {
            throw new BusinessRuleArgumentException(__('ga.validation.resubmit_role'));
        }
        Gate::forUser($actor)->authorize('resubmit', $claim);

        $resubmitType = (string) ($data['claim_type'] ?? $claim->claim_type);
        $isResubmitEntertainment = $resubmitType === GaClaim::TYPE_ENTERTAINMENT_SALES;
        $isResubmitUpd = in_array($resubmitType, [GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES], true);
        if ($isResubmitEntertainment) {
            $data['entertainment_items'] = ClaimRules::normalizeEntertainmentItems(
                $data,
                isset($data['amount']) && is_scalar($data['amount']) ? (string) $data['amount'] : null
            );
            $computedAmount = ClaimRules::sumEntertainmentAmounts((array) $data['entertainment_items']);
            if ($computedAmount !== null) {
                $data['amount'] = $computedAmount;
            }
            if (! filled($data['claim_date'] ?? null)) {
                $data['claim_date'] = ClaimRules::earliestEntertainmentDate((array) $data['entertainment_items']) ?? BusinessTime::today()->toDateString();
            }
        } elseif ($isResubmitUpd) {
            $data['upd_items'] = ClaimRules::normalizeUpdItems($data);
            $computedAmount = ClaimRules::sumUpdAmounts((array) $data['upd_items']);
            if ($computedAmount !== null) {
                $data['amount'] = $computedAmount;
            }
            if (! filled($data['claim_date'] ?? null)) {
                $data['claim_date'] = ClaimRules::earliestUpdDate((array) $data['upd_items']) ?? BusinessTime::today()->toDateString();
            }
        }

        $supportingFiles = $this->uploadedFiles($files, 'supporting');
        $this->validateSubmission($data, $supportingFiles, isResubmit: true, hasExistingDocument: $claim->documents()->exists(), originalType: (string) $claim->claim_type);
        foreach ($supportingFiles as $supportingFile) {
            app(FileInspectionService::class)->inspectUpload($supportingFile, 'ga', 'supporting');
        }

        $written = [];

        try {
            return DB::transaction(function () use ($actor, $claim, $data, $isResubmitEntertainment, $isResubmitUpd, $supportingFiles, &$written) {
                // Canonical lock order: departments -> employees -> bank accounts -> ga_claims.
                $preDeptId = Employee::whereKey($claim->employee_id)->value('department_id');
                $lockedDepartment = $preDeptId !== null
                    ? Department::query()->whereKey($preDeptId)->lockForUpdate()->first()
                    : null;

                $employee = Employee::whereKey($claim->employee_id)->where('is_active', true)->lockForUpdate()->first();
                if (! $employee) {
                    throw new BusinessRuleArgumentException(__('ga.validation.employee_active'));
                }
                /** @var GaClaim $clm */
                $clm = GaClaim::where('id', $claim->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('resubmit', $clm);

                if ($clm->status !== GaClaim::STATUS_NEED_REVISION) {
                    throw new BusinessRuleException(__('ga.validation.resubmit_status', ['status' => $clm->status]));
                }

                $requiresDeptHead = app(DeptHeadApprovalPolicyService::class)->requiresFor(
                    claimType: (string) $data['claim_type'],
                    department: $lockedDepartment,
                    advanceClaimId: $clm->advance_claim_id,
                    fresh: true,
                );
                $isDeptHeadEscalated = false;
                if ($requiresDeptHead) {
                    if ($lockedDepartment === null || ! $lockedDepartment->is_active || $lockedDepartment->head_employee_id === null) {
                        throw ValidationException::withMessages([
                            'claim_type' => __('ga.advance.dept_head_required'),
                        ]);
                    }
                    $lockedDepartment->load('head.user');
                    if (! $lockedDepartment->hasValidHead()) {
                        throw ValidationException::withMessages([
                            'claim_type' => __('ga.advance.dept_head_inactive'),
                        ]);
                    }
                    $isDeptHeadEscalated = (int) $lockedDepartment->head_employee_id === (int) $employee->id;
                }

                $bankAccount = $this->resolveActiveBankAccount(
                    $employee,
                    $data['employee_bank_account_id'] ?? null,
                    $clm->employee_bank_account_id
                );

                $newRev = $clm->revision_number + 1;
                $amount = app(FinanceConfigurationGuard::class)->amount($data['amount'], 'ga_claim_max_amount', 'amount', '0.01');
                $requiresGa = GaClaim::requiresGaApproval((string) $data['claim_type'], $clm->advance_claim_id);
                $targetStatus = match (true) {
                    $requiresDeptHead => GaClaimStatus::PENDING_DEPT_HEAD,
                    $requiresGa => GaClaimStatus::PENDING_GA,
                    default => GaClaimStatus::SUBMITTED,
                };

                foreach ($supportingFiles as $supportingFile) {
                    $path = 'ga-claims/'.$clm->id.'/revisions/'.$newRev.'/'.$supportingFile->hashName(); // biz-time:ignore storage path
                    $written[] = $path;

                    $stored = app(FileInspectionService::class)->storeUpload($supportingFile, 'ga', $path, 'supporting');

                    $clm->documents()->create([
                        'revision_number' => $newRev,
                        'document_type' => 'supporting',
                        'file_path' => $stored['file_path'],
                        'original_filename' => $stored['file_name'],
                        'mime_type' => $stored['file_type'],
                        'file_size' => $stored['file_size'],
                        'file_inspection_id' => $stored['file_inspection_id'],
                        'uploaded_by' => $actor->id,
                    ]);
                }

                $attributes = [
                    'employee_bank_account_id' => $bankAccount->id,
                    'claim_type' => $data['claim_type'],
                    'claim_date' => $data['claim_date'],
                    'amount' => $amount,
                    'description' => $data['description'] ?? null,
                    'dept_head_escalated' => $isDeptHeadEscalated,
                    'revision_number' => $newRev,
                    'revision_reason' => null,
                    'submitted_at' => BusinessTime::now(),
                    'basic_verified_by' => null,
                    'basic_verified_at' => null,
                    'finance_verified_by' => null,
                    'finance_verified_at' => null,
                    'dept_head_approved_by' => null,
                    'dept_head_approved_at' => null,
                    'dept_head_rejected_by' => null,
                    'dept_head_rejected_at' => null,
                    'ga_approved_by' => null,
                    'ga_approved_at' => null,
                    'ga_rejected_by' => null,
                    'ga_rejected_at' => null,
                    'ga_edited_by' => null,
                    'ga_edited_at' => null,
                    'approved_bank_snapshot' => null,
                    'approved_bank_hash' => null,
                ];
                if ($isResubmitUpd) {
                    $attributes['upd_period'] = trim((string) $data['upd_period']);
                    $attributes['upd_npk'] = filled($data['upd_npk'] ?? null)
                        ? trim((string) $data['upd_npk'])
                        : (filled($employee->npk) ? trim((string) $employee->npk) : null);
                }

                $clm = app(GaClaimStateEngine::class)->transition(
                    model: $clm,
                    target: $targetStatus,
                    actor: $actor,
                    reason: __('ga.history.resubmitted', ['revision' => $newRev]),
                    metadata: [
                        'event' => 'resubmitted',
                        'from_status_override' => GaClaim::STATUS_NEED_REVISION,
                        'attributes' => $attributes,
                    ]
                );

                if ($isResubmitEntertainment) {
                    app(GaEntertainmentDetailWriter::class)->replace($clm, (array) $data['entertainment_items'], $actor, $clm->description);
                } elseif ($isResubmitUpd) {
                    app(GaUpdItemWriter::class)->replace($clm, (array) $data['upd_items']);
                }

                if ($requiresDeptHead && $lockedDepartment instanceof Department) {
                    DB::afterCommit(fn () => $this->notifyDeptHeadPending($clm->fresh(['employee.user']), $lockedDepartment, $isDeptHeadEscalated, $actor));
                } elseif ($requiresGa) {
                    DB::afterCommit(fn () => $this->notifyGaPending($clm->fresh(['employee.user'])));
                }

                return $clm->fresh();
            });
        } catch (Throwable $e) {
            foreach ($written as $path) {
                Storage::disk('private')->delete($path);
            }
            throw $e;
        }
    }

    /**
     * @param  list<UploadedFile>  $supportingFiles
     */
    private function validateSubmission(array $data, array $supportingFiles, bool $isResubmit = false, bool $hasExistingDocument = false, int $keptDocumentCount = 0, ?string $originalType = null): void
    {
        $type = $data['claim_type'] ?? null;
        $isEntertainment = $type === GaClaim::TYPE_ENTERTAINMENT_SALES;
        $isUpd = in_array($type, [GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES], true);
        if (! $isEntertainment && ! $isUpd) {
            app(FinanceConfigurationGuard::class)->amount($data['amount'] ?? null, 'ga_claim_max_amount', 'amount', '0.01');
        }
        $hasDocument = $supportingFiles !== [] || $keptDocumentCount > 0 || ($isResubmit && $hasExistingDocument);

        // Advance requests and nominative/UPD claims have their own flows; a revision cannot switch into or out of them.
        $allowedTypes = $isResubmit
            ? ($originalType !== null && GaClaim::issuesVoucherOnSubmit($originalType)
                ? [$originalType]
                : array_values(array_filter(GaClaim::CLAIM_TYPES, fn (string $t): bool => ! GaClaim::issuesVoucherOnSubmit($t) || $t === $originalType)))
            : GaClaim::CLAIM_TYPES;

        $rules = [
            'claim_type' => ['required', Rule::in($allowedTypes)],
            'company_branch' => ClaimRules::companyBranch(),
            'supporting' => ['nullable', 'array', 'max:'.(int) config('ga_claims.evidence_max_files', 5)],
            'supporting.*' => ['file', 'mimes:pdf,jpg,jpeg,png,xlsx,xls,doc,docx', 'max:10240'],
        ];
        if ($isEntertainment) {
            $rules += ClaimRules::entertainment();
        }
        if ($isUpd) {
            $rules += ClaimRules::upd();
        }
        if (! $isResubmit && $type === GaClaim::TYPE_ADVANCE_PAYMENT) {
            $rules += ClaimRules::advanceRequest();
        }

        Validator::make(
            [...$data, 'supporting' => $supportingFiles],
            $rules,
            ['supporting.required' => __('ga.validation.entertainment_supporting'), ...ClaimRules::messages()]
        )->validate();

        if ($isEntertainment) {
            $authoritative = ClaimRules::sumEntertainmentAmounts((array) ($data['entertainment_items'] ?? []));
            app(FinanceConfigurationGuard::class)->amount($authoritative, 'ga_claim_max_amount', 'amount', '0.01');
        }
        if ($isUpd) {
            $authoritative = ClaimRules::sumUpdAmounts((array) ($data['upd_items'] ?? []));
            app(FinanceConfigurationGuard::class)->amount($authoritative, 'ga_claim_max_amount', 'amount', '0.01');
        }
    }

    /**
     * @return list<UploadedFile>
     */
    private function uploadedFiles(array $files, string $field): array
    {
        $value = $files[$field] ?? ($field === 'supporting' ? ($files['attachment'] ?? null) : null);

        return array_values(array_filter(is_array($value) ? $value : [$value], fn ($file): bool => $file instanceof UploadedFile));
    }

    private function resolveActiveBankAccount(Employee $employee, mixed $requestedId, ?int $existingAccountId = null): EmployeeBankAccount
    {
        $hasRequested = $requestedId !== null && $requestedId !== '';

        if ($hasRequested) {
            $account = EmployeeBankAccount::whereKey((int) $requestedId)
                ->where('employee_id', $employee->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (! $account) {
                throw ValidationException::withMessages([
                    'employee_bank_account_id' => __('ga.validation.bank_account_invalid'),
                ]);
            }
        } elseif ($existingAccountId !== null) {
            $account = EmployeeBankAccount::whereKey($existingAccountId)
                ->where('employee_id', $employee->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (! $account) {
                throw ValidationException::withMessages([
                    'employee_bank_account_id' => __('ga.validation.bank_account_inactive'),
                ]);
            }
        } else {
            $account = $employee->primaryActiveBankAccount(lock: true);

            if (! $account) {
                throw ValidationException::withMessages([
                    'employee_bank_account_id' => __('ga.validation.no_active_bank_account'),
                ]);
            }
        }

        if (! $account->hasCompleteBankDetails()) {
            throw ValidationException::withMessages([
                'employee_bank_account_id' => __('finance_controls.bank_incomplete'),
            ]);
        }

        return $account;
    }

    public function notifyClaimantRevision(GaClaim $claim, string $reason): void
    {
        foreach ($this->claimNotificationRecipients($claim) as $recipient) {
            $url = $this->claimShowUrlFor($recipient, $claim);
            if ($url === null) {
                continue;
            }
            app(NotificationService::class)->send(
                recipients: $recipient,
                event: 'ga_claim.revision_requested',
                eventKey: 'ga-claim:revision:'.$claim->id.':'.$claim->revision_number.':'.$recipient->id,
                title: 'ga.notifications.revision_title',
                message: 'ga.notifications.revision_body',
                url: $url,
                icon: 'alert-triangle',
                data: ['category' => 'ga_claim', 'claim_id' => $claim->id],
                replace: ['number' => $claim->claim_number, 'reason' => $reason],
            );
        }
    }

    public function notifyClaimantApproved(GaClaim $claim, string $voucherNumber): void
    {
        foreach ($this->claimNotificationRecipients($claim) as $recipient) {
            $url = $this->claimShowUrlFor($recipient, $claim);
            if ($url === null) {
                continue;
            }
            app(NotificationService::class)->send(
                recipients: $recipient,
                event: 'ga_claim.approved',
                eventKey: 'ga-claim:approved:'.$claim->id.':'.$voucherNumber.':'.$recipient->id,
                title: 'ga.notifications.approved_title',
                message: 'ga.notifications.approved_body',
                url: $url,
                icon: 'check-circle',
                data: ['category' => 'ga_claim', 'claim_id' => $claim->id],
                replace: ['number' => $claim->claim_number, 'voucher' => $voucherNumber],
            );
        }
    }

    public function notifyDeptHeadPending(GaClaim $claim, Department $department, bool $escalated, User $submitter): void
    {
        if (! Route::has('dept-head.approvals.show')) {
            return;
        }

        $url = route('dept-head.approvals.show', $claim, absolute: false);
        $voucherNumber = (string) ($claim->paymentVoucher?->voucher_number ?? '-');
        $employeeName = (string) ($claim->employee?->name ?? '-');
        $departmentName = (string) ($department->name ?: ($claim->resolvedDepartmentName() ?? '-'));

        if (! $escalated) {
            $headUser = $department->head?->user;
            if (! $headUser instanceof User || ! $headUser->isAuthenticationEligible() || $headUser->isSupplier()) {
                return;
            }
            app(NotificationService::class)->send(
                recipients: $headUser,
                event: 'ga_claim.dept_head_pending',
                eventKey: 'ga-claim:dept-head-pending:'.$claim->id.':'.$headUser->id,
                title: 'ga.notifications.dept_head_pending_title',
                message: 'ga.notifications.dept_head_pending_body',
                url: $url,
                icon: 'user-check',
                data: ['category' => 'ga_claim', 'claim_id' => $claim->id, 'escalated' => false],
                replace: [
                    'number' => $claim->claim_number,
                    'voucher' => $voucherNumber,
                    'employee' => $employeeName,
                    'department' => $departmentName,
                ],
            );

            return;
        }

        $excludeUserIds = array_values(array_filter([
            (int) $submitter->id,
            $claim->employee?->user_id !== null ? (int) $claim->employee->user_id : null,
        ]));

        User::query()
            ->whereIn('role', ['finance', 'admin'])
            ->where('is_active', true)
            ->where('account_status', User::ACCOUNT_STATUS_ACTIVE)
            ->when($excludeUserIds !== [], fn ($q) => $q->whereNotIn('id', $excludeUserIds))
            ->each(function (User $recipient) use ($claim, $url, $voucherNumber, $employeeName, $departmentName): void {
                app(NotificationService::class)->send(
                    recipients: $recipient,
                    event: 'ga_claim.dept_head_pending',
                    eventKey: 'ga-claim:dept-head-escalated:'.$claim->id.':'.$recipient->id,
                    title: 'ga.notifications.dept_head_escalated_title',
                    message: 'ga.notifications.dept_head_escalated_body',
                    url: $url,
                    icon: 'shield-alert',
                    data: ['category' => 'ga_claim', 'claim_id' => $claim->id, 'escalated' => true],
                    replace: [
                        'number' => $claim->claim_number,
                        'voucher' => $voucherNumber,
                        'employee' => $employeeName,
                        'department' => $departmentName,
                    ],
                );
            });
    }

    public function notifyClaimantDeptHeadApproved(GaClaim $claim, string $voucherNumber, bool $escalated = false): void
    {
        foreach ($this->claimNotificationRecipients($claim) as $recipient) {
            $url = $this->claimShowUrlFor($recipient, $claim);
            if ($url === null) {
                continue;
            }
            app(NotificationService::class)->send(
                recipients: $recipient,
                event: 'ga_claim.approved',
                eventKey: 'ga-claim:dept-head-approved:'.$claim->id.':'.$voucherNumber.':'.$recipient->id,
                title: 'ga.notifications.dept_head_approved_title',
                message: $escalated ? 'ga.notifications.dept_head_escalated_approved_body' : 'ga.notifications.dept_head_approved_body',
                url: $url,
                icon: 'check-circle',
                data: ['category' => 'ga_claim', 'claim_id' => $claim->id, 'escalated' => $escalated],
                replace: [
                    'number' => $claim->claim_number,
                    'voucher' => $voucherNumber,
                    'approver' => (string) ($claim->deptHeadApprover?->name ?? '-'),
                ],
            );
        }
    }

    public function notifyClaimantDeptHeadRejected(GaClaim $claim, string $voucherNumber, string $reason): void
    {
        foreach ($this->claimNotificationRecipients($claim) as $recipient) {
            $url = $this->claimShowUrlFor($recipient, $claim);
            if ($url === null) {
                continue;
            }
            app(NotificationService::class)->send(
                recipients: $recipient,
                event: 'ga_claim.dept_head_rejected',
                eventKey: 'ga-claim:dept-head-rejected:'.$claim->id.':'.$recipient->id,
                title: 'ga.notifications.dept_head_rejected_title',
                message: 'ga.notifications.dept_head_rejected_body',
                url: $url,
                icon: 'x-circle',
                data: ['category' => 'ga_claim', 'claim_id' => $claim->id],
                replace: [
                    'number' => $claim->claim_number,
                    'voucher' => $voucherNumber,
                    'reason' => $reason,
                ],
            );
        }
    }

    /**
     * Tell active GA users (except the payee, who may not decide their own claim) that a
     * claim or an Entertainment advance settlement waits for GA approval.
     */
    public function notifyGaPending(GaClaim $claim, bool $settlement = false, int $revision = 1): void
    {
        if (! Route::has('ga.approvals.show')) {
            return;
        }

        $claim->loadMissing('employee');
        $url = route('ga.approvals.show', $claim, absolute: false);
        $payeeUserId = $claim->employee?->user_id;
        $replace = [
            'number' => (string) $claim->claim_number,
            'type' => $claim->typeDisplay(),
            'employee' => (string) ($claim->employee?->name ?? '-'),
        ];

        User::query()
            ->where('role', 'ga')
            ->where('is_active', true)
            ->where('account_status', User::ACCOUNT_STATUS_ACTIVE)
            ->when($payeeUserId !== null, fn ($q) => $q->where('id', '!=', (int) $payeeUserId))
            ->each(function (User $recipient) use ($claim, $url, $replace, $settlement, $revision): void {
                app(NotificationService::class)->send(
                    recipients: $recipient,
                    event: $settlement ? 'ga_claim.ga_settlement_pending' : 'ga_claim.ga_pending',
                    eventKey: ($settlement ? 'ga-claim:ga-settlement-pending:' : 'ga-claim:ga-pending:').$claim->id.':'.$revision.':'.$recipient->id,
                    title: $settlement ? 'ga.notifications.ga_settlement_pending_title' : 'ga.notifications.ga_pending_title',
                    message: $settlement ? 'ga.notifications.ga_settlement_pending_body' : 'ga.notifications.ga_pending_body',
                    url: $url,
                    icon: 'clipboard-check',
                    data: ['category' => 'ga_claim', 'claim_id' => $claim->id],
                    replace: $replace,
                );
            });
    }

    public function notifyClaimantGaApproved(GaClaim $claim): void
    {
        $readyToPay = $claim->isReadyToPay();
        foreach ($this->claimNotificationRecipients($claim) as $recipient) {
            $url = $this->claimShowUrlFor($recipient, $claim);
            if ($url === null) {
                continue;
            }
            app(NotificationService::class)->send(
                recipients: $recipient,
                event: 'ga_claim.ga_approved',
                eventKey: 'ga-claim:ga-approved:'.$claim->id.':'.$claim->revision_number.':'.$recipient->id,
                title: 'ga.notifications.ga_approved_title',
                message: $readyToPay ? 'ga.notifications.ga_approved_voucher_body' : 'ga.notifications.ga_approved_finance_body',
                url: $url,
                icon: 'check-circle',
                data: ['category' => 'ga_claim', 'claim_id' => $claim->id],
                replace: [
                    'number' => (string) $claim->claim_number,
                    'voucher' => (string) ($claim->paymentVoucher?->voucher_number ?? '-'),
                ],
            );
        }
    }

    public function notifyClaimantGaRejected(GaClaim $claim, string $reason): void
    {
        foreach ($this->claimNotificationRecipients($claim) as $recipient) {
            $url = $this->claimShowUrlFor($recipient, $claim);
            if ($url === null) {
                continue;
            }
            app(NotificationService::class)->send(
                recipients: $recipient,
                event: 'ga_claim.ga_rejected',
                eventKey: 'ga-claim:ga-rejected:'.$claim->id.':'.$recipient->id,
                title: 'ga.notifications.ga_rejected_title',
                message: 'ga.notifications.ga_rejected_body',
                url: $url,
                icon: 'x-circle',
                data: ['category' => 'ga_claim', 'claim_id' => $claim->id],
                replace: ['number' => (string) $claim->claim_number, 'reason' => $reason],
            );
        }
    }

    /**
     * K14: tell active Finance users that a claim with an issued voucher is waiting in DRP Claim.
     */
    public function notifyFinanceDrpReady(GaClaim $claim): void
    {
        if (! Route::has('finance.ga-claims.show')) {
            return;
        }
        $url = route('finance.ga-claims.show', $claim, absolute: false);
        User::query()->where('role', 'finance')->where('is_active', true)->each(function (User $finance) use ($claim, $url): void {
            app(NotificationService::class)->send(
                recipients: $finance,
                event: 'ga_claim.drp_ready',
                eventKey: 'ga-claim:drp-ready:'.$claim->id.':'.$finance->id,
                title: 'ga.notifications.drp_ready_title',
                message: 'ga.notifications.drp_ready_body',
                url: $url,
                icon: 'send',
                data: ['category' => 'ga_claim', 'claim_id' => $claim->id],
                replace: ['number' => $claim->claim_number, 'type' => $claim->typeDisplay(), 'voucher' => (string) $claim->paymentVoucher?->voucher_number],
            );
        });
    }

    /**
     * Allocate the next CLM/TT-GA suffix (YYYY-NNNNN). Must run inside a transaction.
     */
    public function allocateClaimSuffix(): string
    {
        $year = BusinessTime::now()->year;
        DB::table('local_invoice_sequences')->insertOrIgnore(['year' => $year, 'last_number' => 0]);
        $seq = DB::table('local_invoice_sequences')->where('year', $year)->lockForUpdate()->first();
        $num = $seq->last_number + 1;
        DB::table('local_invoice_sequences')->where('year', $year)->update(['last_number' => $num]);

        return $year.'-'.str_pad((string) $num, 5, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, string>  $replace
     */
    public function notifyClaimantEvent(GaClaim $claim, string $event, string $eventKey, string $title, string $message, array $replace, string $icon = 'info'): void
    {
        foreach ($this->claimNotificationRecipients($claim) as $recipient) {
            $url = $this->claimShowUrlFor($recipient, $claim);
            if ($url === null) {
                continue;
            }
            app(NotificationService::class)->send(
                recipients: $recipient,
                event: $event,
                eventKey: $eventKey.':'.$recipient->id,
                title: $title,
                message: $message,
                url: $url,
                icon: $icon,
                data: ['category' => 'ga_claim', 'claim_id' => $claim->id],
                replace: $replace,
            );
        }
    }

    /** In-app notice that an Advance Payment was transferred, so its settlement is now due (monitoring decision M5). */
    public function notifyAdvanceDisbursed(GaClaim $claim, string $transferDate): void
    {
        $this->notifyClaimantEvent(
            $claim,
            'ga_claim.advance_disbursed',
            'ga-claim:advance-disbursed:'.$claim->id,
            'ga.notifications.advance_disbursed_title',
            'ga.notifications.advance_disbursed_body',
            ['number' => (string) $claim->claim_number, 'date' => BusinessTime::parseDate($transferDate)->format('d/m/Y')],
            'wallet',
        );
    }

    /** The single reminder for an open Advance Payment past the alert threshold; SlaWatchdogService dedupes it. */
    public function notifyAdvanceSettlementReminder(GaClaim $claim): void
    {
        $this->notifyClaimantEvent(
            $claim,
            'ga_claim.advance_settlement_reminder',
            'ga-claim:advance-reminder:'.$claim->id,
            'ga.notifications.advance_reminder_title',
            'ga.notifications.advance_reminder_body',
            [
                'number' => (string) $claim->claim_number,
                'date' => $claim->disbursedOn()?->format('d/m/Y') ?? '-',
                'days' => (string) GaClaim::advanceSettlementAlertDays(),
            ],
            'alarm-clock',
        );
    }

    public function notifyClaimantCancelled(GaClaim $claim, string $reason): void
    {
        foreach ($this->claimNotificationRecipients($claim) as $recipient) {
            $url = $this->claimShowUrlFor($recipient, $claim);
            if ($url === null) {
                continue;
            }
            app(NotificationService::class)->send(
                recipients: $recipient,
                event: 'ga_claim.cancelled',
                eventKey: 'ga-claim:cancelled:'.$claim->id.':'.$recipient->id,
                title: 'ga.notifications.cancelled_title',
                message: 'ga.notifications.cancelled_body',
                url: $url,
                icon: 'ban',
                data: ['category' => 'ga_claim', 'claim_id' => $claim->id],
                replace: ['number' => $claim->claim_number, 'reason' => $reason],
            );
        }
    }

    /**
     * @return list<User>
     */
    private function claimNotificationRecipients(GaClaim $claim): array
    {
        $claim->loadMissing(['employee.user', 'submitter']);
        $candidates = [];

        if ($claim->employee?->user instanceof User && $claim->employee->user->is_active) {
            $candidates[$claim->employee->user->id] = $claim->employee->user;
        }
        if ($claim->submitter instanceof User && $claim->submitter->is_active) {
            $candidates[$claim->submitter->id] = $claim->submitter;
        }

        return array_values($candidates);
    }

    private function claimShowUrlFor(User $user, GaClaim $claim): ?string
    {
        $routeName = match ($user->role) {
            'employee' => 'employee.claims.show',
            'purchasing' => 'purchasing.payment-vouchers.claims.show',
            'ga' => 'ga.payment-vouchers.claims.show',
            'finance', 'admin' => 'finance.ga-claims.show',
            default => null,
        };

        if ($routeName === null || ! Route::has($routeName)) {
            return null;
        }

        return route($routeName, $claim, absolute: false);
    }
}

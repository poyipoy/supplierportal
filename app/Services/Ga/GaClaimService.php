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
                && ! $actor->isQc()
                && ! $actor->isEmployee()
            )
        ) {
            throw new BusinessRuleArgumentException(__('ga.validation.submit_role'));
        }

        if ($directToDrp && ! $actor->isFinance() && ! $actor->isPurchasing() && ! $actor->isGa() && ! $actor->isAdmin()) {
            throw new BusinessRuleArgumentException(__('ga.validation.submit_role'));
        }

        if ($actor->isEmployee() || $actor->isQc()) {
            $employee = Employee::where('user_id', $actor->id)->where('is_active', true)->first();
        } else {
            $employee = Employee::where('id', $data['employee_id'] ?? null)->where('is_active', true)->first();
        }

        if (! $employee) {
            throw new BusinessRuleArgumentException(__('ga.validation.employee_active'));
        }

        $drafts = app(FormDraftService::class);
        $supportingFiles = $this->uploadedFiles($files, 'supporting');
        $keptDraftCount = $draft !== null ? $drafts->keptDocuments($draft->loadMissing('documents'), $keptDraftDocumentIds, 'supporting')->count() : 0;
        $this->validateSubmission($data, $supportingFiles, keptDocumentCount: $keptDraftCount);
        foreach ($supportingFiles as $supportingFile) {
            app(FileInspectionService::class)->inspectUpload($supportingFile, 'ga', 'supporting');
        }

        $claimType = (string) $data['claim_type'];
        $selfService = $actor->isEmployee() || $actor->isQc();
        $requiresDeptHead = GaClaim::requiresDeptHeadApproval($claimType);
        $immediate = ! $requiresDeptHead && ($directToDrp || GaClaim::issuesVoucherOnSubmit($claimType));
        $written = [];
        $orphanDraftFiles = [];
        $autoIssuedVoucherNumber = null;
        $lockedDepartment = null;
        $isDeptHeadEscalated = false;

        try {
            $created = DB::transaction(function () use ($actor, $employee, $data, $claimType, $supportingFiles, $directToDrp, $requiresDeptHead, $immediate, $selfService, $draft, $keptDraftDocumentIds, $drafts, &$written, &$orphanDraftFiles, &$autoIssuedVoucherNumber, &$lockedDepartment, &$isDeptHeadEscalated) {
                // Canonical lock order: departments -> employees -> bank accounts -> ga_claims -> settlements -> payment_vouchers -> form_drafts.
                if ($requiresDeptHead) {
                    $preDeptId = Employee::whereKey($employee->id)->value('department_id');
                    $lockedDepartment = $preDeptId !== null
                        ? Department::query()->whereKey($preDeptId)->lockForUpdate()->first()
                        : null;
                }

                $employee = Employee::whereKey($employee->id)->where('is_active', true)->lockForUpdate()->first();
                if (! $employee) {
                    throw new BusinessRuleArgumentException(__('ga.validation.employee_active'));
                }

                if ($requiresDeptHead) {
                    if ((int) ($employee->department_id ?? 0) !== (int) ($lockedDepartment?->id ?? 0)) {
                        throw ValidationException::withMessages([
                            'claim_type' => __('ga.advance.department_changed_retry'),
                        ]);
                    }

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

                if ($claimType === GaClaim::TYPE_ADVANCE_PAYMENT && GaClaim::openAdvanceRequestsFor($employee->id)->exists()) {
                    throw new BusinessRuleException(__('ga.advance.open_exists'));
                }
                $bankAccount = $this->resolveActiveBankAccount($employee, $data['employee_bank_account_id'] ?? null);
                $suffix = $this->allocateClaimSuffix();
                $initialStatus = $requiresDeptHead ? GaClaim::STATUS_PENDING_DEPT_HEAD : GaClaim::STATUS_SUBMITTED;

                $claim = GaClaim::create([
                    'claim_number' => 'CLM-'.$suffix,
                    'employee_id' => $employee->id,
                    'department_id' => $employee->department_id,
                    'employee_bank_account_id' => $bankAccount->id,
                    'claim_type' => $claimType,
                    'advance_category' => $claimType === GaClaim::TYPE_ADVANCE_PAYMENT ? $data['advance_category'] : null,
                    'claim_date' => $data['claim_date'],
                    'amount' => app(FinanceConfigurationGuard::class)->amount($data['amount'], 'ga_claim_max_amount', 'amount', '0.01'),
                    'description' => $data['description'] ?? null,
                    'status' => $initialStatus,
                    'dept_head_escalated' => $isDeptHeadEscalated,
                    'approved_bank_snapshot' => $requiresDeptHead ? $bankAccount->bankDetails() : null,
                    'approved_bank_hash' => $requiresDeptHead ? $bankAccount->bankFingerprint() : null,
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
                    app(GaEntertainmentDetailWriter::class)->replace($claim, (array) $data['entertainment'], $data['relations'] ?? [], $actor);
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
                    'notes' => $requiresDeptHead
                        ? ($isDeptHeadEscalated
                            ? __('ga.history.advance_submitted_escalated', ['employee' => $employee->name])
                            : __('ga.history.advance_submitted_pending_dept_head', ['employee' => $employee->name]))
                        : __('ga.history.submitted', ['employee' => $employee->name]),
                    'created_at' => BusinessTime::now(),
                ]);

                if ($requiresDeptHead) {
                    $pendingVoucher = app(GaVerificationService::class)->issueApprovedClaimVoucher(
                        claim: $claim,
                        employee: $employee,
                        bankAccount: $bankAccount,
                        financeActor: $actor,
                        sourceDepartment: $selfService ? PaymentVoucher::DEPT_GA : PaymentVoucher::departmentForUser($actor),
                        initialStatus: PaymentVoucher::STATUS_PENDING_APPROVAL,
                        auditEvent: 'ga_claim_pending_voucher_issued',
                    );
                    $autoIssuedVoucherNumber = $pendingVoucher->voucher_number;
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
            && ! $actor->isQc()
            && ! $actor->isPurchasing()
            && ! $actor->isFinance()
            && ! $actor->isGa()
        ) {
            throw new BusinessRuleArgumentException(__('ga.validation.resubmit_role'));
        }
        Gate::forUser($actor)->authorize('resubmit', $claim);

        $supportingFiles = $this->uploadedFiles($files, 'supporting');
        $this->validateSubmission($data, $supportingFiles, isResubmit: true, hasExistingDocument: $claim->documents()->exists(), originalType: (string) $claim->claim_type);
        foreach ($supportingFiles as $supportingFile) {
            app(FileInspectionService::class)->inspectUpload($supportingFile, 'ga', 'supporting');
        }

        $written = [];

        try {
            return DB::transaction(function () use ($actor, $claim, $data, $supportingFiles, &$written) {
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

                $bankAccount = $this->resolveActiveBankAccount(
                    $employee,
                    $data['employee_bank_account_id'] ?? null,
                    $clm->employee_bank_account_id
                );

                $newRev = $clm->revision_number + 1;
                $amount = app(FinanceConfigurationGuard::class)->amount($data['amount'], 'ga_claim_max_amount', 'amount', '0.01');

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

                $clm = app(GaClaimStateEngine::class)->transition(
                    model: $clm,
                    target: GaClaimStatus::SUBMITTED,
                    actor: $actor,
                    reason: __('ga.history.resubmitted', ['revision' => $newRev]),
                    metadata: [
                        'event' => 'resubmitted',
                        'from_status_override' => GaClaim::STATUS_NEED_REVISION,
                        'attributes' => [
                            'employee_bank_account_id' => $bankAccount->id,
                            'claim_type' => $data['claim_type'],
                            'claim_date' => $data['claim_date'],
                            'amount' => $amount,
                            'description' => $data['description'] ?? null,
                            'revision_number' => $newRev,
                            'revision_reason' => null,
                            'submitted_at' => BusinessTime::now(),
                            'basic_verified_by' => null,
                            'basic_verified_at' => null,
                            'finance_verified_by' => null,
                            'finance_verified_at' => null,
                            'approved_bank_snapshot' => null,
                            'approved_bank_hash' => null,
                        ],
                    ]
                );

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
        app(FinanceConfigurationGuard::class)->amount($data['amount'] ?? null, 'ga_claim_max_amount', 'amount', '0.01');
        $type = $data['claim_type'] ?? null;
        $isEntertainment = $type === GaClaim::TYPE_ENTERTAINMENT_SALES;
        $hasDocument = $supportingFiles !== [] || $keptDocumentCount > 0 || ($isResubmit && $hasExistingDocument);

        // Advance requests and nominative claims have their own flows; a revision cannot switch into them.
        $allowedTypes = $isResubmit
            ? array_values(array_filter(GaClaim::CLAIM_TYPES, fn (string $t): bool => ! GaClaim::issuesVoucherOnSubmit($t) || $t === $originalType))
            : GaClaim::CLAIM_TYPES;

        $rules = [
            'claim_type' => ['required', Rule::in($allowedTypes)],
            'supporting' => [Rule::requiredIf($isEntertainment && ! $hasDocument), 'array', 'max:'.(int) config('ga_claims.evidence_max_files', 5)],
            'supporting.*' => ['file', 'mimes:pdf,jpg,jpeg,png,xlsx,xls,doc,docx', 'max:10240'],
        ];
        if (! $isResubmit && $isEntertainment) {
            $rules += ClaimRules::entertainment();
        }
        if (! $isResubmit && $type === GaClaim::TYPE_ADVANCE_PAYMENT) {
            $rules += ClaimRules::advanceRequest();
        }

        Validator::make(
            [...$data, 'supporting' => $supportingFiles],
            $rules,
            ['supporting.required' => __('ga.validation.entertainment_supporting'), ...ClaimRules::messages()]
        )->validate();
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
            'qc' => 'qc.claims.show',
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

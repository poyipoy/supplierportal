<?php

namespace App\Services\Payment;

use App\Exceptions\BusinessRuleArgumentException;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\FormDraft;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherDocument;
use App\Models\User;
use App\Services\Drafts\FormDraftService;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\Ga\DeptHeadApprovalPolicyService;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Support\BankList;
use App\Support\BusinessTime;
use App\Support\FinanceConfigurationGuard;
use App\Support\Money;
use App\Support\Pdf\FormDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class ManualPaymentVoucherService
{
    public function __construct(
        private PaymentVoucherService $numbers,
        private LocalFinanceAuditService $audit,
        private FileInspectionService $files,
    ) {}

    /**
     * Issue a standalone FINAL payment voucher atomically (Supplier or Manual payee, Bank Transfer only).
     *
     * @param  array<string, mixed>  $data
     */
    /**
     * @param  UploadedFile|list<UploadedFile>|null  $supportingFile
     * @param  list<string>  $keptDraftDocumentIds
     */
    public function issue(User $actor, array $data, UploadedFile|array|null $supportingFile = null, ?FormDraft $draft = null, array $keptDraftDocumentIds = []): PaymentVoucher
    {
        if (! $actor->is_active || (! $actor->isFinance() && ! $actor->isPurchasing() && ! $actor->isGa() && ! $actor->isAdmin())) {
            throw new BusinessRuleArgumentException(__('payment_voucher.validation.role'));
        }

        $payeeType = (string) ($data['payee_type'] ?? '');
        if ($payeeType === PaymentVoucher::PAYEE_EMPLOYEE) {
            throw ValidationException::withMessages([
                'payee_type' => __('payment_voucher.validation.employee_uses_ga_claim'),
            ]);
        }

        $rawBranch = isset($data['company_branch']) && is_scalar($data['company_branch'])
            ? trim((string) $data['company_branch'])
            : '';
        if ($rawBranch !== '' && ! in_array($rawBranch, FormDocument::branchKeys(), true)) {
            throw ValidationException::withMessages([
                'company_branch' => __('payment_voucher.validation.invalid_branch'),
            ]);
        }
        $companyBranch = $rawBranch !== '' ? $rawBranch : FormDocument::defaultBranch();

        $method = (string) ($data['payment_method'] ?? PaymentVoucher::METHOD_BANK);
        if ($method !== PaymentVoucher::METHOD_BANK) {
            throw ValidationException::withMessages([
                'payment_method' => __('payment_voucher.validation.bank_only'),
            ]);
        }

        $dpp = Money::normalize($data['dpp_amount'] ?? '0');
        $ppn = Money::normalize($data['ppn_amount'] ?? '0');
        $pph = Money::normalize($data['pph_amount'] ?? '0');
        $bankFee = app(FinanceConfigurationGuard::class)->amount(
            $data['bank_fee'] ?? '0',
            'bank_fee_max_amount',
            'bank_fee',
            '0.00'
        );

        if (Money::compare($dpp, '0.01') < 0) {
            throw ValidationException::withMessages([
                'dpp_amount' => __('payment_voucher.validation.amount_positive'),
            ]);
        }

        $net = Money::subtract(
            Money::subtract(Money::add($dpp, $ppn), $pph),
            $bankFee
        );

        if (Money::compare($net, '0.01') < 0) {
            throw ValidationException::withMessages([
                'dpp_amount' => __('payment_voucher.validation.net_positive'),
            ]);
        }

        $supplierId = null;

        if ($payeeType === PaymentVoucher::PAYEE_SUPPLIER) {
            $hash = (string) ($data['payee_supplier_hash'] ?? '');
            if ($hash === '' || ctype_digit($hash)) {
                throw ValidationException::withMessages([
                    'payee_supplier_hash' => __('payment_voucher.validation.supplier_invalid'),
                ]);
            }
            $supplier = (new User)->resolveRouteBinding($hash);
            if (! $supplier instanceof User) {
                throw ValidationException::withMessages([
                    'payee_supplier_hash' => __('payment_voucher.validation.supplier_invalid'),
                ]);
            }
            $supplierId = $supplier->id;
        }

        $supportingFiles = array_values(array_filter(is_array($supportingFile) ? $supportingFile : [$supportingFile], fn ($file): bool => $file instanceof UploadedFile));
        foreach ($supportingFiles as $file) {
            $this->files->inspectUpload($file, 'payment_voucher', 'supporting');
        }
        $orphanDraftFiles = [];

        $written = [];

        try {
            $issued = DB::transaction(function () use (
                $actor,
                $data,
                $companyBranch,
                $payeeType,
                $supplierId,
                $dpp,
                $ppn,
                $pph,
                $bankFee,
                $net,
                $supportingFiles,
                $draft,
                $keptDraftDocumentIds,
                &$orphanDraftFiles,
                &$written
            ): PaymentVoucher {
                $payee = $this->resolveLockedPayee($payeeType, $supplierId, $data);

                $voucherNumber = $this->numbers->nextVoucherNumber();
                $terbilang = $this->numbers->terbilangFromDecimal($net);

                $voucher = PaymentVoucher::create([
                    'voucher_number' => $voucherNumber,
                    'voucher_date' => $data['voucher_date'],
                    'source_department' => PaymentVoucher::departmentForUser($actor),
                    'company_branch' => $companyBranch,
                    'status' => PaymentVoucher::STATUS_FINAL,
                    'payment_method' => PaymentVoucher::METHOD_BANK,
                    'payee_type' => $payeeType,
                    'payee_supplier_id' => $payee['supplier_id'],
                    'payee_employee_id' => null,
                    'payee_department_id' => null,
                    'ga_claim_id' => null,
                    'payee_name_snapshot' => $payee['name'],
                    'payee_department_snapshot' => $payee['department'],
                    'bank_name_snapshot' => $payee['bank_name'],
                    'bank_account_snapshot' => $payee['account_number'],
                    'bank_account_holder_snapshot' => $payee['account_holder_name'],
                    'npwp_snapshot' => $payee['npwp'],
                    'reference_number' => filled($data['reference_number'] ?? null)
                        ? trim((string) $data['reference_number'])
                        : null,
                    'description' => trim((string) $data['description']),
                    'notes' => filled($data['notes'] ?? null)
                        ? trim((string) $data['notes'])
                        : null,
                    'dpp_amount' => $dpp,
                    'ppn_amount' => $ppn,
                    'pph_amount' => $pph,
                    'bank_fee' => $bankFee,
                    'net_amount' => $net,
                    'terbilang_snapshot' => $terbilang,
                    'created_by' => $actor->id,
                    'issued_at' => BusinessTime::now(),
                ]);

                foreach ($supportingFiles as $supportingFile) {
                    $path = 'payment-vouchers/'.$voucher->id.'/'.$supportingFile->hashName(); // biz-time:ignore storage path
                    $written[] = $path;

                    $stored = $this->files->storeUpload($supportingFile, 'payment_voucher', $path, 'supporting');

                    PaymentVoucherDocument::create([
                        'payment_voucher_id' => $voucher->id,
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
                    $drafts = app(FormDraftService::class);
                    $locked = $drafts->lockForSubmit($draft);
                    $kept = $drafts->keptDocuments($locked, $keptDraftDocumentIds, 'supporting');
                    foreach ($kept as $doc) {
                        // Same path and inspection id: FileAccessGuard requires both to match.
                        PaymentVoucherDocument::create([
                            'payment_voucher_id' => $voucher->id,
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
                $fresh = $voucher->fresh(['documents', 'creator']);
                $this->audit->record($voucher, 'manual_voucher_issued', $actor, null, $fresh->toArray());

                return $fresh;
            });
        } catch (Throwable $e) {
            foreach ($written as $path) {
                Storage::disk('private')->delete($path);
            }

            throw $e;
        }

        app(FormDraftService::class)->deleteFiles($orphanDraftFiles);

        return $issued;
    }

    /**
     * Void an issued FINAL payment voucher inside a row-locked transaction.
     */
    public function void(PaymentVoucher $voucher, User $actor, string $reason): PaymentVoucher
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'void_reason' => __('payment_voucher.validation.void_reason'),
            ]);
        }

        return DB::transaction(function () use ($voucher, $actor, $cleanReason): PaymentVoucher {
            /** @var PaymentVoucher $locked */
            $locked = PaymentVoucher::whereKey($voucher->id)->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('void', $locked);

            if (! $locked->isFinal()) {
                throw ValidationException::withMessages([
                    'void_reason' => __('payment_voucher.validation.void_status'),
                ]);
            }

            $before = $locked->only(['status', 'voided_by', 'voided_at', 'void_reason']);

            $locked->update([
                'status' => PaymentVoucher::STATUS_CANCELLED,
                'voided_by' => $actor->id,
                'voided_at' => BusinessTime::now(),
                'void_reason' => $cleanReason,
            ]);

            $after = $locked->only(array_keys($before));
            $this->audit->record($locked, 'manual_voucher_voided', $actor, $before, $after);

            return $locked->fresh(['documents', 'creator', 'voider']);
        });
    }

    /**
     * Build searchable-select data and prefill state for the unified create form.
     *
     * @return array<string, mixed>
     */
    public function formOptions(?PaymentVoucher $duplicate = null, ?User $actor = null): array
    {
        $suppliers = User::query()
            ->where('role', 'supplier')
            ->where('account_status', User::ACCOUNT_STATUS_ACTIVE)
            ->where('is_active', true)
            ->whereHas('supplierScopes')
            ->with(['supplier', 'activeSupplierBankAccount', 'supplierScopes'])
            ->orderBy('name')
            ->get();

        $maskSupplierSensitive = $actor !== null && ! $actor->isFinance() && ! $actor->isAdmin();
        $supplierOptions = [];
        $supplierMap = [];

        foreach ($suppliers as $user) {
            $profile = $user->supplier;
            $verifiedBank = $user->activeSupplierBankAccount;
            $scopes = $user->supplierScopes->pluck('scope')->map(fn ($s) => strtoupper((string) $s))->implode('/');
            $displayName = $profile?->company_name ?: $user->name;
            $displayAccountNumber = $verifiedBank
                ? ($maskSupplierSensitive ? $verifiedBank->maskedAccountNumber() : $verifiedBank->account_number)
                : null;
            $displayNpwp = $maskSupplierSensitive
                ? $this->maskNpwp($profile?->npwp)
                : ($profile?->npwp ?: '-');

            $sublabelParts = array_filter([
                $scopes !== '' ? $scopes : null,
                $verifiedBank
                    ? $verifiedBank->bank_name.' · '.$displayAccountNumber
                    : __('payment_voucher.labels.no_verified_bank'),
            ]);

            $supplierOptions[] = [
                'value' => $user->hash,
                'label' => $displayName,
                'sublabel' => implode(' · ', $sublabelParts),
                'badge' => $verifiedBank ? __('payment_voucher.labels.verified_bank') : __('payment_voucher.labels.no_verified_bank_short'),
                'badgeTone' => $verifiedBank ? 'info' : 'warning',
                'searchKeywords' => strtolower(implode(' ', array_filter([
                    $displayName,
                    $user->name,
                    $maskSupplierSensitive ? null : $profile?->npwp,
                    $verifiedBank?->bank_name,
                    $maskSupplierSensitive ? null : $verifiedBank?->account_number,
                    $verifiedBank?->account_holder_name,
                    $scopes,
                ]))),
            ];

            $supplierMap[$user->hash] = [
                'name' => $displayName,
                'npwp' => $displayNpwp,
                'has_verified_bank' => $verifiedBank !== null,
                'bank_name' => $verifiedBank?->bank_name,
                'account_number' => $displayAccountNumber,
                'account_holder_name' => $verifiedBank?->account_holder_name,
            ];
        }

        $maskEmployeeBank = $actor !== null && ! $actor->isFinance() && ! $actor->isGa() && ! $actor->isAdmin();
        $employees = Employee::active()
            ->with(['activeBankAccounts', 'departmentRef.head.user'])
            ->orderBy('name')
            ->get();
        $employeeIds = $employees->pluck('id')->all();
        $openAdvancesByEmployee = $employeeIds === []
            ? collect()
            : GaClaim::query()
                ->openAdvanceRequests()
                ->whereIn('employee_id', $employeeIds)
                ->orderByDesc('id')
                ->get(['id', 'employee_id', 'claim_number'])
                ->groupBy('employee_id');
        $employeeOptions = [];
        $employeeMap = [];

        foreach ($employees as $emp) {
            $activeBanks = $emp->activeBankAccounts;
            $primary = $activeBanks->first();
            $primaryBankName = $primary?->bank_name ?? $emp->bank_name;
            $primaryAccountNumber = $primary
                ? ($maskEmployeeBank ? $primary->maskedAccountNumber() : $primary->account_number)
                : ($maskEmployeeBank ? $emp->maskedAccountNumber() : $emp->account_number);
            $primaryHolder = $primary?->account_holder_name ?? $emp->account_holder_name;

            $accountDetail = __('finance.drp_ui.bank_details', [
                'bank' => $primaryBankName,
                'account' => $primaryAccountNumber,
                'holder' => $primaryHolder,
            ]);
            if ($activeBanks->count() > 1) {
                $accountDetail .= ' (+'.($activeBanks->count() - 1).')';
            }

            $bankAccountsPayload = $activeBanks->map(static fn (EmployeeBankAccount $acc): array => [
                'id' => (string) $acc->id,
                'bank_name' => $acc->bank_name,
                'account_number' => $maskEmployeeBank ? $acc->maskedAccountNumber() : $acc->account_number,
                'account_holder_name' => $acc->account_holder_name,
                'label' => $acc->label,
                'is_primary' => (bool) $acc->is_primary,
                'is_bca' => $acc->isBca(),
            ])->values()->all();

            $keywords = array_filter(array_merge(
                [$emp->name, $emp->npk, $emp->department, $primaryBankName, $primaryHolder],
                $activeBanks->flatMap(static fn (EmployeeBankAccount $acc): array => [
                    $acc->bank_name,
                    $acc->account_holder_name,
                    $acc->label,
                ])->all()
            ));

            $employeeOptions[] = [
                'value' => (string) $emp->id,
                'label' => $emp->name,
                'sublabel' => (filled($emp->npk) ? 'NPK '.$emp->npk.' · ' : '').$emp->department.' · '.$accountDetail,
                'badge' => $activeBanks->count() > 1
                    ? $primaryBankName.' (+'.($activeBanks->count() - 1).')'
                    : $primaryBankName,
                'badgeTone' => ($primary ? $primary->isBca() : $emp->isBca()) ? 'neutral' : 'warning',
                'searchKeywords' => strtolower(implode(' ', $keywords)),
            ];

            $department = $emp->departmentRef;
            $deptHeadValid = $department !== null && $department->is_active && $department->hasValidHead();
            $deptHeadPolicy = app(DeptHeadApprovalPolicyService::class);
            $deptHeadRequiredTypes = array_values(array_filter(
                GaClaim::CLAIM_TYPES,
                static fn (string $type): bool => $deptHeadPolicy->requiresFor($type, $department, null)
            ));

            $employeeOpenAdvances = $openAdvancesByEmployee->get($emp->id, collect());

            $employeeMap[(string) $emp->id] = [
                'name' => $emp->name,
                'npk' => (string) ($emp->npk ?? ''),
                'department' => $emp->department,
                'bank_name' => $primaryBankName,
                'account_number' => $primaryAccountNumber,
                'account_holder_name' => $primaryHolder,
                'bank_accounts' => $bankAccountsPayload,
                'open_advance' => [
                    'has_open' => $employeeOpenAdvances->isNotEmpty(),
                    'count' => $employeeOpenAdvances->count(),
                    'numbers' => $employeeOpenAdvances->pluck('claim_number')->values()->all(),
                ],
                'dept_head' => [
                    'has_department' => $department !== null && $department->is_active,
                    'department_name' => $department?->name ?? $emp->department,
                    'has_head' => $department?->head_employee_id !== null,
                    'is_valid' => $deptHeadValid,
                    'head_name' => $deptHeadValid ? ($department->head?->name ?? $department->head?->user?->name) : null,
                    'is_self_head' => $deptHeadValid && (int) $department->head_employee_id === (int) $emp->id,
                    'required_types' => $deptHeadRequiredTypes,
                ],
            ];
        }

        $claimTypeOptions = array_map(static fn (string $type): array => [
            'value' => $type,
            'label' => GaClaim::claimTypeLabel($type),
        ], GaClaim::CLAIM_TYPES);

        $duplicatePrefill = [];
        if ($duplicate !== null) {
            $duplicate->loadMissing('supplierUser');
            $duplicatePayeeType = $duplicate->payee_type === PaymentVoucher::PAYEE_EMPLOYEE
                ? PaymentVoucher::PAYEE_MANUAL
                : $duplicate->payee_type;
            $duplicatePrefill = [
                'company_branch' => $duplicate->resolvedCompanyBranch(),
                'payee_type' => $duplicatePayeeType,
                'payee_supplier_hash' => $duplicatePayeeType === PaymentVoucher::PAYEE_SUPPLIER
                    ? $duplicate->supplierUser?->hash
                    : null,
                'payee_employee_id' => null,
                'payee_name' => $duplicatePayeeType === PaymentVoucher::PAYEE_MANUAL
                    ? $duplicate->payee_name_snapshot
                    : null,
                'npwp' => $duplicatePayeeType === PaymentVoucher::PAYEE_MANUAL
                    ? $duplicate->npwp_snapshot
                    : null,
                'bank_name' => $duplicatePayeeType === PaymentVoucher::PAYEE_MANUAL
                    ? $duplicate->bank_name_snapshot
                    : null,
                'account_number' => $duplicatePayeeType === PaymentVoucher::PAYEE_MANUAL
                    ? $duplicate->bank_account_snapshot
                    : null,
                'account_holder_name' => $duplicatePayeeType === PaymentVoucher::PAYEE_MANUAL
                    ? $duplicate->bank_account_holder_snapshot
                    : null,
                'payment_method' => PaymentVoucher::METHOD_BANK,
                'reference_number' => $duplicate->reference_number,
                'description' => $duplicate->description,
                'notes' => $duplicate->notes,
                'dpp_amount' => $duplicate->dpp_amount,
                'ppn_amount' => $duplicate->ppn_amount,
                'pph_amount' => $duplicate->pph_amount,
                'bank_fee' => $duplicate->bank_fee,
            ];
        }

        return [
            'supplierOptions' => $supplierOptions,
            'supplierMap' => $supplierMap,
            'employeeOptions' => $employeeOptions,
            'employeeMap' => $employeeMap,
            'claimTypeOptions' => $claimTypeOptions,
            'bankOptions' => BankList::options(old('bank_name', $duplicatePrefill['bank_name'] ?? null)),
            'duplicatePrefill' => $duplicatePrefill,
        ];
    }

    /**
     * Resolve authoritative payee + bank snapshot inside a transaction (Bank Transfer always required).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolveLockedPayee(string $payeeType, ?int $supplierId, array $data): array
    {
        if ($payeeType === PaymentVoucher::PAYEE_SUPPLIER) {
            /** @var User|null $supplier */
            $supplier = User::whereKey($supplierId)
                ->where('role', 'supplier')
                ->where('is_active', true)
                ->where('account_status', User::ACCOUNT_STATUS_ACTIVE)
                ->whereHas('supplierScopes')
                ->with(['supplier', 'activeSupplierBankAccount'])
                ->lockForUpdate()
                ->first();

            if (! $supplier) {
                throw ValidationException::withMessages([
                    'payee_supplier_hash' => __('payment_voucher.validation.supplier_invalid'),
                ]);
            }

            $bank = $supplier->activeSupplierBankAccount()->lockForUpdate()->first();
            if (! $bank) {
                throw ValidationException::withMessages([
                    'payee_supplier_hash' => __('payment_voucher.validation.supplier_bank_required'),
                ]);
            }

            return [
                'supplier_id' => $supplier->id,
                'employee_id' => null,
                'name' => trim((string) ($supplier->supplier?->company_name ?: $supplier->name)),
                'department' => null,
                'npwp' => $supplier->supplier?->npwp,
                'bank_name' => trim((string) $bank->bank_name),
                'account_number' => trim((string) $bank->account_number),
                'account_holder_name' => trim((string) $bank->account_holder_name),
            ];
        }

        $bankName = trim((string) ($data['bank_name'] ?? ''));
        $accountNumber = trim((string) ($data['account_number'] ?? ''));
        $accountHolder = trim((string) ($data['account_holder_name'] ?? ''));

        if ($bankName === '' || $accountNumber === '' || $accountHolder === '') {
            throw ValidationException::withMessages([
                'bank_name' => __('payment_voucher.validation.bank_required'),
            ]);
        }

        return [
            'supplier_id' => null,
            'employee_id' => null,
            'name' => trim((string) $data['payee_name']),
            'department' => null,
            'npwp' => filled($data['npwp'] ?? null) ? trim((string) $data['npwp']) : null,
            'bank_name' => $bankName,
            'account_number' => $accountNumber,
            'account_holder_name' => $accountHolder,
        ];
    }

    private function maskNpwp(?string $npwp): string
    {
        $raw = trim((string) $npwp);
        if ($raw === '') {
            return '-';
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        $keepLast = 4;
        if (strlen($digits) <= $keepLast) {
            return $raw;
        }

        $maskCount = strlen($digits) - $keepLast;
        $masked = '';
        $seenDigits = 0;

        for ($i = 0, $length = strlen($raw); $i < $length; $i++) {
            $char = $raw[$i];
            if (ctype_digit($char)) {
                $seenDigits++;
                $masked .= $seenDigits <= $maskCount ? '*' : $char;
            } else {
                $masked .= $char;
            }
        }

        return $masked;
    }
}

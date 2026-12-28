<?php

namespace App\Services\LocalInvoice;

use App\Enums\LocalInvoiceStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Models\LocalInvoice;
use App\Models\LocalInvoiceVerification;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

class InvoiceVerificationService
{
    public function __construct(
        private InvoiceNotificationService $notifications,
        private LocalGrReservationService $reservations
    ) {}

    /**
     * Perform Section A (Document & Reference checks).
     */
    public function verifySectionA(LocalInvoice $invoice, array $data, User $reviewer): LocalInvoiceVerification
    {
        $this->assertFinanceOrAdmin($reviewer);

        return DB::transaction(function () use ($invoice, $data, $reviewer) {
            /** @var LocalInvoice $inv */
            $inv = LocalInvoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();

            if ($inv->status !== LocalInvoice::STATUS_UNDER_VERIFICATION) {
                throw new BusinessRuleException(__('local_invoice.validation.verify_status', ['status' => $inv->status]));
            }

            /** @var LocalInvoiceVerification $verification */
            $verification = LocalInvoiceVerification::firstOrNew([
                'local_invoice_id' => $inv->id,
                'revision_number' => $inv->revision_number,
            ]);

            if ($verification->is_locked) {
                throw new BusinessRuleException(__('local_invoice.validation.verification_locked'));
            }

            $before = $verification->exists ? $verification->toArray() : null;
            $checks = ['invoice', 'tax_invoice', 'po', 'delivery_note', 'gr'];
            $allPassed = true;

            $supplier = $inv->supplier?->supplier;
            $isPkp = $supplier ? (bool) $supplier->is_pkp : false;
            $requiresSuratJalan = $supplier ? strcasecmp(trim((string) ($supplier->vendor_category ?: $supplier->category)), 'Barang') === 0 : false;

            foreach ($checks as $check) {
                $status = $data["{$check}_check"] ?? LocalInvoiceVerification::CHECK_OK;
                $notes = $data["{$check}_notes"] ?? null;

                if ($check === 'tax_invoice' && $status === LocalInvoiceVerification::CHECK_NOT_APPLICABLE && $isPkp) {
                    throw new BusinessRuleArgumentException(__('local_invoice.validation.pkp_tax_required'));
                }

                if ($check === 'delivery_note' && $status === LocalInvoiceVerification::CHECK_NOT_APPLICABLE && $requiresSuratJalan) {
                    throw new BusinessRuleArgumentException(__('local_invoice.validation.goods_dn_required'));
                }

                if ($status === LocalInvoiceVerification::CHECK_NOT_OK) {
                    $allPassed = false;
                    if (empty(trim((string) $notes))) {
                        throw new BusinessRuleArgumentException(__('local_invoice.validation.check_notes', ['check' => $check]));
                    }
                }

                $verification->{"{$check}_check"} = $status;
                $verification->{"{$check}_notes"} = $notes;
            }

            $verification->is_section_a_passed = $allPassed;
            $verification->section_a_verified_by = $reviewer->id;

            $matchSummary = app(ThreeWayMatchCalculator::class)->summaryForInvoice($inv);
            $verification->three_way_match_status = $matchSummary['three_way_match_status'];
            $verification->three_way_variance_amount = $matchSummary['gr_dpp_variance_amount'];

            if (
                $matchSummary['three_way_match_status'] === ThreeWayMatchCalculator::STATUS_VARIANCE_DETECTED
                && $verification->gr_check === LocalInvoiceVerification::CHECK_OK
                && empty(trim((string) ($verification->gr_notes ?? '')))
            ) {
                throw new BusinessRuleArgumentException(__('finance.three_way_match.validation.variance_notes_required'));
            }

            $verification->save();
            app(LocalFinanceAuditService::class)->record($verification, 'section_a_verified', $reviewer, $before, $verification->toArray());

            return $verification->fresh();
        });
    }

    /**
     * Perform Section B (Tax Verification).
     */
    public function verifySectionB(LocalInvoice $invoice, array $data, User $reviewer): LocalInvoiceVerification
    {
        $this->assertFinanceOrAdmin($reviewer);

        return DB::transaction(function () use ($invoice, $data, $reviewer) {
            /** @var LocalInvoice $inv */
            $inv = LocalInvoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();

            if ($inv->status !== LocalInvoice::STATUS_UNDER_VERIFICATION) {
                throw new BusinessRuleException(__('local_invoice.validation.verify_current_status', ['status' => $inv->status]));
            }

            /** @var LocalInvoiceVerification $verification */
            $verification = LocalInvoiceVerification::where('local_invoice_id', $inv->id)
                ->where('revision_number', $inv->revision_number)
                ->firstOrFail();

            if ($verification->is_locked) {
                throw new BusinessRuleException(__('local_invoice.validation.verification_locked'));
            }

            if (! $verification->is_section_a_passed) {
                throw new BusinessRuleException(__('local_invoice.validation.section_a_required'));
            }

            $before = $verification->toArray();
            $ppnStatus = $data['ppn_status'] ?? LocalInvoiceVerification::PPN_SESUAI;
            if ($ppnStatus === LocalInvoiceVerification::PPN_TIDAK_SESUAI) {
                if (! isset($data['verified_ppn']) || $data['verified_ppn'] === null || $data['verified_ppn'] === '') {
                    throw new BusinessRuleArgumentException(__('local_invoice.validation.corrected_ppn'));
                }
                if (empty(trim((string) ($data['tax_notes'] ?? '')))) {
                    throw new BusinessRuleArgumentException(__('local_invoice.validation.ppn_notes'));
                }
            }

            $verification->ppn_status = $ppnStatus;
            $verification->submitted_ppn = $inv->tax_amount;
            $verification->verified_ppn = ($ppnStatus === LocalInvoiceVerification::PPN_SESUAI)
                ? $inv->tax_amount
                : $this->normalizeDecimalAmount($data['verified_ppn'], 'verified_ppn');

            $verification->pph_23_applicable = (bool) ($data['pph_23_applicable'] ?? false);
            $verification->pph_23_base = isset($data['pph_23_base']) && $data['pph_23_base'] !== ''
                ? $this->normalizeDecimalAmount($data['pph_23_base'], 'pph_23_base')
                : null;
            $verification->pph_23_rate = isset($data['pph_23_rate']) && $data['pph_23_rate'] !== ''
                ? $this->normalizeDecimalAmount($data['pph_23_rate'], 'pph_23_rate', '/^\d{1,3}(\.\d{1,4})?$/', '100')
                : null;

            // base * rate% computed at working precision, rounded once at the end.
            $calculatedPph23 = Money::multiply(
                Money::multiply($verification->pph_23_base ?? Money::ZERO, $verification->pph_23_rate ?? Money::ZERO, 8),
                '0.01'
            );
            if ($verification->pph_23_applicable) {
                $submittedAmount = isset($data['pph_23_amount']) && $data['pph_23_amount'] !== ''
                    ? $this->normalizeDecimalAmount($data['pph_23_amount'], 'pph_23_amount')
                    : null;
                $verification->pph_23_amount = ($submittedAmount !== null && Money::compare($submittedAmount, Money::ZERO) > 0)
                    ? $submittedAmount
                    : $calculatedPph23;
            } else {
                $verification->pph_23_amount = Money::ZERO;
            }

            $verification->pph_4_2_applicable = (bool) ($data['pph_4_2_applicable'] ?? false);
            $verification->pph_4_2_amount = $verification->pph_4_2_applicable && isset($data['pph_4_2_amount']) && $data['pph_4_2_amount'] !== ''
                ? $this->normalizeDecimalAmount($data['pph_4_2_amount'], 'pph_4_2_amount')
                : Money::ZERO;

            $verification->pph_21_applicable = (bool) ($data['pph_21_applicable'] ?? false);
            $verification->pph_21_amount = $verification->pph_21_applicable && isset($data['pph_21_amount']) && $data['pph_21_amount'] !== ''
                ? $this->normalizeDecimalAmount($data['pph_21_amount'], 'pph_21_amount')
                : Money::ZERO;

            if (Money::compare($verification->netPayableExact($inv->invoice_amount), Money::zero()) <= 0) {
                throw new BusinessRuleArgumentException(__('local_invoice.validation.net_payable_positive'));
            }

            $verification->tax_notes = $data['tax_notes'] ?? null;
            $verification->is_section_b_passed = true;
            $verification->section_b_verified_by = $reviewer->id;
            $verification->save();
            app(LocalFinanceAuditService::class)->record($verification, 'section_b_verified', $reviewer, $before, $verification->toArray());

            return $verification->fresh();
        });
    }

    /**
     * Lock verification and transition invoice to READY_TO_PAY.
     */
    public function lockAndApprove(LocalInvoice $invoice, User $reviewer, ?string $overrideReason = null): LocalInvoice
    {
        $this->assertFinanceOrAdmin($reviewer);

        return DB::transaction(function () use ($invoice, $reviewer) {
            /** @var LocalInvoice $inv */
            $inv = LocalInvoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();

            if ($inv->status !== LocalInvoice::STATUS_UNDER_VERIFICATION) {
                throw new BusinessRuleException(__('local_invoice.validation.approve_status', ['status' => $inv->status]));
            }

            if (! $inv->cashier_received_at) {
                throw new BusinessRuleException(__('local_invoice.validation.cashier_required'));
            }

            /** @var LocalInvoiceVerification $verification */
            $verification = LocalInvoiceVerification::where('local_invoice_id', $inv->id)
                ->where('revision_number', $inv->revision_number)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $verification->is_section_a_passed || ! $verification->is_section_b_passed) {
                throw new BusinessRuleException(__('local_invoice.validation.sections_required'));
            }

            if (config('finance.maker_checker.ready_to_pay', true)) {
                $controls = app(MakerCheckerService::class);
                $controls->assertActorsRecorded('physical_receipt', $inv, $reviewer, [$inv->cashier_received_by], $verification->actor_tracking_required);
                $controls->assertActorsRecorded('section_verification', $verification, $reviewer, [$verification->section_a_verified_by, $verification->section_b_verified_by], $verification->actor_tracking_required);
            }
            $this->reservations->consume($inv, $reviewer);
            $now = now();
            $verification->update([
                'is_locked' => true,
                'verified_by' => $reviewer->id,
                'verified_at' => $now,
            ]);

            return app(LocalInvoiceStateEngine::class)->transition(
                model: $inv,
                target: LocalInvoiceStatus::READY_TO_PAY,
                actor: $reviewer,
                reason: __('local_invoice.history.verification_approved'),
                metadata: [
                    'event' => 'approved',
                    'timestamp' => $now,
                    'error_message' => __('local_invoice.validation.approve_status', ['status' => ':status']),
                    'attributes' => [
                        'approved_at' => $now,
                        'ready_to_pay_at' => $now,
                    ],
                    'notification_data' => [
                        'due_date' => $inv->due_date?->format('Y-m-d') ?? '',
                        'payment_term' => (string) ($inv->payment_term_days_snapshot ?? ''),
                    ],
                ]
            );
        });
    }

    /**
     * Request invoice revision from Supplier.
     */
    public function requestRevision(LocalInvoice $invoice, string $reason, User $reviewer): LocalInvoice
    {
        $this->assertFinanceOrAdmin($reviewer);

        if (trim($reason) === '') {
            throw new BusinessRuleArgumentException(__('local_invoice.validation.revision_reason'));
        }

        return DB::transaction(function () use ($invoice, $reason, $reviewer) {
            /** @var LocalInvoice $inv */
            $inv = LocalInvoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();

            if (! in_array($inv->status, [LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, LocalInvoice::STATUS_UNDER_VERIFICATION], true)) {
                throw new BusinessRuleException(__('local_invoice.validation.revision_status', ['status' => $inv->status]));
            }

            return app(LocalInvoiceStateEngine::class)->transition(
                model: $inv,
                target: LocalInvoiceStatus::NEED_REVISION,
                actor: $reviewer,
                reason: trim($reason),
                metadata: [
                    'event' => 'revision_requested',
                    'error_message' => __('local_invoice.validation.revision_status', ['status' => ':status']),
                    'notification_data' => ['reason' => trim($reason)],
                ]
            );
        });
    }

    public function reject(LocalInvoice $invoice, string $reason, User $reviewer): LocalInvoice
    {
        $this->assertFinanceOrAdmin($reviewer);
        if (trim($reason) === '') {
            throw new BusinessRuleArgumentException(__('local_invoice.validation.rejection_reason'));
        }

        return DB::transaction(function () use ($invoice, $reason, $reviewer) {
            $inv = LocalInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (! in_array($inv->status, [LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, LocalInvoice::STATUS_UNDER_VERIFICATION, LocalInvoice::STATUS_NEED_REVISION], true)) {
                throw new BusinessRuleException(__('local_invoice.validation.rejection_status', ['status' => $inv->status]));
            }
            $this->reservations->release($inv, $reviewer);

            return app(LocalInvoiceStateEngine::class)->transition(
                model: $inv,
                target: LocalInvoiceStatus::REJECTED,
                actor: $reviewer,
                reason: trim($reason),
                metadata: [
                    'event' => 'rejected',
                    'error_message' => __('local_invoice.validation.rejection_status', ['status' => ':status']),
                    'notification_data' => ['reason' => trim($reason)],
                ]
            );
        });
    }

    private function assertFinanceOrAdmin(User $user): void
    {
        if (! $user->isFinance() && ! $user->isAdmin()) {
            throw new BusinessRuleArgumentException(__('local_invoice.validation.verification_role'));
        }
    }

    private function normalizeDecimalAmount(
        mixed $value,
        string $field,
        string $pattern = '/^\d{1,16}(\.\d{1,2})?$/',
        string $max = '99999999999999.99',
    ): string {
        if (! is_scalar($value)) {
            throw new BusinessRuleArgumentException(__('local_invoice.validation.decimal_invalid', ['field' => $field]));
        }

        $raw = trim((string) $value);
        if (preg_match($pattern, $raw) !== 1) {
            throw new BusinessRuleArgumentException(__('local_invoice.validation.decimal_format', ['field' => $field]));
        }

        $normalized = Money::normalize($raw);
        if (bccomp($normalized, $max, 4) > 0) {
            throw new BusinessRuleArgumentException(__('local_invoice.validation.decimal_max', ['field' => $field]));
        }

        return $normalized;
    }
}

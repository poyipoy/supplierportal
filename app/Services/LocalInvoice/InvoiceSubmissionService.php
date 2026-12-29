<?php

namespace App\Services\LocalInvoice;

use App\Enums\LocalInvoiceStatus;
use App\Models\LocalInvoice;
use App\Models\LocalPurchaseOrder;
use App\Models\PaymentItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\SupplierAudit\SupplierAuditInvoiceGate;
use App\Services\VendorMaster\VendorMasterService;
use App\Support\BusinessCalendar;
use App\Support\BusinessTime;
use App\Support\Money;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class InvoiceSubmissionService
{
    public function __construct(
        private InvoiceDocumentService $documents,
        private InvoiceNotificationService $notifications,
        private LocalPoReferenceService $poReferenceService,
        private LocalGrReservationService $reservations,
        private VendorMasterService $vendorMasterService,
        private ?DeliveryScheduleValidator $deliveryScheduleValidator = null
    ) {
        $this->deliveryScheduleValidator ??= app(DeliveryScheduleValidator::class);
    }

    public function submit(User $actor, array $data, array $files): LocalInvoice
    {
        Gate::forUser($actor)->authorize('create', LocalInvoice::class);
        // D13: invoice baru diblokir selama Supplier Audit melewati deadline dan belum disubmit.
        app(SupplierAuditInvoiceGate::class)->assertCanSubmitNewInvoice($actor);

        $parser = app(InvoiceFilenameParser::class);
        if (! empty($files['invoice'])) {
            $derivedInvoice = $parser->parseInvoiceNumber($files['invoice'], $data['invoice_number'] ?? null);
            if ($derivedInvoice !== null) {
                if (! empty($data['invoice_number']) && $data['invoice_number'] !== $derivedInvoice) {
                    throw ValidationException::withMessages([
                        'invoice_number' => __('local_invoice.validation.invoice_filename', ['number' => $data['invoice_number'], 'filename' => $derivedInvoice]),
                    ]);
                }
                $data['invoice_number'] = $derivedInvoice;
            }
        }
        if (! empty($files['tax_invoice'])) {
            $derivedTax = $parser->parseTaxInvoiceNumber($files['tax_invoice'], $data['tax_invoice_number'] ?? null);
            if ($derivedTax !== null) {
                if (! empty($data['tax_invoice_number']) && $parser->normalizeDigits($data['tax_invoice_number']) !== $parser->normalizeDigits($derivedTax)) {
                    throw ValidationException::withMessages([
                        'tax_invoice_number' => __('local_invoice.validation.tax_filename', ['number' => $data['tax_invoice_number'], 'filename' => $derivedTax]),
                    ]);
                }
                $data['tax_invoice_number'] = $derivedTax;
            }
        }

        $written = [];
        try {
            return DB::transaction(function () use ($actor, $data, $files, &$written) {
                User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor->fresh())->authorize('create', LocalInvoice::class);
                $supplier = Supplier::where('user_id', $actor->id)->lockForUpdate()->first();
                if (! $supplier || $supplier->payment_term_days < 1 || $supplier->payment_term_days > 365) {
                    throw ValidationException::withMessages(['payment_term_days' => __('local_invoice.validation.term_configured')]);
                }
                $duplicate = LocalInvoice::where('supplier_id', $actor->id)->where('invoice_number', $data['invoice_number'])->first();
                if ($duplicate) {
                    throw ValidationException::withMessages(['invoice_number' => __($duplicate->isRecoverable()
                        ? 'local_invoice.recovery.duplicate_invoice' : 'local_invoice.validation.invoice_duplicate')]);
                }
                if (! empty($data['tax_invoice_number'])) {
                    $duplicateTax = LocalInvoice::where('supplier_id', $actor->id)->where('tax_invoice_number', $data['tax_invoice_number'])->first();
                    if ($duplicateTax) {
                        throw ValidationException::withMessages(['tax_invoice_number' => __($duplicateTax->isRecoverable()
                            ? 'local_invoice.recovery.duplicate_tax' : 'local_invoice.validation.tax_number_duplicate', ['number' => $data['tax_invoice_number']])]);
                    }
                }

                // 1. Validate Wednesday delivery schedule if provided
                if (! empty($data['scheduled_physical_delivery_date'])) {
                    $this->deliveryScheduleValidator->assert($data['scheduled_physical_delivery_date']);
                }

                // The new browser flow submits the authoritative Local PO / whole-GR
                // chain. The legacy branch remains available for grandfathered
                // service callers and historical provider-backed records; when an
                // authoritative PO exists, it is rejected unless its ID and GR IDs
                // are supplied explicitly.
                if (array_key_exists('local_purchase_order_id', $data)) {
                    $po = LocalPurchaseOrder::whereKey($data['local_purchase_order_id'])->lockForUpdate()->first();
                    if (! $po || (int) $po->supplier_id !== (int) $actor->id) {
                        throw ValidationException::withMessages(['local_purchase_order_id' => __('local_procurement.validation.po_owner')]);
                    }
                    $poResolved = [
                        'po_source' => 'INTERNAL', 'po_number' => $po->po_number,
                        'internal_po_reference' => $po->po_number, 'manual_po_number' => null,
                        'internal_gr_reference' => null, 'manual_gr_reference' => null,
                        'po_value_snapshot' => $po->total_amount, 'po_invoiced_snapshot' => null,
                        'po_remaining_snapshot' => null, 'has_po_discrepancy' => false,
                    ];
                } else {
                    // A new invoice must bind to exactly one authoritative Local PO.
                    // The legacy manual-reference branch accepted free-text PO and GR
                    // numbers, applied no PO financial ceiling and reserved no Goods
                    // Receipt, so it is refused for new submissions. resubmit() still
                    // serves rows already stored with po_source = MANUAL.
                    throw ValidationException::withMessages([
                        'local_purchase_order_id' => __('local_invoice.validation.authoritative_selection'),
                    ]);
                }

                // 3. Tax / PPN scheme calculation — exact decimal, never float.
                $ppnScheme = $data['ppn_scheme'] ?? '11%';
                $taxAmount = $this->consistentTaxAmount($data, $ppnScheme, $supplier);

                // 4. Generate sequence number
                $year = BusinessTime::now()->year;
                DB::table('local_invoice_sequences')->insertOrIgnore(['year' => $year, 'last_number' => 0]);
                $sequence = DB::table('local_invoice_sequences')->where('year', $year)->lockForUpdate()->first();
                $number = $sequence->last_number + 1;
                DB::table('local_invoice_sequences')->where('year', $year)->update(['last_number' => $number]);
                $suffix = $year.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);

                $invoiceData = array_merge($this->values($data), [
                    'supplier_id' => $actor->id,
                    'submission_number' => 'SUB-'.$suffix,
                    'currency' => 'IDR',
                    'tax_amount' => $taxAmount,
                    'po_source' => $poResolved['po_source'],
                    'po_number' => $poResolved['po_number'],
                    'internal_po_reference' => $poResolved['internal_po_reference'],
                    'manual_po_number' => $poResolved['manual_po_number'],
                    'internal_gr_reference' => $poResolved['internal_gr_reference'],
                    'manual_gr_reference' => $poResolved['manual_gr_reference'],
                    'po_value_snapshot' => $poResolved['po_value_snapshot'],
                    'po_invoiced_snapshot' => $poResolved['po_invoiced_snapshot'],
                    'po_remaining_snapshot' => $poResolved['po_remaining_snapshot'],
                    'has_po_discrepancy' => $poResolved['has_po_discrepancy'],
                    'ppn_scheme' => $ppnScheme,
                    'submitted_ppn_amount' => $taxAmount,
                    'scheduled_physical_delivery_date' => $data['scheduled_physical_delivery_date'] ?? null,
                    'payment_term_days_snapshot' => $supplier ? (int) ($supplier->payment_term_days ?? 30) : 30,
                    'due_date' => null, // Finalized upon cashier receipt
                    'status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT,
                    'submitted_at' => now(),
                    'revision_number' => 1,
                ]);

                $invoice = LocalInvoice::create($invoiceData);
                if (array_key_exists('local_purchase_order_id', $data)) {
                    $this->reservations->reserve($actor, $invoice, (int) $data['local_purchase_order_id'], $data['goods_receipt_ids']);
                    $invoice->refresh();
                }

                $revision = $invoice->revisions()->create(array_merge($this->values($data), [
                    'revision_number' => 1,
                    'tax_amount' => $taxAmount,
                    'po_source' => $poResolved['po_source'],
                    'po_number' => $poResolved['po_number'],
                    'internal_po_reference' => $poResolved['internal_po_reference'],
                    'manual_po_number' => $poResolved['manual_po_number'],
                    'internal_gr_reference' => $poResolved['internal_gr_reference'],
                    'manual_gr_reference' => $poResolved['manual_gr_reference'],
                    'ppn_scheme' => $ppnScheme,
                    'submitted_ppn_amount' => $taxAmount,
                    'has_po_discrepancy' => $poResolved['has_po_discrepancy'],
                ]));

                $requiresTaxInvoice = $this->vendorMasterService->requiresFakturPajak($supplier);
                $requiresDeliveryNote = $this->vendorMasterService->requiresSuratJalan($supplier);

                $this->documents->store($revision, $actor, $files, $written, $requiresTaxInvoice, $requiresDeliveryNote);
                $invoice->receipt()->create(['receipt_number' => 'TT-'.$suffix, 'issued_at' => now()]);
                $history = $invoice->statusHistories()->create(['from_status' => null, 'to_status' => $invoice->status, 'actor_id' => $actor->id, 'event' => 'submitted', 'created_at' => now()]);
                $this->notifications->send($invoice, $history);

                return $invoice;
            });
        } catch (Throwable $exception) {
            $this->documents->compensate($written);
            throw $exception;
        }
    }

    public function resubmit(User $actor, LocalInvoice $invoice, array $data, array $files): LocalInvoice
    {
        Gate::forUser($actor)->authorize('resubmit', $invoice);

        $parser = app(InvoiceFilenameParser::class);
        if (! empty($files['invoice'])) {
            $derivedInvoice = $parser->parseInvoiceNumber($files['invoice'], $invoice->invoice_number);
            if ($derivedInvoice !== null && $derivedInvoice !== $invoice->invoice_number) {
                throw ValidationException::withMessages([
                    'invoice_number' => __('local_invoice.validation.revision_filename', ['filename' => $derivedInvoice, 'number' => $invoice->invoice_number]),
                ]);
            }
        }
        if (! empty($files['tax_invoice'])) {
            $derivedTax = $parser->parseTaxInvoiceNumber($files['tax_invoice'], $data['tax_invoice_number'] ?? null);
            if ($derivedTax !== null) {
                if (! empty($data['tax_invoice_number']) && $parser->normalizeDigits($data['tax_invoice_number']) !== $parser->normalizeDigits($derivedTax)) {
                    throw ValidationException::withMessages([
                        'tax_invoice_number' => __('local_invoice.validation.tax_filename', ['number' => $data['tax_invoice_number'], 'filename' => $derivedTax]),
                    ]);
                }
                $data['tax_invoice_number'] = $derivedTax;
            }
        }

        $written = [];
        try {
            return DB::transaction(function () use ($actor, $invoice, $data, $files, &$written) {
                // Serialise on the supplier row before anything else, exactly as
                // submit() does. Without it a resubmit locks the PO first and then
                // needs the users row for FK checks, inverting submit()'s order
                // (deadlock), and its PO ceiling sum could read a snapshot taken
                // before a concurrent submit committed.
                User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $invoice = LocalInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor->fresh())->authorize('resubmit', $invoice);
                $fromStatus = $invoice->status;
                $recovering = $invoice->isRecoverable();
                if ((! $recovering && $fromStatus !== LocalInvoice::STATUS_NEED_REVISION) || $data['invoice_number'] !== $invoice->invoice_number) {
                    throw ValidationException::withMessages(['invoice' => __('local_invoice.validation.resubmit_revision')]);
                }

                if ($recovering) {
                    $data['recovery_reason'] = is_string($data['recovery_reason'] ?? null) ? trim($data['recovery_reason']) : ($data['recovery_reason'] ?? null);
                    Validator::make($data, ['recovery_reason' => ['required', 'string', 'max:1000'], 'business_document_valid' => ['accepted']], [
                        'recovery_reason.required' => __('local_invoice.recovery.reason_required'),
                        'recovery_reason.string' => __('local_invoice.recovery.reason_required'),
                        'recovery_reason.max' => __('local_invoice.recovery.reason_max'),
                        'business_document_valid.accepted' => __('local_invoice.recovery.confirm_required'),
                    ])->validate();
                    if ($invoice->voucher()->exists() || $invoice->payment()->exists()
                        || PaymentItem::whereMorphedTo('payable', $invoice)->where('status', PaymentItem::STATUS_ACTIVE)->exists()
                        || $invoice->activeGoodsReceiptHistories()->exists()) {
                        throw ValidationException::withMessages(['invoice' => __('local_invoice.recovery.dependencies')]);
                    }
                    app(SupplierAuditInvoiceGate::class)->assertCanSubmitNewInvoice($actor->fresh());
                    if (empty($data['local_purchase_order_id'])) {
                        throw ValidationException::withMessages(['local_purchase_order_id' => __('local_invoice.validation.authoritative_selection')]);
                    }
                }

                $supplier = Supplier::where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
                if ($supplier->payment_term_days < 1 || $supplier->payment_term_days > 365) {
                    throw ValidationException::withMessages(['payment_term_days' => __('local_invoice.validation.term_configured')]);
                }
                if (! empty($data['tax_invoice_number']) && LocalInvoice::where('supplier_id', $actor->id)
                    ->where('tax_invoice_number', $data['tax_invoice_number'])->whereKeyNot($invoice->id)->exists()) {
                    throw ValidationException::withMessages(['tax_invoice_number' => __('local_invoice.validation.tax_number_duplicate', ['number' => $data['tax_invoice_number']])]);
                }

                // 1. Validate Wednesday delivery schedule if provided
                if (! empty($data['scheduled_physical_delivery_date'])) {
                    $this->deliveryScheduleValidator->assert($data['scheduled_physical_delivery_date']);
                }

                $request = $recovering ? null : $invoice->statusHistories()->where('event', 'revision_requested')->latest('id')->firstOrFail();

                if ($invoice->local_purchase_order_id && ! array_key_exists('local_purchase_order_id', $data)) {
                    throw ValidationException::withMessages([
                        'local_purchase_order_id' => __('local_invoice.validation.resubmit_selection'),
                    ]);
                }

                if (array_key_exists('local_purchase_order_id', $data)) {
                    $po = LocalPurchaseOrder::whereKey($data['local_purchase_order_id'])->lockForUpdate()->first();
                    if (! $po || (int) $po->supplier_id !== (int) $actor->id) {
                        throw ValidationException::withMessages(['local_purchase_order_id' => __('local_procurement.validation.po_owner')]);
                    }
                    $poResolved = [
                        'po_source' => 'INTERNAL', 'po_number' => $po->po_number,
                        'internal_po_reference' => $po->po_number, 'manual_po_number' => null,
                        'internal_gr_reference' => null, 'manual_gr_reference' => null,
                        'po_value_snapshot' => $po->total_amount, 'po_invoiced_snapshot' => null,
                        'po_remaining_snapshot' => null, 'has_po_discrepancy' => false,
                    ];
                } else {
                    // Only a row already stored on the legacy manual path may stay
                    // there; every other row must name an authoritative Local PO.
                    if ($invoice->po_source !== 'MANUAL') {
                        throw ValidationException::withMessages([
                            'local_purchase_order_id' => __('local_invoice.validation.authoritative_selection'),
                        ]);
                    }
                    $poNum = $data['po_number'] ?? ($data['manual_po_number'] ?? ($data['internal_po_reference'] ?? $invoice->po_number));
                    $poSource = $data['po_source'] ?? $invoice->po_source;
                    $internalPoRef = $data['internal_po_reference'] ?? (($poSource === 'INTERNAL' || blank($poSource)) ? $poNum : null);
                    $manualPoNum = $data['manual_po_number'] ?? (($poSource === 'MANUAL' || blank($poSource)) ? $poNum : null);
                    $manualGrRef = $data['manual_gr_reference'] ?? ($data['gr_reference'] ?? $invoice->manual_gr_reference);
                    try {
                        $poResolved = $this->poReferenceService->validateAndResolve($actor, $poSource, $internalPoRef, $manualPoNum, (float) $data['invoice_amount'], $manualGrRef);
                    } catch (\InvalidArgumentException $e) {
                        $field = str_contains(strtolower($e->getMessage()), 'manual goods receipt')
                            ? 'manual_gr_reference'
                            : 'po_number';
                        throw ValidationException::withMessages([$field => $this->poReferenceService->messageForDisplay($e, $internalPoRef, $poSource)]);
                    }
                    if (($poResolved['authoritative'] ?? false) === true) {
                        throw ValidationException::withMessages(['local_purchase_order_id' => __('local_invoice.validation.authoritative_selection')]);
                    }
                }

                // 3. Recalculate PPN and tax amount
                $ppnScheme = $data['ppn_scheme'] ?? ($invoice->ppn_scheme ?? '11%');
                $taxAmount = $this->consistentTaxAmount($data, $ppnScheme, $supplier);

                $revision = $invoice->revisions()->create(array_merge($this->values($data), [
                    'revision_number' => $invoice->revision_number + 1,
                    'reason' => $recovering ? $data['recovery_reason'] : $request->notes,
                    'requested_by' => $recovering ? $actor->id : $request->actor_id,
                    'requested_at' => $recovering ? now() : $request->created_at,
                    'resubmitted_at' => now(),
                    'tax_amount' => $taxAmount,
                    'po_source' => $poResolved['po_source'],
                    'po_number' => $poResolved['po_number'],
                    'internal_po_reference' => $poResolved['internal_po_reference'],
                    'manual_po_number' => $poResolved['manual_po_number'],
                    'internal_gr_reference' => $poResolved['internal_gr_reference'],
                    'manual_gr_reference' => $poResolved['manual_gr_reference'],
                    'ppn_scheme' => $ppnScheme,
                    'submitted_ppn_amount' => $taxAmount,
                    'has_po_discrepancy' => $poResolved['has_po_discrepancy'],
                ]));

                $requiresTaxInvoice = $this->vendorMasterService->requiresFakturPajak($supplier);
                $requiresDeliveryNote = $this->vendorMasterService->requiresSuratJalan($supplier);
                $retainedDocIds = array_filter((array) ($data['kept_document_ids'] ?? []));

                $this->documents->store($revision, $actor, $files, $written, $requiresTaxInvoice, $requiresDeliveryNote, $retainedDocIds);

                $invoice->physicalVerifications()->create([
                    'revision_number' => $invoice->revision_number,
                    'status' => 'invalidated',
                    'verified_by' => $actor->id,
                    'verified_at' => now(),
                    'created_at' => now(),
                    'notes' => __('local_invoice.history.physical_verification_superseded', ['revision' => $revision->revision_number]),
                ]);

                $updatedAttributes = array_merge($this->values($data), [
                    'revision_number' => $revision->revision_number,
                    'tax_amount' => $taxAmount,
                    'physical_verified_at' => null,
                    'approved_at' => null,
                    'ready_to_pay_at' => null,
                    'cashier_received_at' => null,
                    'review_started_at' => null,
                    'due_date' => null,
                    'payment_term_days_snapshot' => (int) ($supplier->payment_term_days ?? 30),
                    'scheduled_payment_date' => null,
                    'missed_delivery_count' => 0,
                    'expired_at' => null,
                    'rescheduled_at' => null,
                    'rescheduled_by' => null,
                    'delivery_reminder_sent_at' => null,
                    'scheduled_physical_delivery_date' => $data['scheduled_physical_delivery_date'] ?? ($recovering ? null : $this->carriedDeliveryDate($invoice)),
                    'po_source' => $poResolved['po_source'],
                    'po_number' => $poResolved['po_number'],
                    'internal_po_reference' => $poResolved['internal_po_reference'],
                    'manual_po_number' => $poResolved['manual_po_number'],
                    'internal_gr_reference' => $poResolved['internal_gr_reference'],
                    'manual_gr_reference' => $poResolved['manual_gr_reference'],
                    'po_value_snapshot' => $poResolved['po_value_snapshot'],
                    'po_invoiced_snapshot' => $poResolved['po_invoiced_snapshot'],
                    'po_remaining_snapshot' => $poResolved['po_remaining_snapshot'],
                    'has_po_discrepancy' => $poResolved['has_po_discrepancy'],
                    'ppn_scheme' => $ppnScheme,
                    'submitted_ppn_amount' => $taxAmount,
                ]);

                return app(LocalInvoiceStateEngine::class)->transition(
                    model: $invoice,
                    target: LocalInvoiceStatus::WAITING_PHYSICAL_DOCUMENT,
                    actor: $actor,
                    reason: $recovering ? $data['recovery_reason'] : null,
                    metadata: [
                        'event' => 'resubmitted',
                        'from_status_override' => $fromStatus,
                        'attributes' => $updatedAttributes,
                        'after_transition' => function (LocalInvoice $lockedInv) use ($actor, $data, $revision): void {
                            if (array_key_exists('local_purchase_order_id', $data)) {
                                $this->reservations->reserve($actor, $lockedInv, (int) $data['local_purchase_order_id'], $data['goods_receipt_ids']);
                                $lockedInv->refresh();
                                $revision->update(['internal_gr_reference' => $lockedInv->internal_gr_reference]);
                            }
                        },
                    ]
                );
            });
        } catch (Throwable $exception) {
            $this->documents->compensate($written);
            throw $exception;
        }
    }

    public function cancel(User $actor, LocalInvoice $invoice): LocalInvoice
    {
        Gate::forUser($actor)->authorize('cancel', $invoice);

        return DB::transaction(function () use ($actor, $invoice) {
            $locked = LocalInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor->fresh())->authorize('cancel', $locked);
            $this->reservations->release($locked, $actor);

            return app(LocalInvoiceStateEngine::class)->transition(
                model: $locked,
                target: LocalInvoiceStatus::CANCELLED,
                actor: $actor,
                reason: null,
                metadata: [
                    'event' => 'cancelled',
                ]
            );
        });
    }

    /** A date that passed while the invoice was being revised was not missed by the supplier. */
    private function carriedDeliveryDate(LocalInvoice $invoice): ?string
    {
        $date = $invoice->scheduled_physical_delivery_date?->toDateString();

        return $date !== null && $date < BusinessTime::today()->toDateString()
            ? app(BusinessCalendar::class)->nextDeliveryDate(BusinessTime::today())?->toDateString()
            : $date;
    }

    private function values(array $data): array
    {
        return Arr::only($data, ['invoice_number', 'invoice_date', 'po_number', 'invoice_amount', 'tax_amount', 'tax_invoice_number']);
    }

    /**
     * Shared by submit() and resubmit(): DPP must be positive and the supplier
     * may not route an arbitrary amount through the tax field. PPN must equal
     * DPP x scheme within a 1 IDR rounding tolerance for PKP suppliers.
     * Non-PKP suppliers must use the exempt scheme and exactly zero tax.
     */
    private function consistentTaxAmount(array $data, string $ppnScheme, Supplier $supplier): string
    {
        $invoiceDpp = Money::normalize($data['invoice_amount']);
        if (Money::compare($invoiceDpp, Money::zero()) <= 0) {
            throw ValidationException::withMessages([
                'invoice_amount' => __('local_invoice.validation.dpp_positive'),
            ]);
        }
        if (! $this->vendorMasterService->requiresFakturPajak($supplier)
            && ($ppnScheme !== '0%' || Money::compare($data['tax_amount'] ?? Money::zero(), Money::zero()) !== 0)) {
            throw ValidationException::withMessages([
                'ppn_scheme' => __('local_invoice.validation.non_pkp_no_ppn'),
            ]);
        }
        $calcPpn = Money::multiply($invoiceDpp, match ($ppnScheme) {
            '11%' => '0.11',
            '1.1%' => '0.011',
            default => '0',
        });
        $taxAmount = isset($data['tax_amount']) ? Money::normalize($data['tax_amount']) : $calcPpn;
        if (Money::compare(Money::subtract($taxAmount, $calcPpn), '1.00') > 0
            || Money::compare(Money::subtract($calcPpn, $taxAmount), '1.00') > 0) {
            throw ValidationException::withMessages([
                'tax_amount' => __('local_invoice.validation.tax_consistency', [
                    'expected' => $calcPpn,
                    'scheme' => $ppnScheme,
                ]),
            ]);
        }

        return $taxAmount;
    }
}

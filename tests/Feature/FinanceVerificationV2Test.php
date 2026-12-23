<?php

namespace Tests\Feature;

use App\Models\LocalInvoice;
use App\Models\LocalInvoiceVerification;
use App\Models\Supplier;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\LocalInvoice\InvoicePhysicalReceiptService;
use App\Services\LocalInvoice\InvoiceSubmissionService;
use App\Services\LocalInvoice\InvoiceVerificationService;
use App\Services\LocalInvoice\LocalPoReferenceService;
use App\Services\LocalInvoice\LocalProcurementMasterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class FinanceVerificationV2Test extends TestCase
{
    use RefreshDatabase;

    protected InvoiceSubmissionService $submissionService;

    protected InvoicePhysicalReceiptService $receiptService;

    protected InvoiceVerificationService $verificationService;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        LocalPoReferenceService::clearMockPos();
        $this->submissionService = app(InvoiceSubmissionService::class);
        $this->receiptService = app(InvoicePhysicalReceiptService::class);
        $this->verificationService = app(InvoiceVerificationService::class);
    }

    private function createReadyForVerificationInvoice(): array
    {
        $supplierUser = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::create(['supplier_id' => $supplierUser->id, 'scope' => 'local']);

        Supplier::create([
            'user_id' => $supplierUser->id,
            'company_name' => 'PT Metal Perkasa',
            'vendor_category' => 'Barang',
            'is_pkp' => true,
            'payment_term_days' => 30,
        ]);

        $poOperator = User::factory()->create(['role' => 'finance']);
        $masters = app(LocalProcurementMasterService::class);
        $po = $masters->createPurchaseOrder($poOperator, [
            'supplier_id' => $supplierUser->id,
            'po_number' => 'PO-VERIF-001',
            'po_date' => '2026-09-01',
            'total_amount' => '100000000.00',
        ]);
        $gr = $masters->createGoodsReceipt($poOperator, $po, [
            'gr_number' => 'GR-VERIF-001',
            'gr_date' => '2026-09-02',
            'uom' => 'pcs',
            'qty' => 10.0,
        ]);

        $invoice = $this->submissionService->submit(
            $supplierUser,
            [
                'invoice_number' => 'INV-VERIF-001',
                'invoice_date' => '2026-09-10',
                'local_purchase_order_id' => $po->id,
                'goods_receipt_ids' => [$gr->id],
                'invoice_amount' => 10000000,
                'ppn_scheme' => '11%',
            ],
            [...NativeFileFixtures::invoiceReferences(),
                'invoice' => NativeFileFixtures::upload('inv.pdf', 100),
                'tax_invoice' => NativeFileFixtures::upload('tax.pdf', 100),
                'delivery_note' => NativeFileFixtures::upload('sj.pdf', 100),
            ]
        );

        $finance = User::factory()->create(['role' => 'finance']);
        $receiptQr = URL::signedRoute('receipts.verify-supplier', [
            'receipt' => $invoice->receipt->receipt_number,
            'revision' => $invoice->revision_number,
        ]);
        $invoice = $this->receiptService->recordReceipt($finance, $invoice, scannedReceiptQr: $receiptQr);

        return [$invoice, $finance, $supplierUser];
    }

    public function test_complete_verification_workflow_to_ready_to_pay(): void
    {
        /** @var LocalInvoice $invoice */
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();

        $this->assertSame(LocalInvoice::STATUS_UNDER_VERIFICATION, $invoice->status);

        // 1. Section A: Document & Reference verification
        $sectionA = $this->verificationService->verifySectionA($invoice, [
            'invoice_check' => LocalInvoiceVerification::CHECK_OK,
            'tax_invoice_check' => LocalInvoiceVerification::CHECK_OK,
            'po_check' => LocalInvoiceVerification::CHECK_OK,
            'delivery_note_check' => LocalInvoiceVerification::CHECK_OK,
            'gr_check' => LocalInvoiceVerification::CHECK_OK,
        ], $finance);

        $this->assertTrue($sectionA->is_section_a_passed);
        $this->assertFalse($sectionA->is_locked);

        // 2. Section B: Tax verification (PPN 11%, PPh 23 = 2% of 10,000,000 = 200,000)
        $sectionB = $this->verificationService->verifySectionB($invoice, [
            'ppn_status' => LocalInvoiceVerification::PPN_SESUAI,
            'verified_ppn' => 1100000,
            'pph_23_applicable' => true,
            'pph_23_base' => 10000000,
            'pph_23_rate' => 2.0,
            'pph_23_amount' => 200000,
            'tax_notes' => 'PPh 23 jasa teknik 2% confirmed.',
        ], $finance);

        $this->assertTrue($sectionB->is_section_b_passed);
        $this->assertEquals(200000.0, $sectionB->totalWithholding());
        // Net payable = 10,000,000 + 1,100,000 - 200,000 = 10,900,000
        $this->assertEquals(10900000.0, $sectionB->calculateNetPayable(10000000.0));

        // 3. Lock & Transition to READY_TO_PAY
        $readyToPayInvoice = $this->verificationService->lockAndApprove($invoice, $finance);

        $this->assertSame(LocalInvoice::STATUS_READY_TO_PAY, $readyToPayInvoice->status);
        $this->assertNotNull($readyToPayInvoice->ready_to_pay_at);
        $this->assertTrue($readyToPayInvoice->isReadyToPay());

        $verification = $readyToPayInvoice->currentVerification;
        $this->assertTrue($verification->is_locked);
        $this->assertSame($finance->id, $verification->verified_by);
    }

    public function test_purchasing_and_supplier_cannot_mutate_verification(): void
    {
        [$invoice] = $this->createReadyForVerificationInvoice();

        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $supplier = $invoice->supplier;

        $this->expectException(InvalidArgumentException::class);
        $this->verificationService->verifySectionA($invoice, [
            'invoice_check' => LocalInvoiceVerification::CHECK_OK,
        ], $purchasing);

        $this->expectException(InvalidArgumentException::class);
        $this->verificationService->verifySectionA($invoice, [
            'invoice_check' => LocalInvoiceVerification::CHECK_OK,
        ], $supplier);
    }

    public function test_section_a_not_ok_requires_reason_and_blocks_ready_to_pay(): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();

        // NOT OK without reason must fail validation
        $this->expectException(InvalidArgumentException::class);
        $this->verificationService->verifySectionA($invoice, [
            'invoice_check' => LocalInvoiceVerification::CHECK_NOT_OK,
            'invoice_notes' => '', // Empty!
        ], $finance);
    }

    public function test_need_revision_flow_and_resubmission(): void
    {
        [$invoice, $finance, $supplierUser] = $this->createReadyForVerificationInvoice();

        // Request revision with mandatory reason
        $revised = $this->verificationService->requestRevision($invoice, 'Faktur pajak tidak terbaca QR codenya.', $finance);
        $this->assertSame(LocalInvoice::STATUS_NEED_REVISION, $revised->status);

        // Supplier resubmits
        $resubmitted = $this->submissionService->resubmit(
            $supplierUser,
            $revised,
            [
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date->toDateString(),
                // An authoritative invoice must be resubmitted with its PO and the
                // same whole-GR selection it reserved on first submission.
                'local_purchase_order_id' => $invoice->local_purchase_order_id,
                'goods_receipt_ids' => $invoice->goodsReceiptHistories()->pluck('local_goods_receipt_id')->all(),
                'invoice_amount' => $invoice->invoice_amount,
                'tax_amount' => $invoice->tax_amount,
            ],
            [...NativeFileFixtures::invoiceReferences(),
                'invoice' => NativeFileFixtures::upload($invoice->invoice_number.'.pdf', 100),
                'tax_invoice' => NativeFileFixtures::upload('tax_v2.pdf', 100),
                'delivery_note' => NativeFileFixtures::upload('sj_v2.pdf', 100),
            ]
        );

        // Resubmission returns invoice to WAITING_PHYSICAL_DOCUMENT, increments revision to 2, and resets physical receipt
        $this->assertSame(LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, $resubmitted->status);
        $this->assertSame(2, $resubmitted->revision_number);
        $this->assertNull($resubmitted->cashier_received_at);
        $this->assertCount(2, $resubmitted->revisions);
    }

    public function test_finance_dashboard_renders_successfully(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $response = $this->actingAs($finance)->get(route('finance.dashboard'));
        $response->assertOk();
        $response->assertSee('Payment Forecast');
        $response->assertSee(__('finance.labels.ready_accumulation'));

        $this->actingAs($finance)->get(route('finance.invoices.index'))->assertOk();
        $this->actingAs($finance)->get(route('finance.drp.supplier'))->assertOk();
        $this->actingAs($finance)->get(route('finance.master-invoices'))->assertOk();
        $this->actingAs($finance)->get(route('finance.vendor-master.index'))->assertOk();
    }

    public function test_invoice_is_overdue_method_and_detail_views_render(): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);

        // Future due date -> not overdue
        $invoice->update(['due_date' => today()->addDays(10)]);
        $this->assertFalse($invoice->isOverdue());
        $this->assertFalse($invoice->is_overdue);

        // Past due date & unpaid -> overdue
        $invoice->update(['due_date' => today()->subDays(5)]);
        $this->assertTrue($invoice->isOverdue());
        $this->assertTrue($invoice->is_overdue);

        // Paid -> not overdue
        $invoice->update(['status' => LocalInvoice::STATUS_PAID]);
        $this->assertFalse($invoice->isOverdue());

        // Reset to WAITING_PHYSICAL_DOCUMENT and past due date
        $invoice->update(['status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, 'due_date' => today()->subDays(2)]);

        // Detail view in Finance renders OK
        $this->actingAs($finance)->get(route('finance.invoices.show', $invoice))->assertOk();

        // Read-only detail view in Purchasing renders OK
        $this->actingAs($purchasing)->get(route('purchasing.local-invoices.show', $invoice))->assertOk();
    }

    public function test_pkp_supplier_cannot_use_not_applicable_for_tax_invoice(): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(__('local_invoice.validation.pkp_tax_required'));

        $this->verificationService->verifySectionA($invoice, [
            'invoice_check' => LocalInvoiceVerification::CHECK_OK,
            'tax_invoice_check' => LocalInvoiceVerification::CHECK_NOT_APPLICABLE,
            'po_check' => LocalInvoiceVerification::CHECK_OK,
            'delivery_note_check' => LocalInvoiceVerification::CHECK_OK,
            'gr_check' => LocalInvoiceVerification::CHECK_OK,
        ], $finance);
    }

    public function test_barang_vendor_cannot_use_not_applicable_for_surat_jalan(): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(__('local_invoice.validation.goods_dn_required'));

        $this->verificationService->verifySectionA($invoice, [
            'invoice_check' => LocalInvoiceVerification::CHECK_OK,
            'tax_invoice_check' => LocalInvoiceVerification::CHECK_OK,
            'po_check' => LocalInvoiceVerification::CHECK_OK,
            'delivery_note_check' => LocalInvoiceVerification::CHECK_NOT_APPLICABLE,
            'gr_check' => LocalInvoiceVerification::CHECK_OK,
        ], $finance);
    }

    public function test_tidak_sesuai_ppn_requires_corrected_amount_and_notes(): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();

        $this->verificationService->verifySectionA($invoice, [
            'invoice_check' => LocalInvoiceVerification::CHECK_OK,
            'tax_invoice_check' => LocalInvoiceVerification::CHECK_OK,
            'po_check' => LocalInvoiceVerification::CHECK_OK,
            'delivery_note_check' => LocalInvoiceVerification::CHECK_OK,
            'gr_check' => LocalInvoiceVerification::CHECK_OK,
        ], $finance);

        // Missing notes must throw
        try {
            $this->verificationService->verifySectionB($invoice, [
                'ppn_status' => LocalInvoiceVerification::PPN_TIDAK_SESUAI,
                'verified_ppn' => 990000,
                'tax_notes' => '',
            ], $finance);
            $this->fail('Expected InvalidArgumentException for empty notes');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(__('local_invoice.validation.ppn_notes'), $e->getMessage());
        }

        // Missing verified_ppn must throw
        try {
            $this->verificationService->verifySectionB($invoice, [
                'ppn_status' => LocalInvoiceVerification::PPN_TIDAK_SESUAI,
                'verified_ppn' => null,
                'tax_notes' => 'Corrected note',
            ], $finance);
            $this->fail('Expected InvalidArgumentException for missing verified_ppn');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(__('local_invoice.validation.corrected_ppn'), $e->getMessage());
        }
    }

    public function test_verify_section_a_and_b_ajax_and_redirect_behavior(): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();

        // 1. AJAX Section A
        $responseA = $this->actingAs($finance)->postJson(route('finance.invoices.verify-section-a', $invoice), [
            'invoice_check' => 'OK',
            'tax_invoice_check' => 'OK',
            'po_check' => 'OK',
            'delivery_note_check' => 'OK',
            'gr_check' => 'OK',
        ]);

        $responseA->assertOk()
            ->assertJson([
                'success' => true,
                'section' => 'A',
                'is_section_a_passed' => true,
                'can_approve' => false,
            ]);

        // 2. AJAX Section B
        $responseB = $this->actingAs($finance)->postJson(route('finance.invoices.verify-section-b', $invoice), [
            'ppn_status' => 'SESUAI',
            'verified_ppn' => 1100000,
            'pph_23_applicable' => false,
        ]);

        $responseB->assertOk()
            ->assertJson([
                'success' => true,
                'section' => 'B',
                'is_section_b_passed' => true,
                'can_approve' => true,
            ]);

        // 3. Non-AJAX redirect includes anchor
        $responseRedirectA = $this->actingAs($finance)->post(route('finance.invoices.verify-section-a', $invoice), [
            'invoice_check' => 'OK',
            'tax_invoice_check' => 'OK',
            'po_check' => 'OK',
            'delivery_note_check' => 'OK',
            'gr_check' => 'OK',
        ]);

        $responseRedirectA->assertRedirect(route('finance.invoices.show', $invoice).'#section-a');
    }

    public static function nonPositiveNetPayableCases(): array
    {
        return [
            'zero net' => [['pph_23_applicable' => true, 'pph_23_amount' => '11100000.00']],
            'negative net' => [['pph_23_applicable' => true, 'pph_23_amount' => '11100000.01']],
            'combined withholding' => [[
                'pph_23_applicable' => true, 'pph_23_amount' => '2000000.00',
                'pph_4_2_applicable' => true, 'pph_4_2_amount' => '4000000.00',
                'pph_21_applicable' => true, 'pph_21_amount' => '5100000.00',
            ]],
            'calculated withholding' => [['pph_23_applicable' => true, 'pph_23_base' => '11100000.00', 'pph_23_rate' => '100.00']],
            'corrected PPN' => [[
                'ppn_status' => 'TIDAK_SESUAI', 'verified_ppn' => '990000.00', 'tax_notes' => 'Corrected PPN.',
                'pph_21_applicable' => true, 'pph_21_amount' => '10990000.00',
            ]],
        ];
    }

    #[DataProvider('nonPositiveNetPayableCases')]
    public function test_section_b_rejects_non_positive_net_payable_atomically(array $data): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();
        $verification = $this->verificationService->verifySectionA($invoice, [], $finance);
        $before = $verification->getAttributes();

        try {
            $this->verificationService->verifySectionB($invoice, $data + ['ppn_status' => 'SESUAI'], $finance);
            $this->fail('Section B accepted a non-positive net payable.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(__('local_invoice.validation.net_payable_positive'), $exception->getMessage());
        }

        $this->assertSame($before, $verification->fresh()->getAttributes());
        $this->assertFalse($verification->fresh()->is_section_b_passed);
        $this->assertSame(LocalInvoice::STATUS_UNDER_VERIFICATION, $invoice->fresh()->status);
    }

    public function test_section_b_accepts_a_positive_one_cent_net_payable(): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();
        $this->verificationService->verifySectionA($invoice, [], $finance);

        $verification = $this->verificationService->verifySectionB($invoice, [
            'ppn_status' => 'SESUAI', 'pph_23_applicable' => true, 'pph_23_amount' => '11099999.99',
        ], $finance);

        $this->assertTrue($verification->is_section_b_passed);
        $this->assertSame('0.01', $verification->netPayableExact($invoice->invoice_amount));
    }

    public function test_section_b_rejection_returns_json_or_redirect_with_input(): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();
        $verification = $this->verificationService->verifySectionA($invoice, [], $finance);
        $data = ['ppn_status' => 'SESUAI', 'pph_21_applicable' => true, 'pph_21_amount' => '11100000.00'];
        $url = route('finance.invoices.verify-section-b', $invoice);

        $this->actingAs($finance)->postJson($url, $data)->assertUnprocessable()->assertJson([
            'success' => false, 'message' => __('local_invoice.validation.net_payable_positive'),
        ]);
        $this->post($url, $data)->assertRedirect(route('finance.invoices.show', $invoice).'#section-b')
            ->assertSessionHasErrors('general')->assertSessionHasInput('pph_21_amount', '11100000.00');
        $this->assertFalse($verification->fresh()->is_section_b_passed);
    }

    public function test_invalid_section_b_edit_preserves_the_previously_passed_verification(): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();
        $this->verificationService->verifySectionA($invoice, [], $finance);
        $verification = $this->verificationService->verifySectionB($invoice, ['ppn_status' => 'SESUAI'], $finance);
        $before = $verification->getAttributes();

        $this->actingAs($finance)->postJson(route('finance.invoices.verify-section-b', $invoice), [
            'ppn_status' => 'SESUAI', 'pph_4_2_applicable' => true, 'pph_4_2_amount' => '11100000.01',
        ])->assertUnprocessable();

        $this->assertSame($before, $verification->fresh()->getAttributes());
        $this->assertTrue($verification->fresh()->is_section_b_passed);
    }

    public function test_section_a_and_b_are_disabled_and_locked_when_invoice_is_approved_ready_to_pay(): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();

        // 1. Initially in UNDER_VERIFICATION, form inputs are editable and save buttons are present
        $responseInitial = $this->actingAs($finance)->get(route('finance.invoices.show', $invoice));
        $responseInitial->assertOk();
        $responseInitial->assertDontSee('Terkunci (Read-Only)');
        $responseInitial->assertSee(__('finance.actions.save_a'));
        $responseInitial->assertSee(__('finance.actions.save_b'));
        $responseInitial->assertDontSee('<fieldset disabled', false);

        // 2. Perform verification and approve to READY_TO_PAY
        $this->verificationService->verifySectionA($invoice, [
            'invoice_check' => LocalInvoiceVerification::CHECK_OK,
            'tax_invoice_check' => LocalInvoiceVerification::CHECK_OK,
            'po_check' => LocalInvoiceVerification::CHECK_OK,
            'delivery_note_check' => LocalInvoiceVerification::CHECK_OK,
            'gr_check' => LocalInvoiceVerification::CHECK_OK,
        ], $finance);

        $this->verificationService->verifySectionB($invoice, [
            'ppn_status' => LocalInvoiceVerification::PPN_SESUAI,
            'verified_ppn' => 1100000,
            'pph_23_applicable' => true,
            'pph_23_base' => 10000000,
            'pph_23_rate' => 2.0,
            'pph_23_amount' => 200000,
        ], $finance);

        $this->verificationService->lockAndApprove($invoice, $finance);
        $invoice->refresh();

        $this->assertSame(LocalInvoice::STATUS_READY_TO_PAY, $invoice->status);
        $this->assertTrue($invoice->currentVerification->is_locked);

        // 3. Re-visit show page: must be locked
        $responseLocked = $this->actingAs($finance)->get(route('finance.invoices.show', $invoice));
        $responseLocked->assertOk();

        // Must display locked chips and notices
        $responseLocked->assertSee(__('local_invoice.labels.read_only'));
        $responseLocked->assertSee(__('finance.invoice_ui.section_a_locked'));
        $responseLocked->assertSee(__('finance.labels.tax_locked'));

        // Form controls must be inside fieldset disabled
        $responseLocked->assertSee('<fieldset disabled', false);

        // Save buttons and Final Approval button must NOT be present
        $responseLocked->assertDontSee('Simpan Section A');
        $responseLocked->assertDontSee('Simpan Section B');
        $responseLocked->assertDontSee('Kunci & Setujui Ready to Pay');
        $responseLocked->assertDontSee('btn-approve-ready-to-pay');
        $responseLocked->assertDontSee('btn-verify-approve-ready-to-pay');
    }

    public function test_redesigned_verification_workspace_renders_stepper_net_ledger_variance_guard_and_inline_manifest(): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();

        $response = $this->actingAs($finance)->get(route('finance.invoices.show', $invoice));
        $response->assertOk();
        $response->assertSee('data-finance-invoice-verification', false);
        $response->assertSee('data-fv-step="cashier"', false);
        $response->assertSee('data-fv-step="section_a"', false);
        $response->assertSee('data-fv-step="section_b"', false);
        $response->assertSee('data-fv-step="ready"', false);
        $response->assertSee('data-fv-net-ledger', false);
        $response->assertSee('data-fv-docs-manifest', false);
        $response->assertSee('data-fv-mark-all-ok', false);
        $response->assertSee('btn-verify-approve-ready-to-pay', false);
        $response->assertDontSee('target="_blank"', false);
        $response->assertDontSee('<fieldset disabled', false);
        $expectedTotalLabel = rtrim((string) __('local_invoice.form.total_summary'), ': ');
        $response->assertSee('<span class="ui-invoice-verify__kv-label">'.$expectedTotalLabel.'</span>', false);
        $response->assertDontSee('<span class="ui-invoice-verify__kv-label">'.__('local_invoice.form.total_summary').'</span>', false);

        $invoice->update([
            'three_way_match_status' => LocalInvoice::MATCH_VARIANCE_DETECTED,
            'expected_gr_dpp_amount' => '9500000.00',
            'gr_dpp_variance_amount' => '500000.00',
        ]);

        $varianceResponse = $this->actingAs($finance)->get(route('finance.invoices.show', $invoice->fresh()));
        $varianceResponse->assertOk();
        $varianceResponse->assertSee('data-row-variance="true"', false);
        $varianceResponse->assertSee('aria-required="true"', false);
        $varianceResponse->assertSee(__('finance.three_way_match.status.variance_detected'));
        $varianceResponse->assertDontSee('<fieldset disabled', false);
    }

    public function test_waiting_physical_document_renders_infor_cashier_workspace(): void
    {
        [$invoice, $finance] = $this->createReadyForVerificationInvoice();
        $invoice->update(['status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT]);

        $response = $this->actingAs($finance)->get(route('finance.invoices.show', $invoice->fresh()));
        $response->assertOk();
        $response->assertSee('ui-invoice-cashier', false);
        $response->assertSee('id="receipt_qr"', false);
        $response->assertSee('id="cashier-notes"', false);
        $response->assertSee(route('finance.invoices.receive-physical', $invoice), false);
    }

    public function test_verify_ui_translation_keys_match_between_en_and_id(): void
    {
        $enKeys = array_keys(__('finance.verify_ui', [], 'en'));
        $idKeys = array_keys(__('finance.verify_ui', [], 'id'));
        sort($enKeys);
        sort($idKeys);

        $this->assertNotEmpty($enKeys);
        $this->assertSame($enKeys, $idKeys);
    }
}

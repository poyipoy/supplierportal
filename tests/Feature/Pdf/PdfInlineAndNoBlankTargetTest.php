<?php

namespace Tests\Feature\Pdf;

use App\Models\Department;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\FileInspection;
use App\Models\GaClaim;
use App\Models\GaClaimDocument;
use App\Models\GaClaimReceipt;
use App\Models\LocalInvoice;
use App\Models\LocalInvoiceReceipt;
use App\Models\LocalInvoiceVoucher;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\Supplier;
use App\Models\SupplierMasterDocument;
use App\Models\SupplierScope;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class PdfInlineAndNoBlankTargetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
    }

    public function test_local_invoice_settlement_voucher_stream_applies_same_origin_framing_and_download_flag(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::firstOrCreate(['supplier_id' => $supplier->id, 'scope' => 'local']);

        $batch = PaymentBatch::create([
            'batch_number' => 'DRP/TEST/001',
            'batch_type' => PaymentBatch::TYPE_SUPPLIER,
            'status' => PaymentBatch::STATUS_FINALIZED,
            'created_by' => $finance->id,
        ]);

        $group = $batch->groups()->create([
            'payee_type' => 'supplier',
            'payee_id' => $supplier->id,
            'payee_name' => 'PT Lokal Tes',
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'PT Lokal Tes',
            'subtotal_amount' => 1000000,
            'bank_fee' => 0,
            'net_payment_amount' => 1000000,
            'status' => PaymentGroup::STATUS_UNPAID,
        ]);

        $invoice = LocalInvoice::create([
            'submission_number' => 'SUB/TEST/001',
            'supplier_id' => $supplier->id,
            'po_number' => 'PO-TEST-001',
            'invoice_number' => 'INV-TEST-001',
            'invoice_date' => BusinessTime::today()->toDateString(),
            'due_date' => BusinessTime::today()->addDays(30)->toDateString(),
            'transaction_type' => 'BARANG',
            'invoice_amount' => '1000000.00',
            'tax_amount' => '0.00',
            'status' => LocalInvoice::STATUS_READY_TO_PAY,
            'submitted_by' => $supplier->id,
            'submitted_at' => BusinessTime::now(),
            'revision_number' => 1,
        ]);

        $item = $group->items()->create([
            'payable_type' => LocalInvoice::class,
            'payable_id' => $invoice->id,
            'amount' => 1000000,
            'subtotal_amount' => 1000000,
            'tax_amount' => 0,
            'total_amount' => 1000000,
            'item_reference' => $invoice->invoice_number,
            'status' => PaymentItem::STATUS_ACTIVE,
        ]);

        $voucher = LocalInvoiceVoucher::create([
            'voucher_number' => 'VCH-TEST-001',
            'voucher_date' => BusinessTime::today()->toDateString(),
            'payment_method' => 'BANK',
            'local_invoice_id' => $invoice->id,
            'payment_batch_id' => $batch->id,
            'payment_group_id' => $group->id,
            'payment_item_id' => $item->id,
            'dpp_snapshot' => 1000000,
            'ppn_snapshot' => 0,
            'pph_snapshot' => 0,
            'net_payable_snapshot' => 1000000,
            'amount' => 1000000,
            'bank_name_snapshot' => 'BCA',
            'bank_account_snapshot' => '1234567890',
            'bank_account_holder_snapshot' => 'PT Lokal Tes',
            'supplier_name_snapshot' => 'PT Lokal Tes',
            'invoice_number_snapshot' => 'INV-TEST-001',
            'po_number_snapshot' => 'PO-TEST-001',
            'gr_references_snapshot' => 'GR-001',
            'terbilang_snapshot' => 'Satu Juta Rupiah',
            'status' => LocalInvoiceVoucher::STATUS_FINAL,
            'finalized_by' => $finance->id,
            'finalized_at' => BusinessTime::now(),
        ]);

        $inline = $this->actingAs($finance)->get(route('finance.vouchers.print', $voucher));
        $inline->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('inline;', (string) $inline->headers->get('Content-Disposition'));
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $inline->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $inline->headers->get('Cache-Control'));

        $download = $this->actingAs($finance)->get(route('finance.vouchers.print', ['voucher' => $voucher, 'download' => 1]));
        $download->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('attachment;', (string) $download->headers->get('Content-Disposition'));
    }

    public function test_qc_and_receipt_pdfs_support_inline_preview_and_preserve_default_download_and_authz(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true]);
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::firstOrCreate(['supplier_id' => $supplier->id, 'scope' => 'local']);
        $otherSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::firstOrCreate(['supplier_id' => $otherSupplier->id, 'scope' => 'local']);

        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => BusinessTime::today()->toDateString(),
            'created_by' => $purchasing->id,
        ]);

        $importSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::query()->where('supplier_id', $importSupplier->id)->delete();
        SupplierScope::query()->create(['supplier_id' => $importSupplier->id, 'scope' => 'import']);

        $po = PurchaseOrder::create([
            'supplier_id' => $importSupplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/QC/TEST/001',
            'status' => 'active',
            'created_by' => $purchasing->id,
            'estimated_arrival' => BusinessTime::today()->addDays(7)->toDateString(),
        ]);

        $inspection = QcInspection::create([
            'po_id' => $po->id,
            'inspected_by' => $qc->id,
            'status' => 'ok',
            'inspected_at' => BusinessTime::now(),
        ]);

        $qcDefault = $this->actingAs($qc)->get(route('shared.pdf.qc-inspection', $inspection));
        $qcDefault->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('attachment;', (string) $qcDefault->headers->get('Content-Disposition'));

        $qcInline = $this->actingAs($qc)->get(route('shared.pdf.qc-inspection', ['id' => $inspection, 'inline' => 1]));
        $qcInline->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('inline;', (string) $qcInline->headers->get('Content-Disposition'));
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $qcInline->headers->get('Content-Security-Policy'));

        $this->actingAs($importSupplier)->get(route('shared.pdf.qc-inspection', ['id' => $inspection, 'inline' => 1]))->assertForbidden();

        // Local Invoice Receipt PDF (?inline=1 vs default download + IDOR isolation)
        $invoice = LocalInvoice::create([
            'submission_number' => 'SUB/RCP/001',
            'supplier_id' => $supplier->id,
            'po_number' => 'PO-RCP-001',
            'invoice_number' => 'INV-RCP-001',
            'invoice_date' => BusinessTime::today()->toDateString(),
            'due_date' => BusinessTime::today()->addDays(30)->toDateString(),
            'transaction_type' => 'BARANG',
            'invoice_amount' => '1000000.00',
            'tax_amount' => '110000.00',
            'status' => LocalInvoice::STATUS_UNDER_VERIFICATION,
            'submitted_by' => $supplier->id,
            'submitted_at' => BusinessTime::now(),
            'revision_number' => 0,
        ]);
        LocalInvoiceReceipt::create([
            'local_invoice_id' => $invoice->id,
            'receipt_number' => 'RCPT/TEST/001',
            'issued_at' => BusinessTime::now(),
        ]);

        $invDefault = $this->actingAs($supplier)->get(route('local-supplier.invoices.receipt.print', $invoice));
        $invDefault->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('attachment;', (string) $invDefault->headers->get('Content-Disposition'));

        $invInline = $this->actingAs($supplier)->get(route('local-supplier.invoices.receipt.print', ['invoice' => $invoice, 'inline' => 1]));
        $invInline->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('inline;', (string) $invInline->headers->get('Content-Disposition'));
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $invInline->headers->get('Content-Security-Policy'));

        $this->actingAs($otherSupplier)->get(route('local-supplier.invoices.receipt.print', ['invoice' => $invoice, 'inline' => 1]))->assertForbidden();

        // GA Claim Receipt PDF (?inline=1 vs default download)
        $department = Department::create(['name' => 'GA Test Dept', 'is_active' => true]);
        $employee = Employee::create([
            'name' => 'Ani GA',
            'department' => 'GA Test Dept',
            'department_id' => $department->id,
            'bank_name' => 'BCA',
            'account_number' => '9876543210',
            'account_holder_name' => 'Ani GA',
            'is_active' => true,
        ]);
        $claim = GaClaim::create([
            'claim_number' => 'GAC/TEST/001',
            'employee_id' => $employee->id,
            'department_id' => $department->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => BusinessTime::today()->toDateString(),
            'amount' => '250000.00',
            'description' => 'Transport receipt test',
            'status' => GaClaim::STATUS_SUBMITTED,
            'submitted_by' => $finance->id,
            'submitted_at' => BusinessTime::now(),
        ]);
        GaClaimReceipt::create([
            'ga_claim_id' => $claim->id,
            'receipt_number' => 'GARC/TEST/001',
            'issued_at' => BusinessTime::now(),
        ]);

        $gaDefault = $this->actingAs($finance)->get(route('ga.claims.receipt.print', $claim));
        $gaDefault->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('attachment;', (string) $gaDefault->headers->get('Content-Disposition'));

        $gaInline = $this->actingAs($finance)->get(route('ga.claims.receipt.print', ['claim' => $claim, 'inline' => 1]));
        $gaInline->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('inline;', (string) $gaInline->headers->get('Content-Disposition'));
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $gaInline->headers->get('Content-Security-Policy'));
    }

    public function test_ga_and_supplier_master_documents_support_safe_inline_preview_only_for_allowed_mimes(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $stranger = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::firstOrCreate(['supplier_id' => $stranger->id, 'scope' => 'local']);

        $ownerSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::firstOrCreate(['supplier_id' => $ownerSupplier->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $ownerSupplier->id,
            'company_name' => 'PT Legal Aman',
            'category' => 'Barang',
            'vendor_category' => 'Barang',
            'is_pkp' => true,
            'payment_term_days' => 30,
        ]);

        $pdfBytes = NativeFileFixtures::pdf('Legal & Claim Document');
        $pdfPath = 'docs/test-safe.pdf';
        Storage::disk('private')->put($pdfPath, $pdfBytes);
        $pdfInspection = FileInspection::create([
            'file_path' => $pdfPath,
            'profile' => 'upload',
            'status' => 'VALIDATED',
            'policy_version' => 'v1',
            'file_size' => strlen($pdfBytes),
            'file_type' => 'application/pdf',
            'sha256' => hash('sha256', $pdfBytes),
            'metadata' => [],
        ]);

        $xlsxBytes = "PK\x03\x04dummy-xlsx";
        $xlsxPath = 'docs/test-sheet.xlsx';
        Storage::disk('private')->put($xlsxPath, $xlsxBytes);
        $xlsxInspection = FileInspection::create([
            'file_path' => $xlsxPath,
            'profile' => 'upload',
            'status' => 'VALIDATED',
            'policy_version' => 'v1',
            'file_size' => strlen($xlsxBytes),
            'file_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'sha256' => hash('sha256', $xlsxBytes),
            'metadata' => [],
        ]);

        $department = Department::create(['name' => 'Ops', 'is_active' => true]);
        $employee = Employee::create([
            'name' => 'Dedi',
            'department' => 'Ops',
            'department_id' => $department->id,
            'bank_name' => 'BCA',
            'account_number' => '1122334455',
            'account_holder_name' => 'Dedi',
            'is_active' => true,
        ]);
        $claim = GaClaim::create([
            'claim_number' => 'GAC/DOC/001',
            'employee_id' => $employee->id,
            'department_id' => $department->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => BusinessTime::today()->toDateString(),
            'amount' => '150000.00',
            'description' => 'Doc test',
            'status' => GaClaim::STATUS_SUBMITTED,
            'submitted_by' => $finance->id,
            'submitted_at' => BusinessTime::now(),
        ]);

        $gaPdf = GaClaimDocument::create([
            'ga_claim_id' => $claim->id,
            'revision_number' => 1,
            'document_type' => 'settlement_receipt',
            'file_path' => $pdfPath,
            'original_filename' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => strlen($pdfBytes),
            'uploaded_by' => $finance->id,
            'file_inspection_id' => $pdfInspection->id,
        ]);
        $gaXlsx = GaClaimDocument::create([
            'ga_claim_id' => $claim->id,
            'revision_number' => 1,
            'document_type' => 'supporting',
            'file_path' => $xlsxPath,
            'original_filename' => 'rincian.xlsx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'file_size' => strlen($xlsxBytes),
            'uploaded_by' => $finance->id,
            'file_inspection_id' => $xlsxInspection->id,
        ]);

        $masterPdf = SupplierMasterDocument::create([
            'supplier_id' => $ownerSupplier->id,
            'document_type' => SupplierMasterDocument::TYPE_NPWP,
            'file_path' => $pdfPath,
            'original_filename' => 'npwp.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => strlen($pdfBytes),
            'uploaded_by' => $ownerSupplier->id,
            'file_inspection_id' => $pdfInspection->id,
        ]);

        // GA Claim Document: default attachment; ?inline=1 inline for PDF, forced attachment for XLSX; stranger 403
        $this->actingAs($finance)->get(route('ga-claim-documents.show', $gaPdf))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=settlement_receipt_receipt.pdf');

        $gaInline = $this->actingAs($finance)->get(route('ga-claim-documents.show', ['document' => $gaPdf, 'inline' => 1]));
        $gaInline->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertStringStartsWith('inline;', (string) $gaInline->headers->get('Content-Disposition'));
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $gaInline->headers->get('Content-Security-Policy'));

        $gaXlsxInline = $this->actingAs($finance)->get(route('ga-claim-documents.show', ['document' => $gaXlsx, 'inline' => 1]));
        $gaXlsxInline->assertOk();
        $this->assertStringStartsWith('attachment;', (string) $gaXlsxInline->headers->get('Content-Disposition'));

        $this->actingAs($stranger)->get(route('ga-claim-documents.show', ['document' => $gaPdf, 'inline' => 1]))->assertForbidden();

        // Supplier Master Document: default attachment; ?inline=1 inline for PDF; stranger 403
        $this->actingAs($ownerSupplier)->get(route('supplier-master-documents.show', $masterPdf))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=NPWP_npwp.pdf');

        $masterInline = $this->actingAs($ownerSupplier)->get(route('supplier-master-documents.show', ['document' => $masterPdf, 'inline' => 1]));
        $masterInline->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertStringStartsWith('inline;', (string) $masterInline->headers->get('Content-Disposition'));
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $masterInline->headers->get('Content-Security-Policy'));

        $this->actingAs($stranger)->get(route('supplier-master-documents.show', ['document' => $masterPdf, 'inline' => 1]))->assertForbidden();

        // PrintPreviewController::listReport must include same-origin framing headers
        $listReport = $this->actingAs($finance)->post(route('print-preview.list-report'), [
            'title' => 'Security Frame Test',
            'columns' => [['label' => 'No.', 'align' => 'left']],
            'rows' => [['1']],
            'orientation' => 'portrait',
            'paper' => 'a4',
            'lines' => true,
        ]);
        $listReport->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $listReport->headers->get('Content-Security-Policy'));
    }

    public function test_portal_views_and_grid_builders_never_open_pdfs_receipts_or_documents_in_new_browser_tab(): void
    {
        $bladeFiles = [
            'resources/views/finance/invoices/show.blade.php',
            'resources/views/purchasing/local-vendors/invoice-show.blade.php',
            'resources/views/finance/ga-claims/show.blade.php',
            'resources/views/local-supplier/invoices/receipt.blade.php',
            'resources/views/ga/claims/receipt.blade.php',
            'resources/views/components/payment/branch-header-picker.blade.php',
            'resources/views/finance/vouchers/show.blade.php',
            'resources/views/finance/drp/line-show.blade.php',
            'resources/views/purchasing/po/show.blade.php',
            'resources/views/supplier/po/show.blade.php',
            'resources/views/qc/inspections/show.blade.php',
            'resources/views/components/ui/smart-panel.blade.php',
            'resources/views/components/finance/vendor-bank-proposal.blade.php',
            'resources/views/components/ui/file-upload.blade.php',
            'resources/views/conversations/show.blade.php',
            'resources/views/partials/chat-drawer.blade.php',
            'resources/views/finance/local-procurement/gr-show.blade.php',
            'resources/views/finance/local-procurement/show.blade.php',
            'resources/views/finance/local-procurement/_gr_document.blade.php',
            'resources/views/ga/claims/partials/claim-extras.blade.php',
            'resources/views/local-invoices/partials/_documents_grid.blade.php',
            'resources/views/local-supplier/purchase-orders/show.blade.php',
            'resources/views/local-supplier/supplier-audits/show.blade.php',
            'resources/views/local-supplier/vendor-profile/show.blade.php',
            'resources/views/partials/po-import-documents-and-mtc.blade.php',
            'resources/views/partials/po-sales-contract-panel.blade.php',
            'resources/views/partials/vendor-change-request-modals.blade.php',
            'resources/views/partials/vendor-change-review.blade.php',
            'resources/views/purchasing/claims/show.blade.php',
            'resources/views/supplier/claims/show.blade.php',
            'resources/views/purchasing/quotations/show.blade.php',
            'resources/views/purchasing/shipments/show.blade.php',
            'resources/views/purchasing/supplier-audits/_result-files.blade.php',
            'resources/views/quotations/_items_readonly_table.blade.php',
            'resources/views/shipments/_document_revision.blade.php',
            'resources/views/shipments/_mtc_section.blade.php',
            'resources/views/shipments/_po_mtc_list.blade.php',
            'resources/views/supplier/quotations/create.blade.php',
            'resources/views/supplier/shipments/show.blade.php',
        ];

        foreach ($bladeFiles as $relPath) {
            $contents = file_get_contents(base_path($relPath));
            $this->assertNotFalse($contents, "Missing blade file {$relPath}");
            $this->assertDoesNotMatchRegularExpression('/\btarget\s*=\s*(?:["\']_blank["\']|_blank\b)/i', $contents, "{$relPath} must not contain target=_blank");
            $this->assertStringNotContainsString('data-pdf-confirm', $contents, "{$relPath} must not retain data-pdf-confirm");
        }

        // local-invoices/detail.blade.php keeps _blank ONLY for external Gmail/Outlook/WhatsApp links, never for attachments/documents.
        $detailHtml = file_get_contents(base_path('resources/views/local-invoices/detail.blade.php'));
        $this->assertDoesNotMatchRegularExpression('/(?:attachments\.show|local-invoice-documents\.show)[^>]*target\s*=\s*["\']_blank["\']/s', $detailHtml);

        $appLayout = file_get_contents(base_path('resources/views/layouts/app.blade.php'));
        $this->assertStringNotContainsString('a[href*="/pdf/"][data-pdf-confirm]', $appLayout);
        $this->assertStringNotContainsString("window.open(pdfBtn.href, '_blank'", $appLayout);

        $grTableController = file_get_contents(base_path('app/Http/Controllers/LocalGoodsReceiptTableController.php'));
        $this->assertNotFalse($grTableController);
        $this->assertDoesNotMatchRegularExpression('/["\']_blank["\']/', $grTableController, 'LocalGoodsReceiptTableController must not emit _blank document links');

        $gridSources = [
            'app/Http/Controllers/Purchasing/PurchaseOrderController.php',
            'app/Http/Controllers/Supplier/SupplierPurchaseOrderController.php',
            'app/Support/Grid/PaymentVoucherGridBuilder.php',
            'app/Support/Grid/FinanceGaClaimGridBuilder.php',
            'app/Support/Grid/SelfServiceClaimGridBuilder.php',
            'app/Support/Grid/FinanceDetailLocalGrids.php',
            'app/Support/Grid/LocalPurchaseOrderGridBuilder.php',
            'app/Support/Grid/MmtSatelliteLocalGrids.php',
            'app/Support/Grid/MasterRecordLocalGrids.php',
            'app/Support/Grid/FinanceOverpaymentGridBuilder.php',
            'app/Support/Grid/VendorChangeRequestGridBuilder.php',
        ];

        foreach ($gridSources as $relPath) {
            $contents = file_get_contents(base_path($relPath));
            $this->assertNotFalse($contents, "Missing grid source {$relPath}");
            $this->assertDoesNotMatchRegularExpression('/\btarget\s*:\s*[\'"]_blank[\'"]/i', $contents, "{$relPath} must not emit target: '_blank' for PDF or document actions");
        }
    }
}

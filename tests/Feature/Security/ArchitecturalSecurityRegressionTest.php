<?php

namespace Tests\Feature\Security;

use App\Enums\NegotiationStatus;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\Negotiation\NegotiationDecisionRefused;
use App\Exports\PurchaseOrderDetailExport;
use App\Exports\PurchaseRequisitionDetailExport;
use App\Exports\QuotationDetailExport;
use App\Http\Middleware\EnforceSupplierDomain;
use App\Http\Requests\Supplier\StoreQuotationRequest;
use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\ExportJob;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\NegotiationThread;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\ReferencePriceImport;
use App\Models\ReferencePriceRule;
use App\Models\Shipment;
use App\Models\Supplier;
use App\Models\SupplierBankAccount;
use App\Models\SupplierRegistrationAttempt;
use App\Models\SupplierScope;
use App\Models\User;
use App\Policies\AttachmentPolicy;
use App\Policies\QuotationPolicy;
use App\Policies\ShipmentPolicy;
use App\Services\FileSecurity\FileAccessGuard;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\FileSecurity\InodeGuardCleanupService;
use App\Services\FileSecurity\NativeArchiveInspector;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Services\Ga\GaClaimService;
use App\Services\Negotiation\NegotiationDecisionService;
use App\Services\Payment\LocalInvoiceVoucherService;
use App\Services\Payment\PaymentBatchService;
use App\Services\Payment\PaymentTransferGuard;
use App\Services\Pricing\ReferencePriceRuleImportService;
use App\Services\Procurement\QuotationSubmissionService;
use App\Services\SupplierRegistrationService;
use App\Support\BusinessTime;
use App\Support\Negotiation\NegotiationFeatures;
use App\Support\PortalSessionAuthorizer;
use App\Support\Security\InlinePreviewResponse;
use App\Support\SpreadsheetCellSanitizer;
use App\Support\Ui\LookupRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Pdo\Mysql;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;
use ZipArchive;

class ArchitecturalSecurityRegressionTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    /** @var list<string> */
    private array $tempPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->tempPaths as $path) {
            if (is_dir($path)) {
                File::deleteDirectory($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_sec_215_local_invoice_bank_mismatch_blocks_finalize_voucher_and_transfer_export_but_allows_paid_reexport(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::create(['supplier_id' => $supplier->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $supplier->id,
            'company_name' => 'PT Bank Parity',
            'category' => 'Raw Material',
            'is_pkp' => false,
            'payment_term_days' => 30,
        ]);

        $bank = SupplierBankAccount::create([
            'supplier_id' => $supplier->id,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'PT Bank Parity',
            'status' => SupplierBankAccount::STATUS_VERIFIED,
        ]);

        $invoice = LocalInvoice::create([
            'supplier_id' => $supplier->id,
            'submission_number' => 'SUB-PARITY-001',
            'po_number' => 'PO-PARITY-001',
            'invoice_number' => 'INV-PARITY-001',
            'invoice_date' => '2026-10-01',
            'due_date' => '2026-10-31',
            'submitted_at' => now(),
            'invoice_amount' => '100000.00',
            'tax_amount' => '0.00',
            'ppn_scheme' => '0%',
            'status' => LocalInvoice::STATUS_READY_TO_PAY,
        ]);
        $invoice->currentVerification()->create([
            'revision_number' => 1,
            'is_section_a_passed' => true,
            'is_section_b_passed' => true,
            'is_locked' => true,
            'verified_ppn' => '0.00',
            'pph_23_applicable' => false,
            'pph_4_2_applicable' => false,
            'pph_21_applicable' => false,
        ]);

        $batch = PaymentBatch::create([
            'batch_number' => 'DRP-PARITY-001',
            'batch_type' => PaymentBatch::TYPE_SUPPLIER,
            'status' => PaymentBatch::STATUS_DRAFT,
            'total_subtotal' => '100000.00',
            'total_bank_fee' => '0.00',
            'total_net_amount' => '100000.00',
            'created_by' => $finance->id,
        ]);
        $group = $batch->groups()->create([
            'payee_type' => 'supplier',
            'payee_id' => $supplier->id,
            'payee_name' => 'PT Bank Parity',
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'PT Bank Parity',
            'subtotal_amount' => '100000.00',
            'bank_fee' => '0.00',
            'net_payment_amount' => '100000.00',
            'status' => PaymentGroup::STATUS_UNPAID,
        ]);
        $item = $group->items()->create([
            'payable_type' => LocalInvoice::class,
            'payable_id' => $invoice->id,
            'amount' => '100000.00',
            'status' => PaymentItem::STATUS_ACTIVE,
        ]);

        // Change active verified bank after DRAFT creation.
        $bank->update(['account_number' => '9999999999']);

        try {
            app(PaymentBatchService::class)->finalizeBatch($batch, $finance);
            $this->fail('Expected finalizeBatch to reject changed supplier bank snapshot.');
        } catch (BusinessRuleException $e) {
            $this->assertSame(__('finance_controls.bank_snapshot'), $e->getMessage());
        }

        $batch->update(['status' => PaymentBatch::STATUS_FINALIZED, 'finalized_by' => $finance->id, 'finalized_at' => now()]);

        try {
            app(LocalInvoiceVoucherService::class)->finalize($item, ['voucher_date' => '2026-10-05', 'payment_method' => 'BANK'], $finance);
            $this->fail('Expected LocalInvoiceVoucherService::finalize to reject changed supplier bank snapshot.');
        } catch (BusinessRuleException $e) {
            $this->assertSame(__('finance_controls.bank_snapshot'), $e->getMessage());
        }

        try {
            DB::transaction(fn () => app(PaymentTransferGuard::class)->lockedBatches([$batch->id]));
            $this->fail('Expected PaymentTransferGuard to reject changed supplier bank snapshot for READY_TO_PAY invoice.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('batch_ids', $e->errors());
        }

        // Already-PAID invoice batches remain re-exportable even if bank changes later.
        $invoice->update(['status' => LocalInvoice::STATUS_PAID]);
        $batch->update(['status' => PaymentBatch::STATUS_PAID]);
        $exportable = DB::transaction(fn () => app(PaymentTransferGuard::class)->lockedBatches([$batch->id]));
        $this->assertCount(1, $exportable);
    }

    public function test_sec_503_upgrade_insecure_requests_only_on_production_https(): void
    {
        $prevEnv = $this->app['env'];
        $this->get('http://adasi-portal.test/login')->assertOk();
        $localPolicy = (string) $this->get('http://adasi-portal.test/login')->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('upgrade-insecure-requests', $localPolicy);

        $this->app['env'] = 'production';
        try {
            $httpPolicy = (string) $this->get('http://adasi-portal.test/login')->headers->get('Content-Security-Policy');
            $this->assertStringNotContainsString('upgrade-insecure-requests', $httpPolicy);

            $httpsPolicy = (string) $this->get('https://adasi-portal.test/login')->headers->get('Content-Security-Policy');
            $this->assertStringContainsString('upgrade-insecure-requests', $httpsPolicy);
        } finally {
            $this->app['env'] = $prevEnv;
        }
    }

    public function test_sec_302_pdf_active_content_and_hex_obfuscation_are_rejected(): void
    {
        $cleanPath = tempnam(sys_get_temp_dir(), 'pdf-clean-');
        $this->tempPaths[] = $cleanPath;
        file_put_contents($cleanPath, NativeFileFixtures::pdf(10));
        FileInspectionService::assertPdfEnvelope($cleanPath);

        foreach (['/JavaScript (alert)', '/J#61vaScript (alert)', '/OpenAction << /S /JS >>', '/Launch << /F (cmd.exe) >>'] as $token) {
            $evilPath = tempnam(sys_get_temp_dir(), 'pdf-evil-');
            $this->tempPaths[] = $evilPath;
            $body = "1 0 obj << /Type /Catalog {$token} >> endobj\n";
            $xrefOffset = strlen("%PDF-1.4\n".$body);
            $pdf = "%PDF-1.4\n{$body}xref\n0 2\n0000000000 65535 f \n0000000009 00000 n \ntrailer << /Size 2 /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";
            file_put_contents($evilPath, $pdf);

            try {
                FileInspectionService::assertPdfEnvelope($evilPath);
                $this->fail("Expected PDF active content token [{$token}] to be rejected.");
            } catch (ValidationException $e) {
                $this->assertSame(__('file_security.errors.pdf'), $e->validator->errors()->first('file'));
            }
        }
    }

    public function test_sec_305_archive_compression_ratio_over_threshold_is_rejected(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'zip-ratio-').'.zip';
        $this->tempPaths[] = $zipPath;

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('bomb.pdf', str_repeat('A', 2 * 1024 * 1024));
        $zip->close();

        $this->expectException(ValidationException::class);
        app(NativeArchiveInspector::class)->inspect($zipPath, 'po_zip');
    }

    public function test_sec_306_and_307_inode_guard_skips_locked_staging_and_blocks_prod_root_override(): void
    {
        $tempRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'arch-inode-'.uniqid('', true);
        $this->tempPaths[] = $tempRoot;
        foreach (InodeGuardCleanupService::ALLOWED_SUBDIRS as $sub) {
            File::ensureDirectoryExists($tempRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $sub));
        }

        $stagingDir = $tempRoot.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'po-documents'.DIRECTORY_SEPARATOR.'staging'.DIRECTORY_SEPARATOR.'batch-active';
        File::ensureDirectoryExists($stagingDir);
        file_put_contents($stagingDir.DIRECTORY_SEPARATOR.'processing.lock', '1');
        $activeFile = $stagingDir.DIRECTORY_SEPARATOR.'in-flight.pdf';
        file_put_contents($activeFile, 'data');
        touch($activeFile, time() - 10800);

        $report = app(InodeGuardCleanupService::class)->sweep($tempRoot, 1, false);
        $this->assertSame(0, $report['deleted_files']);
        $this->assertFileExists($activeFile);

        $prevEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $code = Artisan::call('storage:inode-guard', ['--root' => $tempRoot, '--dry-run' => true]);
            $this->assertSame(1, $code);
        } finally {
            $this->app['env'] = $prevEnv;
        }
    }

    public function test_sec_308_sec_309_sec_310_and_sec_322_sanitizers_and_guards(): void
    {
        // SEC-308: Strip RTLO, control chars, quotes, and semicolons.
        $cleaned = InlinePreviewResponse::safeFilename("inv\u{202E}fdp.exe\";\r\n");
        $this->assertStringNotContainsString("\u{202E}", $cleaned);
        $this->assertStringNotContainsString('"', $cleaned);
        $this->assertStringNotContainsString(';', $cleaned);
        $this->assertStringNotContainsString("\r", $cleaned);

        // SEC-309: UTF-16LE BOM CSV smuggling PHP short tag is rejected.
        $csvPath = tempnam(sys_get_temp_dir(), 'csv-utf16-').'.csv';
        $this->tempPaths[] = $csvPath;
        file_put_contents($csvPath, "\xFF\xFE".mb_convert_encoding('<?= system("id") ?>', 'UTF-16LE', 'UTF-8'));
        try {
            app(FileInspectionService::class)->inspectPath($csvPath, 'evil.csv', 'spreadsheet_import', 'import_file');
            $this->fail('Expected UTF-16LE BOM PHP payload CSV to be rejected.');
        } catch (ValidationException $e) {
            $this->assertSame(__('file_security.errors.type'), $e->validator->errors()->first('import_file'));
        }

        // SEC-310: FileAccessGuard rejects traversal / null-byte / absolute paths.
        $guard = app(FileAccessGuard::class);
        foreach (['../secret.env', '/etc/passwd', "a\0b.pdf", 'dir\\file.pdf'] as $badPath) {
            $doc = new Attachment;
            $doc->file_path = $badPath;
            try {
                $guard->assertReadable($doc);
                $this->fail("Expected FileAccessGuard to reject [{$badPath}].");
            } catch (HttpException $e) {
                $this->assertSame(404, $e->getStatusCode());
            }
        }

        // SEC-322: Zero-width / soft-hyphen Unicode Cf prefixes before formulas are escaped.
        $this->assertSame("'\u{200B}=CMD()", SpreadsheetCellSanitizer::text("\u{200B}=CMD()"));
        $this->assertSame("'\u{00AD}+1+1", SpreadsheetCellSanitizer::text("\u{00AD}+1+1"));
    }

    public function test_sec_318_detail_export_reauthorizes_user_scope_and_reviewer_notes(): void
    {
        $owner = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $otherSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $inactivePurchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => false]);
        $localOnly = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $localOnly->supplierScopes()->delete();
        SupplierScope::create(['supplier_id' => $localOnly->id, 'scope' => 'local']);

        $prExport = new PurchaseRequisitionDetailExport(1);
        $this->assertThrowsHttp(403, fn () => $prExport->authorizeUser($owner));
        $this->assertThrowsHttp(403, fn () => $prExport->authorizeUser($inactivePurchasing));

        $qtExportOther = new QuotationDetailExport(1, $owner->id, false);
        $this->assertThrowsHttp(403, fn () => $qtExportOther->authorizeUser($otherSupplier));

        $qtExportNotes = new QuotationDetailExport(1, $owner->id, true);
        $this->assertThrowsHttp(403, fn () => $qtExportNotes->authorizeUser($owner));

        $poExportLocal = new PurchaseOrderDetailExport(1, $localOnly->id);
        $this->assertThrowsHttp(403, fn () => $poExportLocal->authorizeUser($localOnly));

        $job = ExportJob::create([
            'user_id' => $otherSupplier->id,
            'label' => 'Quotation Detail',
            'export_class' => QuotationDetailExport::class,
            'export_args' => [1, $owner->id, false],
            'file_name' => 'qt.xlsx',
            'format' => 'xlsx',
            'disk' => 'private',
            'status' => ExportJob::STATUS_COMPLETED,
        ]);
        $this->actingAs($otherSupplier)
            ->get(route('exports.download', $job))
            ->assertForbidden();
    }

    public function test_sec_114_lookup_registry_hides_inactive_and_scopes_by_role(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true]);
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);

        $inactiveSupplier = User::factory()->create([
            'name' => 'Inactive Hidden Corp',
            'role' => 'supplier',
            'is_active' => false,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $localSupplier = User::factory()->create(['name' => 'Local Only Corp', 'role' => 'supplier', 'is_active' => true]);
        $localSupplier->supplierScopes()->delete();
        SupplierScope::create(['supplier_id' => $localSupplier->id, 'scope' => 'local']);

        $importSupplier = User::factory()->create(['name' => 'Import Only Corp', 'role' => 'supplier', 'is_active' => true]);

        $registry = app(LookupRegistry::class);
        $adminNames = collect($registry->query($admin, 'suppliers', ['per_page' => 50])['rows'])->pluck('label')->all();
        $this->assertNotContains('Inactive Hidden Corp', $adminNames);
        $this->assertContains('Local Only Corp', $adminNames);
        $this->assertContains('Import Only Corp', $adminNames);

        $qcNames = collect($registry->query($qc, 'suppliers', ['per_page' => 50, 'context' => 'local'])['rows'])->pluck('label')->all();
        $this->assertNotContains('Local Only Corp', $qcNames);
        $this->assertContains('Import Only Corp', $qcNames);

        $financeNames = collect($registry->query($finance, 'suppliers', ['per_page' => 50, 'context' => 'import'])['rows'])->pluck('label')->all();
        $this->assertContains('Local Only Corp', $financeNames);
        $this->assertNotContains('Import Only Corp', $financeNames);
        $this->assertNotNull($inactiveSupplier->id);
    }

    public function test_sec_118_and_sec_119_policies_and_domain_guards_block_inactive_local_and_ga(): void
    {
        $inactive = User::factory()->create(['role' => 'supplier', 'is_active' => false]);
        $localSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $localSupplier->supplierScopes()->delete();
        SupplierScope::create(['supplier_id' => $localSupplier->id, 'scope' => 'local']);
        $ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);

        $quotation = new Quotation;
        $quotation->supplier_id = $localSupplier->id;
        $shipment = new Shipment;
        $shipment->supplier_id = $localSupplier->id;
        $po = new PurchaseOrder;
        $po->supplier_id = $localSupplier->id;
        $attachment = new Attachment;
        $attachment->attachable_type = PurchaseOrder::class;
        $attachment->setRelation('attachable', $po);

        $this->assertFalse((new QuotationPolicy)->viewAny($localSupplier));
        $this->assertFalse((new QuotationPolicy)->view($localSupplier, $quotation));
        $this->assertFalse((new QuotationPolicy)->create($inactive));

        $shipmentPolicy = new ShipmentPolicy;
        $this->assertFalse($shipmentPolicy->before($inactive, 'viewAny'));
        $this->assertFalse($shipmentPolicy->viewAny($localSupplier));
        $this->assertFalse($shipmentPolicy->view($localSupplier, $shipment));

        $attachmentPolicy = new AttachmentPolicy;
        $this->assertFalse($attachmentPolicy->view($inactive, $attachment));
        $this->assertFalse($attachmentPolicy->view($localSupplier, $attachment));

        // PortalSessionAuthorizer & EnforceSupplierDomain block GA on negotiations.*
        Route::middleware(['auth', EnforceSupplierDomain::class])->get('/__test-sec119-neg', fn () => 'ok')->name('negotiations.__test_sec119');
        $this->assertFalse(PortalSessionAuthorizer::canAccess($ga, 'negotiations.__test_sec119'));
        $this->assertFalse(PortalSessionAuthorizer::canAccess($localSupplier, 'negotiations.__test_sec119'));

        $this->actingAs($ga)->get('/__test-sec119-neg')->assertForbidden();
    }

    public function test_sec_101_rejected_reapply_proof_is_rate_limited_and_audited(): void
    {
        $email = 'rejected-sec101@example.test';
        $user = User::factory()->create([
            'email' => $email,
            'role' => 'supplier',
            'is_active' => false,
            'account_status' => User::ACCOUNT_STATUS_REJECTED,
            'password' => 'OriginalPass123!',
        ]);
        SupplierRegistrationAttempt::create([
            'user_id' => $user->id,
            'attempt_number' => 1,
            'status' => SupplierRegistrationAttempt::STATUS_REJECTED,
            'submission_snapshot' => [],
            'submission_checksum' => hash('sha256', 'sec101'),
            'submitted_at' => now()->subDay(),
            'rejected_at' => now()->subHours(2),
            'rejection_reason' => 'Incomplete',
        ]);

        $reapplyKey = 'supplier-reapply-proof:'.hash('sha256', $email);
        RateLimiter::clear($reapplyKey);

        $service = app(SupplierRegistrationService::class);
        $baseData = [
            'email' => $email,
            'company_name' => 'PT Retry',
            'nib' => '1234567890123',
            'npwp' => '01.234.567.8-901.000',
            'password' => 'NewStrongPass123!',
            'previous_password' => 'WrongPassword123!',
        ];

        for ($i = 0; $i < 5; $i++) {
            try {
                $service->submitInitialRegistration($baseData, []);
                $this->fail('Expected rejected reapply proof failure.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('previous_password', $e->errors());
            }
        }

        $this->assertTrue(RateLimiter::tooManyAttempts($reapplyKey, 5));
        $this->assertDatabaseHas('auth_audit_logs', [
            'event' => 'registration_reapply_proof_failed',
            'user_id' => $user->id,
        ]);
    }

    public function test_sec_202_store_quotation_rejects_scientific_notation_and_extreme_prices(): void
    {
        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $prItem = $pr->items()->firstOrFail();

        $request = Request::create('/supplier/quotations', 'POST', [
            'action' => 'submitted',
            'currency' => 'USD',
            'estimated_delivery' => BusinessTime::today()->addDays(7)->toDateString(),
            'payment_terms' => 'Net 30',
            'validity_period' => BusinessTime::today()->addDays(14)->toDateString(),
            'items' => [[
                'pr_item_id' => $prItem->id,
                'is_available' => true,
                'available_qty' => 1,
                'offered_weight_per_unit' => 1,
                'price_per_kg' => '1e-5',
            ]],
        ]);

        $this->expectException(ValidationException::class);
        StoreQuotationRequest::validateFor($request, $pr, app(QuotationSubmissionService::class));
    }

    public function test_sec_203_reference_price_import_refuses_empty_replace_and_ignores_formulas(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        ReferencePriceRule::create([
            'category_key' => '1-10',
            'category_name' => '1-10',
            'dimension_min' => 1,
            'dimension_max' => 10,
            'sort_order' => 1,
            'status' => ReferencePriceRule::STATUS_ACTIVE,
        ]);

        $import = ReferencePriceImport::create([
            'import_type' => ReferencePriceImport::TYPE_RULES,
            'uploaded_by' => $admin->id,
            'source_file_name' => 'empty.xlsx',
            'private_storage_path' => 'private/empty.xlsx',
            'source_file_hash' => hash('sha256', 'empty'),
            'source_sheet' => 'Kategori',
            'import_mode' => ReferencePriceImport::MODE_REPLACE,
            'status' => ReferencePriceImport::STATUS_PREVIEWED,
            'parsed_count' => 0,
            'preview_diff' => [],
        ]);

        try {
            app(ReferencePriceRuleImportService::class)->commit($import, [], $admin);
            $this->fail('Expected empty MODE_REPLACE to be refused.');
        } catch (InvalidArgumentException) {
            $this->assertSame(1, ReferencePriceRule::count());
        }

        // Formula cells in Kategori sheet must not be evaluated.
        $xlsxPath = tempnam(sys_get_temp_dir(), 'ref-formula-').'.xlsx';
        $this->tempPaths[] = $xlsxPath;
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Kategori');
        $sheet->setCellValue('A1', 'Thick/Dia (mm)');
        $sheet->setCellValue('B1', 'Kategori');
        $sheet->setCellValue('A2', 5);
        $sheet->setCellValue('B2', '=1+1');
        $writer = new Xlsx($spreadsheet);
        $writer->setPreCalculateFormulas(false);
        $writer->save($xlsxPath);

        $this->expectException(InvalidArgumentException::class);
        app(ReferencePriceRuleImportService::class)->parseWorkbook($xlsxPath, 'Kategori');
    }

    public function test_sec_204_negotiation_decision_enforces_gate_without_chat_and_does_not_reuse_bound_chat(): void
    {
        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);

        $otherPr = $this->createRequisition();
        $otherQuotation = $this->createQuotation($otherPr);
        $existingChat = Conversation::create([
            'conversable_type' => $pr->getMorphClass(),
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);
        NegotiationThread::forceCreate([
            'pr_id' => $otherPr->id,
            'quotation_id' => $otherQuotation->id,
            'supplier_id' => $this->supplier->id,
            'conversation_id' => $existingChat->id,
            'status' => NegotiationStatus::SUBMITTED->value,
            'current_offer_version' => 1,
        ]);

        $inactiveBuyer = User::factory()->create(['role' => 'purchasing', 'is_active' => false]);
        $req = Request::create('/purchasing/quotations/reject', 'POST', ['expected_offer_version' => 1]);
        $req->setUserResolver(fn () => $inactiveBuyer);

        try {
            app(NegotiationDecisionService::class)->reject($quotation, $req, 'no');
            $this->fail('Expected inactive purchasing user to be blocked.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Valid buyer requesting revision on chatless quotation must refuse cleanly instead
        // of hijacking $existingChat already bound to $otherQuotation's thread (or hitting SQL 1062).
        $buyerReq = Request::create('/purchasing/quotations/request-revision', 'POST', ['expected_offer_version' => 1]);
        $buyerReq->setUserResolver(fn () => $this->purchasing);
        try {
            app(NegotiationDecisionService::class)->requestRevision(
                $quotation,
                $buyerReq,
                'Revise price',
                due: BusinessTime::today()->addDays(5)->toDateString()
            );
            $this->fail('Expected bound conversation reuse to be refused cleanly.');
        } catch (NegotiationDecisionRefused $e) {
            $jsonReq = Request::create('/negotiations/test', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
            $payload = json_decode((string) $e->render($jsonReq)->getContent(), true);
            $this->assertSame('negotiation_locked', $payload['code'] ?? null);
        }
        $this->assertSame(0, $existingChat->messages()->count());
    }

    public function test_sec_213_price_comparison_awards_rejects_over_500_entries(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $awards = array_fill(1, 501, 1);

        $this->actingAs($purchasing)
            ->postJson(route('purchasing.comparison.save-awards'), [
                'pr_id' => 'dummy',
                'awards' => $awards,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['awards']);
    }

    public function test_sec_214_and_sec_217_ga_resubmit_and_settlement_evidence_guards(): void
    {
        $employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $dept = Department::create(['name' => 'GA Test Dept', 'code' => 'GAT', 'is_active' => true]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'name' => 'Emp Test',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BCA',
            'account_number' => '11223344',
            'account_holder_name' => 'Emp Test',
            'is_active' => true,
        ]);
        $bank = EmployeeBankAccount::where('employee_id', $employee->id)->first()
            ?? EmployeeBankAccount::create([
                'employee_id' => $employee->id,
                'bank_name' => 'BCA',
                'account_number' => '11223344',
                'account_holder_name' => 'Emp Test',
                'is_primary' => true,
                'is_active' => true,
            ]);

        // SEC-214: Voucher-issuing Entertainment Sales claim cannot switch claim_type on resubmit.
        $entClaim = GaClaim::create([
            'claim_number' => 'CLM-ENT-SEC214',
            'employee_id' => $employee->id,
            'department_id' => $dept->id,
            'employee_bank_account_id' => $bank->id,
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'claim_date' => BusinessTime::today()->toDateString(),
            'amount' => '500000.00',
            'status' => GaClaim::STATUS_NEED_REVISION,
            'revision_number' => 1,
            'submitted_by' => $employeeUser->id,
            'submitted_at' => now(),
        ]);
        try {
            app(GaClaimService::class)->resubmitClaim($employeeUser, $entClaim, [
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => BusinessTime::today()->toDateString(),
                'amount' => '500000.00',
            ]);
            $this->fail('Expected switching out of Entertainment Sales on resubmit to be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('claim_type', $e->errors());
        }

        // SEC-217: Advance REFUND settlement requires BusinessTime refund_transfer_date (not future / not missing).
        $advance = GaClaim::create([
            'claim_number' => 'ADV-SEC217',
            'employee_id' => $employee->id,
            'department_id' => $dept->id,
            'employee_bank_account_id' => $bank->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => BusinessTime::today()->toDateString(),
            'amount' => '1000000.00',
            'status' => GaClaim::STATUS_PAID,
            'revision_number' => 1,
            'submitted_by' => $employeeUser->id,
            'submitted_at' => now(),
        ]);
        try {
            app(GaAdvanceSettlementService::class)->submit($employeeUser, $advance, [
                'realization_amount' => '500000.00',
            ], []);
            $this->fail('Expected REFUND settlement without refund_transfer_date to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('refund_transfer_date', $e->errors());
        }
        try {
            app(GaAdvanceSettlementService::class)->submit($employeeUser, $advance, [
                'realization_amount' => '500000.00',
                'refund_transfer_date' => BusinessTime::today()->addDay()->toDateString(),
            ], []);
            $this->fail('Expected REFUND settlement with future BusinessTime refund_transfer_date to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('refund_transfer_date', $e->errors());
        }
        $this->assertSame(0, GaAdvanceSettlement::count());
    }

    public function test_sec_515_sec_516_and_sec_519_oauth_headers_db_ssl_and_audit_key_length(): void
    {
        // SEC-515: /oauth/token emits baseline hardening headers both when SSO is disabled and enabled.
        config()->set('sso.enabled', false);
        $disabledResp = $this->post('/oauth/token');
        $disabledResp->assertNotFound()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $this->assertStringContainsString('no-store', (string) $disabledResp->headers->get('Cache-Control'));

        config()->set('sso.enabled', true);
        $enabledResp = $this->post('/oauth/token');
        $this->assertContains($enabledResp->getStatusCode(), [400, 401, 503]);
        $enabledResp->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $this->assertStringContainsString('no-store', (string) $enabledResp->headers->get('Cache-Control'));

        // SEC-516: config/database.php enables ATTR_SSL_VERIFY_SERVER_CERT when MYSQL_ATTR_SSL_CA is set.
        $prevCaEnv = $_ENV['MYSQL_ATTR_SSL_CA'] ?? null;
        $prevCaServer = $_SERVER['MYSQL_ATTR_SSL_CA'] ?? null;
        $prevCaGet = getenv('MYSQL_ATTR_SSL_CA');
        $_ENV['MYSQL_ATTR_SSL_CA'] = '/etc/ssl/certs/ca-bundle.crt';
        $_SERVER['MYSQL_ATTR_SSL_CA'] = '/etc/ssl/certs/ca-bundle.crt';
        putenv('MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-bundle.crt');
        try {
            $dbConfig = require base_path('config/database.php');
            $verifyConst = PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_VERIFY_SERVER_CERT : \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT;
            $this->assertTrue($dbConfig['connections']['mysql']['options'][$verifyConst]);
            $this->assertTrue($dbConfig['connections']['mariadb']['options'][$verifyConst]);
        } finally {
            if ($prevCaEnv === null) {
                unset($_ENV['MYSQL_ATTR_SSL_CA']);
            } else {
                $_ENV['MYSQL_ATTR_SSL_CA'] = $prevCaEnv;
            }
            if ($prevCaServer === null) {
                unset($_SERVER['MYSQL_ATTR_SSL_CA']);
            } else {
                $_SERVER['MYSQL_ATTR_SSL_CA'] = $prevCaServer;
            }
            if ($prevCaGet === false) {
                putenv('MYSQL_ATTR_SSL_CA');
            } else {
                putenv("MYSQL_ATTR_SSL_CA={$prevCaGet}");
            }
        }

        // SEC-519: NegotiationFeatures rejects < 32 byte audit key in production.
        $prevEnv = $this->app['env'];
        $this->app['env'] = 'production';
        config()->set('negotiation.audit.key_id', 'prod-v1');
        config()->set('negotiation.audit.key', 'short-key-under-32');
        try {
            $this->assertFalse(NegotiationFeatures::hasValidAuditConfiguration());
            config()->set('negotiation.audit.key', str_repeat('k', 32));
            $this->assertTrue(NegotiationFeatures::hasValidAuditConfiguration());
        } finally {
            $this->app['env'] = $prevEnv;
        }
    }

    private function assertThrowsHttp(int $expectedStatus, callable $callback): void
    {
        try {
            $callback();
            $this->fail("Expected HTTP {$expectedStatus}.");
        } catch (HttpException $e) {
            $this->assertSame($expectedStatus, $e->getStatusCode());
        }
    }
}

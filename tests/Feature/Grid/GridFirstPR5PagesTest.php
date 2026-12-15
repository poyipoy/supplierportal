<?php

namespace Tests\Feature\Grid;

use App\Exports\AdvanceMonitoringExport;
use App\Http\Controllers\Ga\GaApprovalController;
use App\Models\Department;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\ExportJob;
use App\Models\GaClaim;
use App\Models\HistoricalBenchmarkLine;
use App\Models\LocalPurchaseOrder;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\ReferencePriceImport;
use App\Models\Supplier;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\SupplierAudit\SupplierAuditAssignmentService;
use App\Services\SupplierAudit\SupplierAuditInvoiceGate;
use App\Support\BusinessTime;
use App\Support\Grid\FinanceGaClaimGridBuilder;
use Database\Seeders\SupplierAuditTemplateSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GridFirstPR5PagesTest extends TestCase
{
    use RefreshDatabase;

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function gridConfigs(DOMXPath $xpath): array
    {
        $configs = [];
        foreach ($xpath->query('//script[@data-adasi-grid-config]') as $script) {
            $decoded = json_decode($script->textContent ?: '', true);
            if (is_array($decoded)) {
                $configs[(string) ($decoded['id'] ?? count($configs))] = $decoded;
            }
        }

        return $configs;
    }

    private function assertGridFirstShell(string $html, int $expectedGrids = 1): DOMXPath
    {
        $xpath = $this->xpath($html);

        $this->assertSame(1, $xpath->query('//h1')->length, 'Expected single <h1> per page.');
        $this->assertSame(0, $xpath->query('//*[contains(@class, "ui-page-header")]')->length, 'Expected no legacy page-header.');
        $this->assertSame(0, $xpath->query('//*[@data-adasi-filter-bar]')->length, 'Expected no legacy filter-bar.');
        $this->assertSame($expectedGrids, $xpath->query('//section[@data-adasi-ag-grid]')->length);
        $this->assertSame($expectedGrids, $xpath->query('//*[@data-adasi-grid-commands]')->length);
        $this->assertSame($expectedGrids, $xpath->query('//*[@data-adasi-grid-find-input]')->length);

        return $xpath;
    }

    private function assertCreateButtonAccessibility(DOMXPath $xpath, string $gridId, string $locale = 'en'): void
    {
        $nodes = $xpath->query('//section[@id="'.$gridId.'"]//*[@data-adasi-grid-commands]//*[@data-adasi-grid-create]');
        $this->assertSame(1, $nodes->length, "Expected exactly one + New command inside grid [$gridId].");

        $node = $nodes->item(0);
        $visible = trim(preg_replace('/\s+/', ' ', $node->textContent ?? '') ?? '');
        $ariaLabel = trim((string) $node->attributes->getNamedItem('aria-label')?->nodeValue);

        $firstWord = explode(' ', $visible)[0] ?? '';
        $this->assertNotSame('', $firstWord);
        if ($locale === 'en') {
            $this->assertTrue(
                str_contains(mb_strtolower($ariaLabel), mb_strtolower($visible)),
                "WCAG 2.5.3 requires accessible name [$ariaLabel] to contain visible text [$visible]."
            );
        }
    }

    private function makeLocalSupplier(
        string $companyName = 'PT Lokal Sejahtera',
        string $vendorCategory = 'Barang',
        bool $isPkp = true,
    ): User {
        $user = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $user->supplierScopes()->delete();
        SupplierScope::create(['supplier_id' => $user->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $user->id,
            'company_name' => $companyName,
            'address' => 'Bekasi',
            'phone' => '021-5550101',
            'npwp' => '01.234.567.8-901.000',
            'category' => $vendorCategory,
            'vendor_category' => $vendorCategory,
            'is_pkp' => $isPkp,
            'payment_term_days' => 30,
        ]);

        return $user->fresh();
    }

    public function test_local_procurement_and_gr_table_migrate_across_finance_and_purchasing(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $localSupplier = $this->makeLocalSupplier('PT <script>lpo()</script> Karya');
        $importSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);

        $po = LocalPurchaseOrder::create([
            'supplier_id' => $localSupplier->id,
            'po_number' => 'LPO/PR5/001',
            'po_date' => '2026-10-15',
            'total_amount' => '1500000.00',
            'currency' => 'IDR',
            'status' => LocalPurchaseOrder::STATUS_OPEN,
        ]);

        foreach ([[$finance, 'finance.local-procurement'], [$purchasing, 'purchasing.local-procurement']] as [$actor, $prefix]) {
            $html = $this->actingAs($actor)
                ->get(route($prefix.'.index', [
                    'q' => 'LPO/PR5',
                    'status' => 'OPEN',
                    'supplier_id' => $localSupplier->hash,
                    'date_from' => '2026-10-01',
                    'date_to' => '2026-10-31',
                ]))
                ->assertOk()
                ->getContent();

            $xpath = $this->assertGridFirstShell($html, 1);
            $this->assertSame(1, $xpath->query('//*[@id="localPoMmtWorkspace"]')->length);
            $this->assertCreateButtonAccessibility($xpath, 'localPoGrid');
            $this->assertSame(
                1,
                $xpath->query('//section[@id="localPoGrid"]//a[@data-adasi-grid-create][@href="'.route($prefix.'.create').'"]')->length
            );

            // Dialog-opening Actions menu items follow D12 ellipsis rule and dialogs remain outside <section>.
            $commandsText = [];
            foreach ($xpath->query('//section[@id="localPoGrid"]//*[@data-adasi-grid-commands]//button[@role="menuitem"][@data-ui-modal-open]') as $btn) {
                $commandsText[] = trim(preg_replace('/\s+/', ' ', $btn->textContent ?? '') ?? '');
            }
            $this->assertCount(4, $commandsText);
            foreach ($commandsText as $label) {
                $this->assertStringEndsWith('…', $label, "Dialog action [$label] must end with ellipsis (D12).");
            }
            $this->assertSame(0, $xpath->query('//section[@id="localPoGrid"]//dialog[not(@data-adasi-grid-shortcuts-dialog or @data-adasi-grid-print-dialog or @data-adasi-search-dialog)]')->length);
            foreach (['uploadPoDocumentModal', 'uploadGrBulkModal', 'localPoImportModal', 'localGrImportModal'] as $modalId) {
                $this->assertSame(1, $xpath->query('//dialog[@id="'.$modalId.'"]')->length);
            }

            $config = $this->gridConfigs($xpath)['localPoGrid'];
            $this->assertSame('LPO/PR5', $config['initialSearch']);
            $this->assertSame([
                'status' => ['op' => 'eq', 'val' => 'OPEN'],
                'po_date' => ['op' => 'between', 'val' => '2026-10-01', 'val_to' => '2026-10-31'],
            ], $config['initialFilters']);
            $this->assertSame(1, $xpath->query('//section[@id="localPoGrid"]//*[@data-adasi-grid-scope-chip="supplier_id"]')->length);
            $this->assertStringNotContainsString('<script>lpo()</script>', $html);
            $this->assertStringContainsString('&lt;script&gt;lpo()&lt;/script&gt;', $html);

            // Show page renders _gr_table with detail command bar and without #poGrFilterBar.
            $showHtml = $this->actingAs($actor)->get(route($prefix.'.show', $po))->assertOk()->getContent();
            $showXpath = $this->xpath($showHtml);
            $this->assertSame(0, $showXpath->query('//*[@id="poGrFilterBar"]')->length);
            $this->assertSame(1, $showXpath->query('//section[@id="poGoodsReceiptsTable"][@data-grid-variant="detail"][@data-grid-command-bar]')->length);
            $this->assertSame(1, $showXpath->query('//section[@id="poGoodsReceiptsTable"]//*[@data-adasi-grid-find-input][@name="search"]')->length);
        }

        // Security checks: raw numeric and import-only supplier rejected with 404; invalid enum returns 422.
        $this->actingAs($finance)->get(route('finance.local-procurement.index', ['supplier_id' => (string) $localSupplier->id]))->assertNotFound();
        $this->actingAs($finance)->get(route('finance.local-procurement.index', ['supplier_id' => $importSupplier->hash]))->assertNotFound();
        $this->actingAs($finance)->getJson(route('finance.local-procurement.index', ['status' => 'BOGUS']))->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_reference_prices_three_server_tab_grids_migrate_cleanly(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        foreach ([[$purchasing, 'purchasing.master-data.reference-prices'], [$admin, 'admin.reference-prices']] as [$actor, $prefix]) {
            // Tab 1: rules
            $rulesHtml = $this->actingAs($actor)->get(route($prefix.'.index', ['tab' => 'rules']))->assertOk()->getContent();
            $rulesXpath = $this->assertGridFirstShell($rulesHtml, 1);
            $this->assertCreateButtonAccessibility($rulesXpath, 'referencePriceRulesGrid');
            $this->assertSame(
                1,
                $rulesXpath->query('//section[@id="referencePriceRulesGrid"]//*[@data-adasi-grid-create][@data-ui-modal-open="#referencePriceAddCategoryModal"]')->length
            );
            $this->assertSame(
                1,
                $rulesXpath->query('//section[@id="referencePriceRulesGrid"]//button[@role="menuitem"][@data-ui-modal-open="#referencePriceImportDialog"]')->length
            );
            $this->assertSame(
                1,
                $rulesXpath->query('//section[@id="referencePriceRulesGrid"]//input[@type="hidden"][@name="tab"][@value="rules"][@data-filter-bar-preserve="true"]')->length
            );

            // Tab 2: benchmark (source, shape, currency as scope chips; Import benchmark… + template in Actions; no + New)
            $benchHtml = $this->actingAs($actor)
                ->get(route($prefix.'.index', [
                    'tab' => 'benchmark',
                    'search' => 'SKD11',
                    'source' => 'imported',
                    'shape' => 'Flat',
                    'po_status' => 'all',
                    'currency' => 'USD',
                ]))
                ->assertOk()
                ->getContent();
            $benchXpath = $this->assertGridFirstShell($benchHtml, 1);
            $this->assertSame(0, $benchXpath->query('//section[@id="referencePriceBenchmarkGrid"]//*[@data-adasi-grid-create]')->length);
            $this->assertSame(1, $benchXpath->query('//section[@id="referencePriceBenchmarkGrid"]//button[@role="menuitem"][@data-ui-modal-open="#benchmarkImportModal"]')->length);
            $importBenchText = trim((string) $benchXpath->query('//section[@id="referencePriceBenchmarkGrid"]//button[@role="menuitem"][@data-ui-modal-open="#benchmarkImportModal"]')->item(0)->textContent);
            $this->assertStringEndsWith('…', $importBenchText);
            $this->assertSame(1, $benchXpath->query('//section[@id="referencePriceBenchmarkGrid"]//a[@role="menuitem"][@href="'.route($prefix.'.benchmark.template').'"]')->length);
            $this->assertSame(1, $benchXpath->query('//section[@id="referencePriceBenchmarkGrid"]//*[@data-adasi-grid-scope-chip="source"]')->length);
            $this->assertSame(1, $benchXpath->query('//section[@id="referencePriceBenchmarkGrid"]//*[@data-adasi-grid-scope-chip="shape"]')->length);
            $this->assertSame(1, $benchXpath->query('//section[@id="referencePriceBenchmarkGrid"]//*[@data-adasi-grid-scope-chip="currency"]')->length);

            // Tab 3: legacy (read-only by default; + New modal only when legacyReferencePriceWritesEnabled is on)
            $legacyHtml = $this->actingAs($actor)
                ->get(route($prefix.'.index', [
                    'tab' => 'legacy',
                    'shape' => 'Round',
                    'status' => 'void',
                    'currency' => 'USD',
                ]))
                ->assertOk()
                ->getContent();
            $legacyXpath = $this->assertGridFirstShell($legacyHtml, 1);
            $this->assertSame(0, $legacyXpath->query('//section[@id="referencePriceLegacyGrid"]//*[@data-adasi-grid-create]')->length);

            config(['procurement.legacy_reference_price_writes_enabled' => true]);
            $legacyWritableHtml = $this->actingAs($actor)
                ->get(route($prefix.'.index', ['tab' => 'legacy']))
                ->assertOk()
                ->getContent();
            $legacyWritableXpath = $this->assertGridFirstShell($legacyWritableHtml, 1);
            $this->assertCreateButtonAccessibility($legacyWritableXpath, 'referencePriceLegacyGrid');
            $this->assertSame(
                1,
                $legacyWritableXpath->query('//section[@id="referencePriceLegacyGrid"]//*[@data-adasi-grid-create][@data-ui-modal-open="#referencePriceCreateModal"]')->length
            );
            config(['procurement.legacy_reference_price_writes_enabled' => false]);
            $legacyConfig = $this->gridConfigs($legacyXpath)['referencePriceLegacyGrid'];
            $this->assertSame([
                'shape' => ['op' => 'eq', 'val' => 'Round'],
                'status' => ['op' => 'eq', 'val' => 'void'],
            ], $legacyConfig['initialFilters']);
            $this->assertSame(1, $legacyXpath->query('//section[@id="referencePriceLegacyGrid"]//*[@data-adasi-grid-scope-chip="currency"]')->length);
        }
    }

    public function test_local_supplier_purchase_orders_shows_audit_block_alert_and_disables_new_command(): void
    {
        $this->seed(SupplierAuditTemplateSeeder::class);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $supplier = $this->makeLocalSupplier('PT Supplier Blocked');

        // Unblocked state: + New links directly to invoice create, Dashboard in References.
        $openHtml = $this->actingAs($supplier)
            ->get(route('local-supplier.purchase-orders.index', ['q' => 'PO-1', 'status' => 'OPEN']))
            ->assertOk()
            ->getContent();
        $openXpath = $this->assertGridFirstShell($openHtml, 1);
        $this->assertCreateButtonAccessibility($openXpath, 'supplierLocalPoGrid');
        $this->assertSame(
            1,
            $openXpath->query('//section[@id="supplierLocalPoGrid"]//a[@data-adasi-grid-create][@href="'.route('local-supplier.invoices.create').'"]')->length
        );
        $this->assertSame(
            1,
            $openXpath->query('//section[@id="supplierLocalPoGrid"]//*[@data-adasi-grid-commands]//a[@href="'.route('local-supplier.dashboard').'"]')->length
        );
        $this->assertSame(0, $openXpath->query('//*[@data-supplier-audit-invoice-block]')->length);
        $openConfig = $this->gridConfigs($openXpath)['supplierLocalPoGrid'];
        $this->assertSame('PO-1', $openConfig['initialSearch']);
        $this->assertSame(['status' => ['op' => 'eq', 'val' => 'OPEN']], $openConfig['initialFilters']);

        // Blocked state: status alert sits above workspace, + New has aria-disabled="true" without href.
        app(SupplierAuditAssignmentService::class)->assign(
            $purchasing,
            [$supplier->id],
            '2026-Q4',
            BusinessTime::today()->subDays(2)->toDateString()
        );
        app(SupplierAuditInvoiceGate::class)->forget();

        $blockedHtml = $this->actingAs($supplier)
            ->get(route('local-supplier.purchase-orders.index'))
            ->assertOk()
            ->getContent();
        $blockedXpath = $this->assertGridFirstShell($blockedHtml, 1);
        $this->assertSame(1, $blockedXpath->query('//*[@data-supplier-audit-invoice-block]')->length);
        $this->assertSame(
            1,
            $blockedXpath->query('//section[@id="supplierLocalPoGrid"]//button[@data-adasi-grid-create][@aria-disabled="true"]')->length
        );
        $this->assertStringNotContainsString('href="'.route('local-supplier.invoices.create').'"', $blockedHtml);
    }

    public function test_finance_ga_claims_legacy_view_and_vendor_master_pages_migrate_cleanly(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->makeLocalSupplier('PT Vendor Bersih');

        // Controller keeps redirect compatibility; migrated Blade template satisfies Grid-First.
        $this->actingAs($finance)->get(route('finance.ga-claims.index'))->assertRedirect(route('finance.payment-vouchers.index', ['tab' => 'claims']));
        $claimsHtml = view('finance.ga-claims.index', [
            'gridColumns' => app(FinanceGaClaimGridBuilder::class)->columnDefinitions(),
            'gridInitialRows' => [],
            'gridInitialPagination' => ['page' => 1, 'per_page' => 25, 'total' => 0, 'last_page' => 1, 'from' => 0, 'to' => 0],
            'gridInitialTotals' => [],
            'gridPageSize' => 25,
            'employees' => collect(),
        ])->render();
        $claimsXpath = $this->assertGridFirstShell($claimsHtml, 1);
        $this->assertSame(
            1,
            $claimsXpath->query('//section[@id="financeGaClaimsGrid"]//*[@data-adasi-grid-commands]//a[@href="'.route('finance.dashboard').'"]')->length
        );
        $this->assertSame(
            1,
            $claimsXpath->query('//section[@id="financeGaClaimsGrid"]//*[@data-adasi-grid-commands]//a[@href="'.route('finance.drp.ga').'"]')->length
        );

        // Finance Vendor Master & Purchasing Local Vendors (P3 W4: Vendors + Pending Change Requests tabs = 2 grids)
        foreach ([
            [$finance, 'finance.vendor-master.index', 'financeVendorsGrid', route('finance.dashboard')],
            [$purchasing, 'purchasing.local-vendors.index', 'purchasingLocalVendorsGrid', route('purchasing.dashboard')],
        ] as [$actor, $routeName, $gridId, $dashUrl]) {
            $html = $this->actingAs($actor)
                ->get(route($routeName, ['q' => 'Bersih', 'vendor_category' => 'Barang', 'is_pkp' => '1']))
                ->assertOk()
                ->getContent();
            $xpath = $this->assertGridFirstShell($html, 2);
            $config = $this->gridConfigs($xpath)[$gridId];
            $this->assertSame('Bersih', $config['initialSearch']);
            $this->assertSame([
                'vendor_category' => ['op' => 'eq', 'val' => 'Barang'],
                'is_pkp' => ['op' => 'eq', 'val' => '1'],
            ], $config['initialFilters']);
            $this->assertStringContainsString($dashUrl, $html);
        }
    }

    public function test_advances_approvals_audits_and_registrations_server_tabs_migrate_cleanly(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $dept = Department::create(['name' => 'Ops <script>dept()</script>', 'is_active' => true]);
        $headEmp = Employee::create([
            'user_id' => $finance->id,
            'name' => 'Head Ops',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BCA',
            'account_number' => '0011223344',
            'account_holder_name' => 'Head Ops',
            'is_active' => true,
        ]);
        $dept->update(['head_employee_id' => $headEmp->id]);

        // 6. Advance Monitoring
        $advHtml = $this->actingAs($finance)
            ->get(route('finance.ga-claims.advances.index', [
                'queue' => 'needs_settlement',
                'q' => 'ADV-001',
                'category' => GaClaim::ADVANCE_PERSONAL,
                'disbursed_from' => '2026-11-01',
                'disbursed_to' => '2026-11-30',
                'department' => $dept->hash,
                'overdue' => '1',
            ]))
            ->assertOk()
            ->getContent();
        $advXpath = $this->assertGridFirstShell($advHtml, 1);
        $this->assertSame(
            1,
            $advXpath->query('//section[@id="financeAdvanceMonitoringGrid"]//*[@data-adasi-grid-commands]//a[@href="'.route('finance.approval-settings.index').'"]')->length
        );
        $this->assertSame(
            1,
            $advXpath->query('//section[@id="financeAdvanceMonitoringGrid"]//*[@data-export-quick][@data-export-for="finance.ga-advances"]')->length
        );
        $this->assertSame(
            1,
            $advXpath->query('//*[@data-export-triggers="external"][@data-export-grid-source="#financeAdvanceMonitoringGrid"]')->length
        );
        $this->assertSame(
            0,
            $advXpath->query('//section[@id="financeAdvanceMonitoringGrid"]//*[@data-export-triggers="external"]')->length
        );
        $advConfig = $this->gridConfigs($advXpath)['financeAdvanceMonitoringGrid'];
        $this->assertSame('ADV-001', $advConfig['initialSearch']);
        $this->assertSame([
            'advance_category' => ['op' => 'eq', 'val' => GaClaim::ADVANCE_PERSONAL],
            'disbursed_on' => ['op' => 'between', 'val' => '2026-11-01', 'val_to' => '2026-11-30'],
        ], $advConfig['initialFilters']);
        $this->assertSame(1, $advXpath->query('//section[@id="financeAdvanceMonitoringGrid"]//*[@data-adasi-grid-scope-chip="department"]')->length);
        $this->assertSame(1, $advXpath->query('//section[@id="financeAdvanceMonitoringGrid"]//*[@data-adasi-grid-scope-chip="overdue"]')->length);
        $this->assertSame(
            1,
            $advXpath->query('//section[@id="financeAdvanceMonitoringGrid"]//input[@type="hidden"][@name="queue"][@value="needs_settlement"][@data-filter-bar-preserve="true"]')->length
        );
        $this->assertStringNotContainsString('<script>dept()</script>', $advHtml);

        // 7. GA Approvals
        $gaAppHtml = $this->actingAs($ga)
            ->get(route('ga.approvals.index', ['tab' => 'history', 'q' => 'Trip', 'type' => GaApprovalController::FILTER_SETTLEMENT]))
            ->assertOk()
            ->getContent();
        $gaAppXpath = $this->assertGridFirstShell($gaAppHtml, 1);
        $gaAppConfig = $this->gridConfigs($gaAppXpath)['gaApprovalsGrid'];
        $this->assertSame('Trip', $gaAppConfig['initialSearch']);
        $this->assertSame(['claim_type' => ['op' => 'eq', 'val' => GaApprovalController::FILTER_SETTLEMENT]], $gaAppConfig['initialFilters']);
        $this->assertSame(1, $gaAppXpath->query('//section[@id="gaApprovalsGrid"]//input[@type="hidden"][@name="tab"][@value="history"][@data-filter-bar-preserve="true"]')->length);
        $this->actingAs($ga)->getJson(route('ga.approvals.index', ['type' => 'INVALID']))->assertUnprocessable()->assertJsonValidationErrors(['type']);

        // 8. Dept Head Approvals
        $dhHtml = $this->actingAs($finance)
            ->get(route('dept-head.approvals.index', [
                'tab' => 'pending',
                'q' => 'Surabaya',
                'claim_type' => GaClaim::CLAIM_TYPES[0],
                'department' => $dept->hash,
                'category' => GaClaim::ADVANCE_PERSONAL,
            ]))
            ->assertOk()
            ->getContent();
        $dhXpath = $this->assertGridFirstShell($dhHtml, 1);
        $dhConfig = $this->gridConfigs($dhXpath)['deptHeadApprovalsGrid'];
        $this->assertSame('Surabaya', $dhConfig['initialSearch']);
        $this->assertSame(['claim_type' => ['op' => 'eq', 'val' => GaClaim::CLAIM_TYPES[0]]], $dhConfig['initialFilters']);
        $this->assertSame(1, $dhXpath->query('//section[@id="deptHeadApprovalsGrid"]//*[@data-adasi-grid-scope-chip="department"]')->length);
        $this->assertSame(1, $dhXpath->query('//section[@id="deptHeadApprovalsGrid"]//*[@data-adasi-grid-scope-chip="category"]')->length);

        // 9. Supplier Audits (Find + New inside swapped queue content, QBE period_label, supplier chip)
        $this->seed(SupplierAuditTemplateSeeder::class);
        $auditSupplier = $this->makeLocalSupplier('PT <script>aud()</script> Nusantara');
        $saHtml = $this->actingAs($purchasing)
            ->get(route('purchasing.supplier-audits.index', [
                'queue' => 'all',
                'period' => '2026-Q4',
                'supplier' => $auditSupplier->hash,
                'search' => 'Nusantara',
            ]))
            ->assertOk()
            ->getContent();
        $saXpath = $this->assertGridFirstShell($saHtml, 1);
        $this->assertCreateButtonAccessibility($saXpath, 'purchasingSupplierAuditsGrid');
        $this->assertSame(
            1,
            $saXpath->query('//section[@id="purchasingSupplierAuditsGrid"]//a[@data-adasi-grid-create][@href="'.route('purchasing.supplier-audits.create').'"]')->length
        );
        $saConfig = $this->gridConfigs($saXpath)['purchasingSupplierAuditsGrid'];
        $this->assertSame('Nusantara', $saConfig['initialSearch']);
        $this->assertSame(['period_label' => ['op' => 'eq', 'val' => '2026-Q4']], $saConfig['initialFilters']);
        $this->assertSame(1, $saXpath->query('//section[@id="purchasingSupplierAuditsGrid"]//*[@data-adasi-grid-scope-chip="supplier"]')->length);
        $this->assertSame(
            1,
            $saXpath->query('//section[@id="purchasingSupplierAuditsGrid"]//input[@type="hidden"][@name="queue"][@value="all"][@data-filter-bar-preserve="true"]')->length
        );
        $this->assertStringNotContainsString('<script>aud()</script>', $saHtml);
        $this->actingAs($purchasing)->get(route('purchasing.supplier-audits.index', ['supplier' => (string) $auditSupplier->id]))->assertNotFound();

        // 10. Supplier Registrations (server status nav preserved, Find enabled, no write actions)
        $regHtml = $this->actingAs($purchasing)
            ->get(route('supplier-registrations.index', ['status' => 'PENDING', 'search' => 'Logam']))
            ->assertOk()
            ->getContent();
        $regXpath = $this->assertGridFirstShell($regHtml, 1);
        $this->assertSame(0, $regXpath->query('//*[@data-adasi-grid-create]')->length);
        $this->assertSame(5, $regXpath->query('//a[@data-server-tab]')->length);
        $this->assertSame('Logam', $this->gridConfigs($regXpath)['supplierRegistrationsGrid']['initialSearch']);
        $this->assertSame(
            1,
            $regXpath->query('//section[@id="supplierRegistrationsGrid"]//input[@type="hidden"][@name="status"][@value="PENDING"][@data-filter-bar-preserve="true"]')->length
        );
    }

    public function test_pr5_review_regressions_qbe_enum_validation_and_security_boundaries(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $otherPurchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);

        // 1. Purchasing Local Vendor QBE eq/neq + active-only localEligible() scoping
        $goodsPkp = $this->makeLocalSupplier('PT Barang PKP', 'Barang', true);
        $serviceNonPkp = $this->makeLocalSupplier('PT Jasa NonPKP', 'Jasa', false);
        $inactiveSupplier = User::factory()->create([
            'name' => 'PT Inactive Vendor',
            'role' => 'supplier',
            'is_active' => false,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        SupplierScope::create(['supplier_id' => $inactiveSupplier->id, 'scope' => 'local']);

        $eqCat = $this->actingAs($purchasing)
            ->getJson(route('purchasing.local-vendors.grid-data', [
                'filters' => ['vendor_category' => ['op' => 'eq', 'val' => 'Barang']],
            ]))
            ->assertOk();
        $eqCatNames = collect($eqCat->json('data'))->pluck('cells.company_name.raw')->all();
        $this->assertSame(['PT Barang PKP'], $eqCatNames);

        $neqPkp = $this->actingAs($purchasing)
            ->getJson(route('purchasing.local-vendors.grid-data', [
                'filters' => ['is_pkp' => ['op' => 'neq', 'val' => '1']],
            ]))
            ->assertOk();
        $neqPkpNames = collect($neqPkp->json('data'))->pluck('cells.company_name.raw')->all();
        $this->assertContains('PT Jasa NonPKP', $neqPkpNames);
        $this->assertNotContains('PT Barang PKP', $neqPkpNames);
        $this->assertNotContains('PT Inactive Vendor', $neqPkpNames);

        // 2. Benchmark po_status QBE eq/neq filtering
        $material = MaterialMaster::create([
            'material_code' => 'SUS304',
            'normalized_code' => 'SUS304',
            'raw_category' => 'Stainless',
            'is_active' => true,
        ]);
        $importSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::firstOrCreate(['supplier_id' => $importSupplier->id, 'scope' => 'import']);
        Supplier::create(['user_id' => $importSupplier->id, 'company_name' => 'PT Import Bench']);
        $period = Period::firstOrCreate(
            ['month' => 2, 'year' => 2026],
            ['name' => 'Feb 2026', 'status' => 'open', 'created_by' => $purchasing->id]
        );
        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $purchasing->id,
            'pr_number' => 'PR-BM-01',
            'status' => 'completed',
        ]);
        $prItem = PrItem::create([
            'pr_id' => $pr->id,
            'material_master_id' => $material->id,
            'material_name' => $material->material_code,
            'shape' => 'Flat',
            'thickness' => 10,
            'width' => 100,
            'length' => 1000,
            'quantity' => 1,
            'weight_needed' => '50.000',
        ]);
        $spotRate = ExchangeRate::firstOrCreate(
            ['currency' => 'IDR', 'valid_from' => '2026-01-01'],
            ['rate_to_idr' => '1.0000', 'created_by' => $purchasing->id]
        );
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $importSupplier->id,
            'exchange_rate_id' => $spotRate->id,
            'currency' => 'IDR',
            'status' => 'accepted',
        ]);
        $qItem = $quotation->items()->create([
            'pr_item_id' => $prItem->id,
            'is_available' => true,
            'available_qty' => 1,
            'available_thickness' => 10,
            'offered_weight_per_unit' => '50.000',
            'price_per_kg' => '55000.0000',
            'amount' => '2750000.0000',
        ]);
        $po = PurchaseOrder::create([
            'po_number' => 'PO-BM-PORTAL',
            'supplier_id' => $importSupplier->id,
            'currency' => 'IDR',
            'exchange_rate_id' => $spotRate->id,
            'created_by' => $purchasing->id,
            'status' => 'completed',
        ]);
        DB::table('po_quotations')->insert([
            'po_id' => $po->id,
            'quotation_id' => $quotation->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        PrItemAward::create([
            'pr_id' => $pr->id,
            'pr_item_id' => $prItem->id,
            'quotation_id' => $quotation->id,
            'quotation_item_id' => $qItem->id,
            'supplier_id' => $importSupplier->id,
            'purchase_order_id' => $po->id,
            'awarded_by' => $purchasing->id,
            'awarded_at' => now(),
        ]);
        HistoricalBenchmarkLine::create([
            'po_number' => 'PO-BM-IMP',
            'po_number_normalized' => HistoricalBenchmarkLine::normalizePoNumber('PO-BM-IMP'),
            'line_no' => 1,
            'po_date' => '2026-10-01',
            'po_datetime_utc' => '2026-10-01 00:00:00',
            'po_year' => 2026,
            'supplier_name' => 'PT Hist Imp',
            'material_master_id' => $material->id,
            'material_code_snapshot' => $material->material_code,
            'shape' => 'Flat',
            'key_dimension' => '10',
            'rounded_dimension' => 10,
            'ordered_weight_kg' => '100.000',
            'currency' => 'IDR',
            'price_per_kg' => '50000.0000',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        $bmEq = $this->actingAs($purchasing)
            ->getJson(route('purchasing.master-data.reference-prices.grid-data', [
                'tab' => 'benchmark',
                'filters' => ['po_status' => ['op' => 'eq', 'val' => 'imported']],
            ]))
            ->assertOk();
        $this->assertSame(['PO-BM-IMP'], collect($bmEq->json('data'))->pluck('cells.po_number.raw')->all());

        $bmNeq = $this->actingAs($purchasing)
            ->getJson(route('purchasing.master-data.reference-prices.grid-data', [
                'tab' => 'benchmark',
                'filters' => ['po_status' => ['op' => 'neq', 'val' => 'imported']],
            ]))
            ->assertOk();
        $bmNeqPos = collect($bmNeq->json('data'))->pluck('cells.po_number.raw')->all();
        $this->assertContains('PO-BM-PORTAL', $bmNeqPos);
        $this->assertNotContains('PO-BM-IMP', $bmNeqPos);

        // 3. Array query parameters reject with 422 instead of HTTP 500
        $this->actingAs($purchasing)
            ->getJson(route('supplier-registrations.index', ['status' => ['PENDING'], 'search' => ['x']]))
            ->assertUnprocessable();
        $this->actingAs($purchasing)
            ->getJson(route('purchasing.master-data.reference-prices.index', ['tab' => ['rules']]))
            ->assertUnprocessable();
        $this->actingAs($purchasing)
            ->getJson(route('purchasing.supplier-audits.grid-data', ['queue' => ['review']]))
            ->assertUnprocessable();

        // 4. Out-of-scope Dept Head department filter & non-local Supplier Audit filter abort 404
        $headedDept = Department::create(['name' => 'Dept A', 'is_active' => true]);
        $otherDept = Department::create(['name' => 'Dept B', 'is_active' => true]);
        $headEmp = Employee::create([
            'user_id' => $purchasing->id,
            'name' => 'Purchasing Head',
            'department' => $headedDept->name,
            'department_id' => $headedDept->id,
            'bank_name' => 'BCA',
            'account_number' => '998877',
            'account_holder_name' => 'Purchasing Head',
            'is_active' => true,
        ]);
        $headedDept->update(['head_employee_id' => $headEmp->id]);

        $this->actingAs($purchasing)
            ->get(route('dept-head.approvals.index', ['department' => $otherDept->hash]))
            ->assertNotFound();
        $this->actingAs($purchasing)
            ->get(route('purchasing.supplier-audits.index', ['supplier' => $inactiveSupplier->hash]))
            ->assertNotFound();

        // 5. Reference price rules importConfirm enforces uploader ownership
        $foreignImport = ReferencePriceImport::create([
            'uploaded_by' => $otherPurchasing->id,
            'import_type' => ReferencePriceImport::TYPE_RULES,
            'import_mode' => ReferencePriceImport::MODE_MERGE,
            'source_file_name' => 'rules.xlsx',
            'source_sheet' => 'Kategori',
            'source_file_hash' => hash('sha256', 'rules'),
            'private_storage_path' => 'reference-price-imports/rules.xlsx',
            'status' => ReferencePriceImport::STATUS_PREVIEWED,
            'parsed_count' => 1,
            'preview_diff' => [
                'valid' => true,
                'candidate_rules' => [
                    ['category_key' => '1-10', 'category_name' => '1-10', 'dimension_min' => 1, 'dimension_max' => 10, 'status' => 'active'],
                ],
            ],
        ]);
        $this->actingAs($purchasing)
            ->postJson(route('purchasing.master-data.reference-prices.rules.import-confirm'), [
                'import_id' => $foreignImport->id,
            ])
            ->assertUnprocessable();

        // 6. ExportDownloadController permits Finance (isLocalOperator) to inspect their AdvanceMonitoringExport
        $exportJob = ExportJob::create([
            'user_id' => $finance->id,
            'export_class' => AdvanceMonitoringExport::class,
            'label' => 'Advance Monitoring',
            'file_name' => 'advances.xlsx',
            'format' => 'xlsx',
            'status' => ExportJob::STATUS_QUEUED,
            'export_args' => [],
        ]);
        $this->actingAs($finance)
            ->getJson(route('exports.status', $exportJob))
            ->assertOk();
    }
}

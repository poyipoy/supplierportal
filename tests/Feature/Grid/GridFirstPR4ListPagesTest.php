<?php

namespace Tests\Feature\Grid;

use App\Enums\GaClaimStatus;
use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\Period;
use App\Models\Supplier;
use App\Models\SupplierScope;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GridFirstPR4ListPagesTest extends TestCase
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
     * @return list<array<string, mixed>>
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
        $expectedStart = __('table.toolbar.new', [], $locale);

        $this->assertStringStartsWith($expectedStart, $visible);
        $this->assertStringStartsWith($expectedStart, $ariaLabel, 'WCAG 2.5.3 requires aria-label to start with visible label text.');
    }

    public function test_periods_claims_and_outstanding_list_pages_follow_pattern_l_contract(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $supplier = User::factory()->create(['role' => 'supplier', 'name' => 'PT <script>alert(1)</script> Steel', 'is_active' => true]);

        // 1. Purchasing Periods (+ New modal trigger, no filter bar)
        $periodsHtml = $this->actingAs($purchasing)->get(route('purchasing.periods.index'))->assertOk()->getContent();
        $periodsXpath = $this->assertGridFirstShell($periodsHtml, 1);
        $this->assertCreateButtonAccessibility($periodsXpath, 'periodsTable');
        $this->assertSame(
            1,
            $periodsXpath->query('//section[@id="periodsTable"]//*[@data-adasi-grid-create][@data-ui-modal-open="#createModal"]')->length
        );
        $this->assertSame(
            0,
            $periodsXpath->query('//section[@id="periodsTable"]//dialog[not(@data-adasi-grid-shortcuts-dialog or @data-adasi-grid-print-dialog or @data-adasi-search-dialog)]')->length
        );
        $this->assertSame(1, $periodsXpath->query('//dialog[@id="createModal"]')->length);

        // 2. Purchasing Material Claims (2 grids in tabs, command bar per grid, no create/export)
        $pClaimsHtml = $this->actingAs($purchasing)->get(route('purchasing.claims.index'))->assertOk()->getContent();
        $pClaimsXpath = $this->assertGridFirstShell($pClaimsHtml, 2);
        $this->assertSame(0, $pClaimsXpath->query('//*[@data-adasi-grid-create]')->length);
        $this->assertSame(1, $pClaimsXpath->query('//div[@role="tablist"][not(ancestor::dialog[@data-adasi-grid-print-dialog])]')->length);

        // 3. Supplier Material Claims (no actions)
        $sClaimsHtml = $this->actingAs($supplier)->get(route('supplier.claims.index'))->assertOk()->getContent();
        $sClaimsXpath = $this->assertGridFirstShell($sClaimsHtml, 1);
        $this->assertSame(0, $sClaimsXpath->query('//*[@data-adasi-grid-create]')->length);

        // 4. Outstanding Materials (Purchasing & Supplier deep-links, scope chip XSS safety & raw id 404)
        $pOutHtml = $this->actingAs($purchasing)
            ->get(route('purchasing.outstanding-materials.index', [
                'search' => 'PO/09/2026',
                'status' => 'overdue',
                'supplier_id' => $supplier->getRouteKey(),
            ]))
            ->assertOk()
            ->getContent();
        $pOutXpath = $this->assertGridFirstShell($pOutHtml, 1);
        $pOutConfig = $this->gridConfigs($pOutXpath)['purchasingOutstandingMaterialsGrid'];
        $this->assertSame('PO/09/2026', $pOutConfig['initialSearch']);
        $this->assertSame(['status' => ['op' => 'eq', 'val' => 'overdue']], $pOutConfig['initialFilters']);
        $this->assertSame(
            1,
            $pOutXpath->query('//section[@id="purchasingOutstandingMaterialsGrid"]//*[@data-adasi-grid-scope-chip="supplier_id"]')->length
        );
        $this->assertStringNotContainsString('<script>alert(1)</script>', $pOutHtml);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $pOutHtml);

        $this->actingAs($purchasing)
            ->get(route('purchasing.outstanding-materials.index', ['supplier_id' => (string) $supplier->id]))
            ->assertNotFound();

        $sOutHtml = $this->actingAs($supplier)
            ->get(route('supplier.outstanding-materials.index', ['search' => 'INV-01', 'status' => 'overdue']))
            ->assertOk()
            ->getContent();
        $sOutXpath = $this->assertGridFirstShell($sOutHtml, 1);
        $sOutConfig = $this->gridConfigs($sOutXpath)['supplierOutstandingMaterialsGrid'];
        $this->assertSame('INV-01', $sOutConfig['initialSearch']);
        $this->assertSame(['status' => ['op' => 'eq', 'val' => 'overdue']], $sOutConfig['initialFilters']);
    }

    public function test_supplier_quotations_period_moves_back_to_references_and_owns_grid_export(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $period = Period::create([
            'name' => 'Period 2026-10',
            'month' => 10,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $purchasing->id,
        ]);

        $html = $this->actingAs($supplier)
            ->get(route('supplier.quotations.period', [
                'period_id' => $period->id,
                'search' => 'COIL',
                'pr_number' => 'REQ-10',
                'status' => 'submitted',
            ]))
            ->assertOk()
            ->getContent();

        $xpath = $this->assertGridFirstShell($html, 1);
        $config = $this->gridConfigs($xpath)['supplierQuotationsPeriodGrid'];
        $this->assertSame('COIL', $config['initialSearch']);
        $this->assertSame([
            'pr_number' => ['op' => 'contains', 'val' => 'REQ-10'],
            'status' => ['op' => 'eq', 'val' => 'submitted'],
        ], $config['initialFilters']);

        $this->assertSame(
            1,
            $xpath->query('//section[@id="supplierQuotationsPeriodGrid"]//*[@data-adasi-grid-commands]//a[@href="'.route('supplier.quotations.index').'"]')->length
        );
        $this->assertSame(
            1,
            $xpath->query('//section[@id="supplierQuotationsPeriodGrid"]//*[@data-export-quick][@data-export-for="supplier.quotations"]')->length
        );
        $this->assertSame(
            1,
            $xpath->query('//*[@data-export-triggers="external"][@data-export-grid-source="#supplierQuotationsPeriodGrid"]')->length
        );
        $this->assertSame(
            0,
            $xpath->query('//section[@id="supplierQuotationsPeriodGrid"]//*[@data-export-triggers="external"]')->length
        );

        $this->actingAs($supplier)
            ->getJson(route('supplier.quotations.period', ['period_id' => $period->id, 'status' => 'bogus']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_admin_users_audit_logs_and_material_hs_code_migrate_cleanly(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $target = User::factory()->create([
            'role' => 'finance',
            'name' => 'Bob <script>xss()</script>',
            'is_active' => true,
        ]);

        // 6. Admin Users
        $usersHtml = $this->actingAs($admin)
            ->get(route('admin.users.index', ['search' => 'Bob', 'role' => 'finance', 'status' => '1']))
            ->assertOk()
            ->getContent();
        $usersXpath = $this->assertGridFirstShell($usersHtml, 1);
        $this->assertCreateButtonAccessibility($usersXpath, 'usersTable');
        $this->assertSame(
            1,
            $usersXpath->query('//section[@id="usersTable"]//a[@data-adasi-grid-create][@href="'.route('admin.users.create').'"]')->length
        );
        $usersConfig = $this->gridConfigs($usersXpath)['usersTable'];
        $this->assertSame('Bob', $usersConfig['initialSearch']);
        $this->assertSame([
            'role' => ['op' => 'eq', 'val' => 'finance'],
            'status' => ['op' => 'eq', 'val' => 'active'],
        ], $usersConfig['initialFilters']);

        // 7. Admin Auth Audit Logs
        $auditHtml = $this->actingAs($admin)
            ->get(route('admin.auth-audit-logs.index', [
                'email' => 'bob@example.com',
                'event' => 'login_failed',
                'user_id' => $target->getRouteKey(),
                'date_from' => '2026-09-01',
                'date_to' => '2026-09-30',
            ]))
            ->assertOk()
            ->getContent();
        $auditXpath = $this->assertGridFirstShell($auditHtml, 1);
        $auditConfig = $this->gridConfigs($auditXpath)['authAuditTable'];
        $this->assertSame('bob@example.com', $auditConfig['initialSearch']);
        $this->assertSame(['event' => ['op' => 'eq', 'val' => 'login_failed']], $auditConfig['initialFilters']);
        $this->assertSame(1, $auditXpath->query('//section[@id="authAuditTable"]//*[@data-adasi-grid-scope-chip="user_id"]')->length);
        $this->assertSame(1, $auditXpath->query('//section[@id="authAuditTable"]//*[@data-adasi-grid-scope-chip="date_from"]')->length);
        $this->assertSame(1, $auditXpath->query('//section[@id="authAuditTable"]//*[@data-adasi-grid-scope-chip="date_to"]')->length);
        $this->assertStringNotContainsString('<script>xss()</script>', $auditHtml);

        $this->actingAs($admin)
            ->getJson(route('admin.auth-audit-logs.index', ['event' => 'invalid_event']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['event']);
        $this->actingAs($admin)
            ->get(route('admin.auth-audit-logs.index', ['user_id' => (string) $target->id]))
            ->assertNotFound();

        // 8. Admin & Purchasing Material HS Code (2 grids, 2 creates, modals outside section)
        foreach ([[$admin, 'admin.material-hs-code.index'], [$purchasing, 'purchasing.master-data.material-hs-code.index']] as [$actor, $routeName]) {
            $matHtml = $this->actingAs($actor)->get(route($routeName))->assertOk()->getContent();
            $matXpath = $this->assertGridFirstShell($matHtml, 2);
            $this->assertCreateButtonAccessibility($matXpath, 'materialsTable');
            $this->assertCreateButtonAccessibility($matXpath, 'rulesTable');
            $this->assertSame(1, $matXpath->query('//section[@id="materialsTable"]//*[@id="btnAddMaterial"][@data-adasi-grid-create]')->length);
            $this->assertSame(1, $matXpath->query('//section[@id="rulesTable"]//*[@id="btnAddRule"][@data-adasi-grid-create]')->length);
            $this->assertSame(1, $matXpath->query('//div[@id="data-quality"]//h2')->length);
            $this->assertSame(0, $matXpath->query('//section[@data-adasi-ag-grid]//dialog[not(@data-adasi-grid-shortcuts-dialog or @data-adasi-grid-print-dialog or @data-adasi-search-dialog)]')->length);
        }
    }

    public function test_ga_employees_self_service_claims_and_overpayments_migrate_cleanly(): void
    {
        $ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $dept = Department::create(['name' => 'Engineering <b>Dept</b>', 'is_active' => true]);

        // 9. GA & Finance Employees
        $gaEmpHtml = $this->actingAs($ga)
            ->get(route('ga.employees.index', [
                'search' => 'Andi',
                'status' => 'active',
                'department' => $dept->hash,
            ]))
            ->assertOk()
            ->getContent();
        $gaEmpXpath = $this->assertGridFirstShell($gaEmpHtml, 1);
        $this->assertCreateButtonAccessibility($gaEmpXpath, 'gaEmployeesGrid');
        $this->assertSame(
            1,
            $gaEmpXpath->query('//section[@id="gaEmployeesGrid"]//*[@data-adasi-grid-create][@data-ui-modal-open="#addEmployeeModal"]')->length
        );
        $this->assertSame(
            1,
            $gaEmpXpath->query('//section[@id="gaEmployeesGrid"]//*[@data-adasi-grid-commands]//a[@href="'.route('ga.dashboard').'"]')->length
        );
        $gaEmpConfig = $this->gridConfigs($gaEmpXpath)['gaEmployeesGrid'];
        $this->assertSame('Andi', $gaEmpConfig['initialSearch']);
        $this->assertSame(['status' => ['op' => 'eq', 'val' => 'active']], $gaEmpConfig['initialFilters']);
        $this->assertSame(1, $gaEmpXpath->query('//section[@id="gaEmployeesGrid"]//*[@data-adasi-grid-scope-chip="department"]')->length);
        $this->assertStringNotContainsString('<b>Dept</b>', $gaEmpHtml);

        $finEmpHtml = $this->actingAs($finance)->get(route('finance.employees.index'))->assertOk()->getContent();
        $finEmpXpath = $this->assertGridFirstShell($finEmpHtml, 1);
        $this->assertSame(
            1,
            $finEmpXpath->query('//section[@id="gaEmployeesGrid"]//*[@data-adasi-grid-commands]//a[@href="'.route('finance.payment-vouchers.index', ['tab' => 'claims']).'"]')->length
        );
        $this->actingAs($ga)
            ->get(route('ga.employees.index', ['department' => (string) $dept->id]))
            ->assertNotFound();

        // 10. Employee Self-Service Claims
        $employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        Employee::create([
            'user_id' => $employeeUser->id,
            'department_id' => $dept->id,
            'department' => $dept->name,
            'name' => 'Active Employee',
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Active Employee',
            'is_active' => true,
        ]);
        $claimType = GaClaim::CLAIM_TYPES[0];
        $claimStatus = GaClaimStatus::values()[0];

        $empClaimsHtml = $this->actingAs($employeeUser)
            ->get(route('employee.claims.index', ['q' => 'CLM', 'status' => $claimStatus, 'claim_type' => $claimType]))
            ->assertOk()
            ->getContent();
        $empClaimsXpath = $this->assertGridFirstShell($empClaimsHtml, 1);
        $this->assertCreateButtonAccessibility($empClaimsXpath, 'selfServiceClaimsGrid');
        $this->assertSame(
            1,
            $empClaimsXpath->query('//section[@id="selfServiceClaimsGrid"]//a[@data-adasi-grid-create][@href="'.route('employee.claims.create').'"]')->length
        );
        $empClaimsConfig = $this->gridConfigs($empClaimsXpath)['selfServiceClaimsGrid'];
        $this->assertSame('CLM', $empClaimsConfig['initialSearch']);
        $this->assertSame([
            'status' => ['op' => 'eq', 'val' => $claimStatus],
            'claim_type' => ['op' => 'eq', 'val' => $claimType],
        ], $empClaimsConfig['initialFilters']);

        $unlinkedUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $unlinkedHtml = $this->actingAs($unlinkedUser)->get(route('employee.claims.index'))->assertOk()->getContent();
        $unlinkedXpath = $this->assertGridFirstShell($unlinkedHtml, 1);
        $this->assertSame(0, $unlinkedXpath->query('//*[@data-adasi-grid-create]')->length);

        $this->actingAs($employeeUser)
            ->getJson(route('employee.claims.index', ['claim_type' => 'INVALID_TYPE']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['claim_type']);

        // 11. Finance Overpayments
        $localSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $localSupplier->supplierScopes()->delete();
        SupplierScope::create(['supplier_id' => $localSupplier->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $localSupplier->id,
            'company_name' => 'PT <script>op()</script> Lokal',
            'category' => 'Raw Material',
            'is_pkp' => false,
            'payment_term_days' => 30,
        ]);

        $importSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);

        $opHtml = $this->actingAs($finance)
            ->get(route('finance.overpayments.index', [
                'q' => 'DRP-2026',
                'status' => 'OPEN',
                'supplier_id' => $localSupplier->hash,
                'date_from' => '2026-09-01',
                'date_to' => '2026-09-30',
            ]))
            ->assertOk()
            ->getContent();
        $opXpath = $this->assertGridFirstShell($opHtml, 1);
        $opConfig = $this->gridConfigs($opXpath)['financeOverpaymentsGrid'];
        $this->assertSame('DRP-2026', $opConfig['initialSearch']);
        $this->assertSame(['status' => ['op' => 'eq', 'val' => 'OPEN']], $opConfig['initialFilters']);
        $this->assertSame(1, $opXpath->query('//section[@id="financeOverpaymentsGrid"]//*[@data-adasi-grid-scope-chip="supplier_id"]')->length);
        $this->assertSame(1, $opXpath->query('//section[@id="financeOverpaymentsGrid"]//*[@data-adasi-grid-scope-chip="date_from"]')->length);
        $this->assertSame(1, $opXpath->query('//section[@id="financeOverpaymentsGrid"]//*[@data-adasi-grid-scope-chip="date_to"]')->length);
        $this->assertStringNotContainsString('<script>op()</script>', $opHtml);
        $this->assertSame(0, $opXpath->query('//section[@id="financeOverpaymentsGrid"]//dialog[not(@data-adasi-grid-shortcuts-dialog or @data-adasi-grid-print-dialog or @data-adasi-search-dialog)]')->length);
        $this->assertSame(1, $opXpath->query('//dialog[@id="settleOverpaymentModal"]')->length);

        $this->actingAs($finance)
            ->getJson(route('finance.overpayments.index', ['status' => 'BOGUS']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
        $this->actingAs($finance)
            ->get(route('finance.overpayments.index', ['supplier_id' => (string) $localSupplier->id]))
            ->assertNotFound();
        $this->actingAs($finance)
            ->get(route('finance.overpayments.index', ['supplier_id' => $importSupplier->hash]))
            ->assertNotFound();
    }
}

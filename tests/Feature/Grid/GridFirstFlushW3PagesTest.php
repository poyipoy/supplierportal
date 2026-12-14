<?php

namespace Tests\Feature\Grid;

use App\Models\Period;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Models\SupplierAudit;
use App\Models\SupplierAuditTemplate;
use App\Models\SupplierGoodsLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GridFirstFlushW3PagesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $purchasing;

    private User $finance;

    private User $importSupplier;

    private User $otherImportSupplier;

    private User $localSupplier;

    private User $otherLocalSupplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->importSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $this->otherImportSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);

        $this->localSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $this->localSupplier->supplierScopes()->delete();
        $this->localSupplier->supplierScopes()->create(['scope' => 'local']);

        $this->otherLocalSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $this->otherLocalSupplier->supplierScopes()->delete();
        $this->otherLocalSupplier->supplierScopes()->create(['scope' => 'local']);
    }

    public function test_goods_locations_grid_enforces_ownership_and_no_store_contract(): void
    {
        $mine = SupplierGoodsLocation::create([
            'supplier_id' => $this->importSupplier->id,
            'name' => 'W3 Osaka Mill',
            'address' => '1 Harbor Way',
            'city' => 'Osaka',
            'country' => 'JP',
            'is_default' => true,
        ]);
        SupplierGoodsLocation::create([
            'supplier_id' => $this->otherImportSupplier->id,
            'name' => 'Secret Competitor Mill',
            'address' => '9 Private Rd',
            'city' => 'Busan',
            'country' => 'KR',
            'is_default' => true,
        ]);

        $html = $this->actingAs($this->importSupplier)->get(route('supplier.goods-locations.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-adasi-ag-grid', $html);
        $this->assertStringContainsString('supplier.goods_locations', $html);
        $this->assertMainHasNoLegacyTable($html);

        $res = $this->actingAs($this->importSupplier)
            ->getJson(route('supplier.goods-locations.grid-data'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('<', (string) $res->getContent());
        $this->assertSame([$mine->getRouteKey()], collect($res->json('data'))->pluck('id')->all());

        $this->actingAs($this->localSupplier)->getJson(route('supplier.goods-locations.grid-data'))->assertForbidden();
        $this->actingAs($this->purchasing)->getJson(route('supplier.goods-locations.grid-data'))->assertForbidden();
    }

    public function test_supplier_quotations_grid_renders_and_scopes_to_import_supplier(): void
    {
        $period = Period::create([
            'name' => 'W3 Quotation Period',
            'month' => 5,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->admin->id,
        ]);
        PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'submitted',
        ]);

        $closedPeriod = Period::create([
            'name' => 'W3 Closed Period',
            'month' => 4,
            'year' => 2026,
            'status' => 'closed',
            'created_by' => $this->admin->id,
        ]);
        $closedPr = PurchaseRequisition::create([
            'period_id' => $closedPeriod->id,
            'created_by' => $this->purchasing->id,
            'status' => 'completed',
        ]);
        Quotation::create([
            'pr_id' => $closedPr->id,
            'supplier_id' => $this->importSupplier->id,
            'currency' => 'USD',
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);

        $html = $this->actingAs($this->importSupplier)->get(route('supplier.quotations.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-adasi-ag-grid', $html);
        $this->assertStringContainsString('supplier.quotations', $html);
        $this->assertStringContainsString('"drillAction":"detail"', $html);
        $this->assertStringNotContainsString('W3 Closed Period', $html);
        $this->assertMainHasNoLegacyTable($html);

        $res = $this->actingAs($this->importSupplier)
            ->getJson(route('supplier.quotations.grid-data'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('<', (string) $res->getContent());
        $this->assertSame([(string) $period->id], collect($res->json('data'))->pluck('id')->all());

        $this->actingAs($this->localSupplier)->getJson(route('supplier.quotations.grid-data'))->assertForbidden();
        $this->actingAs($this->purchasing)->getJson(route('supplier.quotations.grid-data'))->assertForbidden();
    }

    public function test_import_suppliers_directory_grid_filters_queues_and_blocks_non_purchasing(): void
    {
        Supplier::create([
            'user_id' => $this->importSupplier->id,
            'company_name' => 'W3 Import Foundry Ltd',
            'pic_name' => 'Haruto Tanaka',
            'pic_email' => 'haruto@foundry.example',
        ]);
        Supplier::create([
            'user_id' => $this->localSupplier->id,
            'company_name' => 'W3 Local Excluded PT',
        ]);

        $html = $this->actingAs($this->purchasing)->get(route('purchasing.import-suppliers.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('ui-page-header', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('data-adasi-grid-create', $html);
        $this->assertStringContainsString(route('purchasing.import-suppliers.create'), $html);
        $this->assertStringContainsString('data-adasi-ag-grid', $html);
        $this->assertStringContainsString('purchasing.import_suppliers', $html);
        $this->assertStringContainsString('"drillAction":"detail"', $html);
        $this->assertMainHasNoLegacyTable($html);

        $res = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.import-suppliers.grid-data', ['contact' => 'all', 'search' => 'Foundry']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('<', (string) $res->getContent());
        $this->assertSame([$this->importSupplier->getRouteKey()], collect($res->json('data'))->pluck('id')->all());

        $this->actingAs($this->finance)->getJson(route('purchasing.import-suppliers.grid-data'))->assertForbidden();
        $this->actingAs($this->importSupplier)->getJson(route('purchasing.import-suppliers.grid-data'))->assertForbidden();
    }

    public function test_local_supplier_audits_history_grid_enforces_ownership_and_excludes_active(): void
    {
        $template = SupplierAuditTemplate::create([
            'code' => 'W3-TPL',
            'title' => 'W3 Audit Template',
            'version' => 1,
            'is_active' => true,
        ]);

        $historical = SupplierAudit::create([
            'supplier_id' => $this->localSupplier->id,
            'supplier_audit_template_id' => $template->id,
            'period_label' => '2025-Q4',
            'status' => SupplierAudit::STATUS_RESULT_PUBLISHED,
            'assigned_by' => $this->purchasing->id,
            'assigned_at' => now()->subMonths(3),
            'submitted_at' => now()->subMonths(2),
        ]);
        SupplierAudit::create([
            'supplier_id' => $this->localSupplier->id,
            'supplier_audit_template_id' => $template->id,
            'period_label' => '2026-Q1',
            'status' => SupplierAudit::STATUS_ASSIGNED,
            'assigned_by' => $this->purchasing->id,
            'assigned_at' => now(),
        ]);
        SupplierAudit::create([
            'supplier_id' => $this->otherLocalSupplier->id,
            'supplier_audit_template_id' => $template->id,
            'period_label' => '2025-Q3-OTHER',
            'status' => SupplierAudit::STATUS_RESULT_PUBLISHED,
            'assigned_by' => $this->purchasing->id,
            'assigned_at' => now()->subMonths(4),
            'submitted_at' => now()->subMonths(3),
        ]);

        $html = $this->actingAs($this->localSupplier)->get(route('local-supplier.supplier-audits.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-adasi-ag-grid', $html);
        $this->assertStringContainsString('local_supplier.supplier_audits', $html);
        $this->assertStringContainsString('"drillAction":"detail"', $html);
        $this->assertMainHasNoLegacyTable($html);

        $res = $this->actingAs($this->localSupplier)
            ->getJson(route('local-supplier.supplier-audits.grid-data'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('<', (string) $res->getContent());
        $this->assertSame([$historical->getRouteKey()], collect($res->json('data'))->pluck('id')->all());

        $this->actingAs($this->importSupplier)->getJson(route('local-supplier.supplier-audits.grid-data'))->assertForbidden();
        $this->actingAs($this->purchasing)->getJson(route('local-supplier.supplier-audits.grid-data'))->assertForbidden();
    }

    private function assertMainHasNoLegacyTable(string $html): void
    {
        $main = preg_match('/<main\b[^>]*>(.*?)<\/main>/is', $html, $matches) === 1 ? $matches[1] : $html;
        $this->assertFalse(str_contains($main, '<table'), 'Main page content must not render a legacy HTML <table>.');
    }
}

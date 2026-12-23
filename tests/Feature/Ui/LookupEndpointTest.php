<?php

namespace Tests\Feature\Ui;

use App\Models\Department;
use App\Models\Employee;
use App\Models\HsCodeRule;
use App\Models\LocalInvoice;
use App\Models\LocalPurchaseOrder;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Supplier;
use App\Models\SupplierScope;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Ui\LookupRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LookupEndpointTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $finance;

    private User $purchasing;

    private User $ga;

    private User $localSupplier;

    private User $importSupplierA;

    private User $importSupplierB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);

        $this->localSupplier = User::factory()->create([
            'name' => 'Local Alpha User',
            'email' => 'local.alpha@example.test',
            'role' => 'supplier',
            'is_active' => true,
        ]);
        $this->localSupplier->supplierScopes()->delete();
        SupplierScope::create(['supplier_id' => $this->localSupplier->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $this->localSupplier->id,
            'company_name' => 'PT Alpha_100% Local',
            'category' => 'Barang',
            'vendor_category' => 'Barang',
            'address' => 'Bekasi Industrial Park',
        ]);

        $this->importSupplierA = User::factory()->create([
            'name' => 'Import Nippon A',
            'email' => 'import.a@example.test',
            'role' => 'supplier',
            'is_active' => true,
        ]);
        SupplierScope::firstOrCreate(['supplier_id' => $this->importSupplierA->id, 'scope' => 'import']);
        Supplier::create([
            'user_id' => $this->importSupplierA->id,
            'company_name' => 'Nippon Steel Co',
            'category' => 'Steel',
        ]);

        $this->importSupplierB = User::factory()->create([
            'name' => 'Import Kobe B',
            'email' => 'import.b@example.test',
            'role' => 'supplier',
            'is_active' => true,
        ]);
        SupplierScope::firstOrCreate(['supplier_id' => $this->importSupplierB->id, 'scope' => 'import']);
        Supplier::create([
            'user_id' => $this->importSupplierB->id,
            'company_name' => 'Kobe Steel Ltd',
            'category' => 'Steel',
        ]);
    }

    public function test_guest_is_redirected_and_unknown_entity_returns_404(): void
    {
        $this->get(route('ui.lookups.index', ['entity' => 'suppliers']))
            ->assertRedirect(route('login'));

        $this->actingAs($this->admin)
            ->getJson(route('ui.lookups.index', ['entity' => 'nonexistent_table']))
            ->assertNotFound();
    }

    public function test_rbac_blocks_unauthorized_roles_per_entity(): void
    {
        $this->actingAs($this->localSupplier)
            ->getJson(route('ui.lookups.index', ['entity' => 'suppliers']))
            ->assertForbidden();

        $this->actingAs($this->localSupplier)
            ->getJson(route('ui.lookups.index', ['entity' => 'users']))
            ->assertForbidden();

        $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'source_documents']))
            ->assertForbidden();

        $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'users']))
            ->assertForbidden();

        $this->actingAs($this->ga)
            ->getJson(route('ui.lookups.index', ['entity' => 'materials']))
            ->assertForbidden();
    }

    public function test_suppliers_lookup_enforces_local_and_import_scope_and_escapes_like_wildcards(): void
    {
        $localResp = $this->actingAs($this->finance)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'suppliers',
                'context' => 'local',
                'value_key' => 'hash',
            ]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $localValues = collect($localResp->json('rows'))->pluck('value')->all();
        $this->assertContains($this->localSupplier->hash, $localValues);
        $this->assertNotContains($this->importSupplierA->hash, $localValues);

        // Literal % and _ in QBE filter must match only PT Alpha_100% Local, not every row.
        $wildcardResp = $this->actingAs($this->finance)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'suppliers',
                'context' => 'local',
                'filters' => ['name' => 'Alpha_100%'],
            ]))
            ->assertOk();
        $this->assertSame(1, $wildcardResp->json('pagination.total'));

        $importResp = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'suppliers',
                'context' => 'import',
                'value_key' => 'id',
            ]))
            ->assertOk();
        $importValues = collect($importResp->json('rows'))->pluck('value')->all();
        $this->assertContains((string) $this->importSupplierA->id, $importValues);
        $this->assertNotContains((string) $this->localSupplier->id, $importValues);
    }

    public function test_source_documents_periods_materials_hs_rules_local_prs_and_departments_return_rows(): void
    {
        $today = BusinessTime::today()->toDateString();

        $period = Period::create([
            'name' => 'December 2026',
            'month' => 12,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);

        MaterialMaster::create([
            'material_code' => 'SKD11-TEST',
            'normalized_code' => 'skd11test',
            'raw_category' => 'Tool Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
        ]);

        HsCodeRule::create([
            'rule_key' => 'rule_lookup_test_1',
            'hs_code' => '7228.30.90',
            'material_category' => MaterialMaster::HS_CATEGORY_ALLOY,
            'shape' => 'Round',
            'conditions' => [],
            'source_refs' => [],
            'priority' => 10,
            'status' => HsCodeRule::STATUS_ACTIVE,
        ]);

        LocalPurchaseOrder::create([
            'po_number' => 'LPO-2026-0099',
            'pr_number' => 'PRL-2026-0099',
            'supplier_id' => $this->localSupplier->id,
            'po_date' => $today,
            'total_amount' => '1500000.00',
            'status' => LocalPurchaseOrder::STATUS_OPEN,
            'source' => 'MANUAL',
            'created_by' => $this->finance->id,
        ]);

        LocalInvoice::create([
            'submission_number' => 'SUB-LKP-001',
            'supplier_id' => $this->localSupplier->id,
            'invoice_number' => 'INV-LKP-001',
            'invoice_date' => $today,
            'po_number' => 'LPO-2026-0099',
            'currency' => 'IDR',
            'invoice_amount' => '500000.00',
            'tax_amount' => '55000.00',
            'submitted_ppn_amount' => '55000.00',
            'revision_number' => 1,
            'status' => LocalInvoice::STATUS_UNDER_VERIFICATION,
            'due_date' => $today,
            'submitted_at' => now(),
        ]);

        $dept = Department::create([
            'name' => 'Engineering Ops',
            'dept_head_approval_mode' => Department::DEPT_HEAD_MODE_DEFAULT,
            'is_active' => true,
        ]);

        $this->actingAs($this->finance)
            ->getJson(route('ui.lookups.index', ['entity' => 'source_documents', 'sort_col' => 'injected_col']))
            ->assertOk()
            ->assertJsonPath('entity', 'source_documents')
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('actions.create_url', route('finance.local-procurement.create', [], false));

        $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'periods']))
            ->assertOk()
            ->assertJsonPath('rows.0.value', (string) $period->id);

        $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'materials', 'filters' => ['material_code' => 'SKD11-TEST']]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);

        $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'hs_code_rules', 'search' => '7228.30.90']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);

        $this->actingAs($this->finance)
            ->getJson(route('ui.lookups.index', ['entity' => 'local_prs', 'search' => 'PRL-2026-0099']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);

        $this->actingAs($this->ga)
            ->getJson(route('ui.lookups.index', ['entity' => 'departments']))
            ->assertOk()
            ->assertJsonPath('rows.0.value', $dept->hash)
            ->assertJsonPath('actions.create_url', null)
            ->assertJsonPath('rows.0.meta.url', null);

        $this->actingAs($this->finance)
            ->getJson(route('ui.lookups.index', ['entity' => 'departments']))
            ->assertOk()
            ->assertJsonPath('actions.create_url', route('finance.departments.index', [], false))
            ->assertJsonPath('rows.0.meta.url', route('finance.departments.show', $dept, false));
    }

    public function test_users_lookup_respects_linkable_roles_and_unlinked_context(): void
    {
        $dept = Department::create([
            'name' => 'General Affairs',
            'dept_head_approval_mode' => Department::DEPT_HEAD_MODE_DEFAULT,
            'is_active' => true,
        ]);
        $staffLinked = User::factory()->create(['role' => 'employee', 'is_active' => true, 'name' => 'Staff Linked']);
        $staffFree = User::factory()->create(['role' => 'employee', 'is_active' => true, 'name' => 'Staff Free']);

        Employee::create([
            'name' => 'Staff Linked',
            'department_id' => $dept->id,
            'user_id' => $staffLinked->id,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Staff Linked',
            'is_active' => true,
        ]);

        $resp = $this->actingAs($this->ga)
            ->getJson(route('ui.lookups.index', ['entity' => 'users', 'context' => 'unlinked']))
            ->assertOk()
            ->assertJsonPath('actions.create_url', null)
            ->assertJsonPath('rows.0.meta.url', null);

        $ids = collect($resp->json('rows'))->pluck('value')->all();
        $this->assertContains((string) $staffFree->id, $ids);
        $this->assertNotContains((string) $staffLinked->id, $ids);
        $this->assertNotContains((string) $this->admin->id, $ids, 'Non-admin GA actor must never receive admin accounts.');
    }

    public function test_supplier_materials_lookup_enforces_strict_supplier_ownership_isolation(): void
    {
        $period = Period::create([
            'name' => 'January 2026',
            'month' => 1,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'pr_number' => 'PR-ISO-001',
            'created_by' => $this->purchasing->id,
            'status' => 'bidding',
        ]);
        $itemA = PrItem::create([
            'pr_id' => $pr->id,
            'material_name' => 'SECRET-MATERIAL-A',
            'shape' => 'Round',
            'quantity' => 5,
            'weight_needed' => '10.0000',
        ]);
        $itemB = PrItem::create([
            'pr_id' => $pr->id,
            'material_name' => 'SECRET-MATERIAL-B',
            'shape' => 'Flat',
            'quantity' => 5,
            'weight_needed' => '10.0000',
        ]);

        $quotA = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $this->importSupplierA->id,
            'currency' => 'USD',
            'status' => 'submitted',
        ]);
        QuotationItem::create([
            'quotation_id' => $quotA->id,
            'pr_item_id' => $itemA->id,
            'price_per_kg' => '12.5000',
            'amount' => '125.00',
        ]);

        $quotB = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $this->importSupplierB->id,
            'currency' => 'USD',
            'status' => 'submitted',
        ]);
        QuotationItem::create([
            'quotation_id' => $quotB->id,
            'pr_item_id' => $itemB->id,
            'price_per_kg' => '14.0000',
            'amount' => '140.00',
        ]);

        $respA = $this->actingAs($this->importSupplierA)
            ->getJson(route('ui.lookups.index', ['entity' => 'supplier_materials']))
            ->assertOk();

        $valuesA = collect($respA->json('rows'))->pluck('value')->all();
        $this->assertSame(['SECRET-MATERIAL-A'], $valuesA);
    }

    public function test_units_lookup_returns_infor_unit_set_columns_context_bar_filters_and_enforces_roles(): void
    {
        $this->actingAs($this->importSupplierA)
            ->getJson(route('ui.lookups.index', ['entity' => 'units']))
            ->assertForbidden();

        $resp = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'units']))
            ->assertOk()
            ->assertJsonPath('entity', 'units')
            ->assertJsonPath('context_bar.code', '001')
            ->assertJsonPath('columns.0.key', 'code')
            ->assertJsonPath('columns.1.key', 'description')
            ->assertJsonPath('columns.1.label', '')
            ->assertJsonPath('columns.2.filter_type', 'select')
            ->assertJsonPath('actions.create_url', null);

        $codes = collect($resp->json('rows'))->pluck('value')->all();
        $this->assertContains('pcs', $codes);
        $this->assertContains('kg', $codes);

        $filteredCode = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'units',
                'filters' => ['code' => 'mtr'],
            ]))
            ->assertOk();
        $this->assertSame(['mtr'], collect($filteredCode->json('rows'))->pluck('value')->all());

        $filteredMfg = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'units',
                'filters' => ['manufacturing' => 'No'],
                'sort_col' => 'code',
                'sort_dir' => 'desc',
            ]))
            ->assertOk();
        $mfgNoCodes = collect($filteredMfg->json('rows'))->pluck('value')->all();
        $this->assertContains('box', $mfgNoCodes);
        $this->assertNotContains('pcs', $mfgNoCodes);
        $sortedCopy = $mfgNoCodes;
        rsort($sortedCopy, SORT_NATURAL | SORT_FLAG_CASE);
        $this->assertSame($sortedCopy, $mfgNoCodes);
    }

    public function test_local_pos_lookup_enforces_roles_local_context_wildcards_and_hash_value_key(): void
    {
        $today = BusinessTime::today()->toDateString();

        $activeLocalPo = LocalPurchaseOrder::create([
            'po_number' => 'LPO-ZOOM_100%',
            'pr_number' => 'PRL-ZOOM-01',
            'supplier_id' => $this->localSupplier->id,
            'po_date' => $today,
            'total_amount' => '2500000.00',
            'status' => LocalPurchaseOrder::STATUS_OPEN,
            'source' => 'MANUAL',
            'created_by' => $this->finance->id,
        ]);

        LocalPurchaseOrder::create([
            'po_number' => 'LPO-ZOOM-CANC',
            'pr_number' => 'PRL-ZOOM-02',
            'supplier_id' => $this->localSupplier->id,
            'po_date' => $today,
            'total_amount' => '1000000.00',
            'status' => LocalPurchaseOrder::STATUS_CANCELLED,
            'source' => 'MANUAL',
            'created_by' => $this->finance->id,
        ]);

        LocalPurchaseOrder::create([
            'po_number' => 'LPO-ZOOM-IMPORT',
            'pr_number' => 'PRL-ZOOM-03',
            'supplier_id' => $this->importSupplierA->id,
            'po_date' => $today,
            'total_amount' => '1000000.00',
            'status' => LocalPurchaseOrder::STATUS_OPEN,
            'source' => 'MANUAL',
            'created_by' => $this->finance->id,
        ]);

        $this->actingAs($this->localSupplier)
            ->getJson(route('ui.lookups.index', ['entity' => 'local_pos', 'context' => 'local']))
            ->assertForbidden();

        $this->actingAs($this->ga)
            ->getJson(route('ui.lookups.index', ['entity' => 'local_pos', 'context' => 'local']))
            ->assertForbidden();

        $resp = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'local_pos',
                'context' => 'local',
                'value_key' => 'hash',
            ]))
            ->assertOk()
            ->assertJsonPath('entity', 'local_pos')
            ->assertJsonPath('context', 'local');

        $values = collect($resp->json('rows'))->pluck('value')->all();
        $labels = collect($resp->json('rows'))->pluck('label')->all();
        $this->assertSame([$activeLocalPo->hash], $values);
        $this->assertSame(['LPO-ZOOM_100%'], $labels);

        $wildcardResp = $this->actingAs($this->finance)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'local_pos',
                'context' => 'local',
                'filters' => ['po_number' => 'ZOOM_100%'],
            ]))
            ->assertOk();
        $this->assertSame(1, $wildcardResp->json('pagination.total'));

        $this->actingAs($this->finance)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'local_pos',
                'context' => 'local',
                'search' => 'PRL-ZOOM-02',
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);
    }

    public function test_local_prs_lookup_excludes_import_prs_and_cancelled_pos_with_dedup_qbe_and_pagination(): void
    {
        $today = BusinessTime::today()->toDateString();

        $period = Period::create([
            'name' => 'August 2026',
            'month' => 8,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);

        // Import PRs must NEVER appear in local_prs lookup.
        PurchaseRequisition::create([
            'period_id' => $period->id,
            'pr_number' => 'REQ/08/2026/013',
            'created_by' => $this->purchasing->id,
            'status' => 'completed',
        ]);

        // Duplicate PR across two Local POs differing by case -> deduplicate to latest non-cancelled PO.
        LocalPurchaseOrder::create([
            'po_number' => 'LPO-PR-OLD',
            'pr_number' => 'PR-LOCAL-01',
            'supplier_id' => $this->localSupplier->id,
            'po_date' => $today,
            'total_amount' => '1000000.00',
            'status' => LocalPurchaseOrder::STATUS_CLOSED,
            'source' => 'MANUAL',
            'created_by' => $this->finance->id,
        ]);
        $latestSharedPo = LocalPurchaseOrder::create([
            'po_number' => 'LPO-PR-NEW',
            'pr_number' => 'pr-local-01',
            'supplier_id' => $this->localSupplier->id,
            'po_date' => $today,
            'total_amount' => '2000000.00',
            'status' => LocalPurchaseOrder::STATUS_OPEN,
            'source' => 'MANUAL',
            'created_by' => $this->finance->id,
        ]);

        // Cancelled PO sharing PR with an active PO must not shadow the active PO.
        LocalPurchaseOrder::create([
            'po_number' => 'LPO-PR-CANC-SHARED',
            'pr_number' => 'PR-LOCAL-01',
            'supplier_id' => $this->localSupplier->id,
            'po_date' => $today,
            'total_amount' => '500000.00',
            'status' => LocalPurchaseOrder::STATUS_CANCELLED,
            'source' => 'MANUAL',
            'created_by' => $this->finance->id,
        ]);

        // Cancelled-only PR must be excluded.
        LocalPurchaseOrder::create([
            'po_number' => 'LPO-PR-CANC-ONLY',
            'pr_number' => 'PR-CANCELLED-ONLY',
            'supplier_id' => $this->localSupplier->id,
            'po_date' => $today,
            'total_amount' => '500000.00',
            'status' => LocalPurchaseOrder::STATUS_CANCELLED,
            'source' => 'MANUAL',
            'created_by' => $this->finance->id,
        ]);

        // Additional distinct local PRs (including wildcard characters) to verify SQL pagination > 10.
        for ($i = 2; $i <= 12; $i++) {
            LocalPurchaseOrder::create([
                'po_number' => sprintf('LPO-PAGE-%02d', $i),
                'pr_number' => $i === 12 ? 'PR_100%_LOCAL' : sprintf('PR-LOCAL-%02d', $i),
                'supplier_id' => $this->localSupplier->id,
                'po_date' => $today,
                'total_amount' => '1000000.00',
                'status' => $i % 2 === 0 ? LocalPurchaseOrder::STATUS_CLOSED : LocalPurchaseOrder::STATUS_OPEN,
                'source' => 'MANUAL',
                'created_by' => $this->finance->id,
            ]);
        }

        // Unauthorized roles cannot query local_prs.
        $this->actingAs($this->localSupplier)
            ->getJson(route('ui.lookups.index', ['entity' => 'local_prs']))
            ->assertForbidden();
        $this->actingAs($this->ga)
            ->getJson(route('ui.lookups.index', ['entity' => 'local_prs']))
            ->assertForbidden();

        // Neither finance nor purchasing sees Import PRs.
        foreach ([$this->finance, $this->purchasing, $this->admin] as $actor) {
            $importSearch = $this->actingAs($actor)
                ->getJson(route('ui.lookups.index', ['entity' => 'local_prs', 'search' => 'REQ/08/2026']))
                ->assertOk();
            $this->assertSame(0, $importSearch->json('pagination.total'));
            $this->assertSame([], $importSearch->json('rows'));
        }

        // Cancelled-only PR is excluded.
        $this->actingAs($this->finance)
            ->getJson(route('ui.lookups.index', ['entity' => 'local_prs', 'search' => 'PR-CANCELLED-ONLY']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);

        // Deduplicated SQL pagination across 12 distinct local PRs + null create_url + local show url.
        $pageOne = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'local_prs', 'per_page' => 10, 'page' => 1]))
            ->assertOk()
            ->assertJsonPath('title', __('table.lookup.titles.local_prs'))
            ->assertJsonPath('actions.create_url', null)
            ->assertJsonPath('pagination.total', 12)
            ->assertJsonPath('pagination.last_page', 2)
            ->assertJsonCount(10, 'rows');

        $pageTwo = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'local_prs', 'per_page' => 10, 'page' => 2]))
            ->assertOk()
            ->assertJsonCount(2, 'rows');

        $allReturnedPrs = collect(array_merge($pageOne->json('rows'), $pageTwo->json('rows')))
            ->pluck('code')
            ->all();
        $this->assertCount(12, array_unique($allReturnedPrs));
        $this->assertNotContains('REQ/08/2026/013', $allReturnedPrs);

        // Representative row for deduplicated PR-LOCAL-01 points to latest non-cancelled Local PO.
        $dedupRow = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'local_prs', 'filters' => ['pr_number' => ['op' => 'eq', 'val' => 'PR-LOCAL-01']]]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('rows.0.code', 'pr-local-01')
            ->assertJsonPath('rows.0.cells.po_number', 'LPO-PR-NEW')
            ->assertJsonPath('rows.0.meta.url', route('purchasing.local-procurement.show', $latestSharedPo, false));
        $this->assertArrayNotHasKey('duplicate_url', $dedupRow->json('rows.0.meta'));

        // Wildcard search & QBE filters on po_number and status work properly.
        $this->actingAs($this->finance)
            ->getJson(route('ui.lookups.index', ['entity' => 'local_prs', 'search' => '100%_']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('rows.0.code', 'PR_100%_LOCAL');

        $this->actingAs($this->finance)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'local_prs',
                'filters' => [
                    'po_number' => 'LPO-PAGE-02',
                    'status' => LocalPurchaseOrder::STATUS_CLOSED,
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('rows.0.code', 'PR-LOCAL-02');
    }

    public function test_employees_banks_departments_exclude_and_materials_code_value_key(): void
    {
        $deptAlpha = Department::create([
            'name' => 'Alpha Assembly',
            'dept_head_approval_mode' => Department::DEPT_HEAD_MODE_DEFAULT,
            'is_active' => true,
        ]);
        $deptBeta = Department::create([
            'name' => 'Beta Foundry',
            'dept_head_approval_mode' => Department::DEPT_HEAD_MODE_DEFAULT,
            'is_active' => true,
        ]);

        $eligibleUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $eligibleEmp = Employee::create([
            'user_id' => $eligibleUser->id,
            'department_id' => $deptAlpha->id,
            'department' => $deptAlpha->name,
            'name' => 'Budi_100% Head',
            'npk' => 'EMP-1001',
            'bank_name' => 'Bank Central Asia (BCA)',
            'account_number' => '1234567890',
            'account_holder_name' => 'Budi Head',
            'is_active' => true,
        ]);
        Employee::create([
            'user_id' => null,
            'department_id' => $deptBeta->id,
            'department' => $deptBeta->name,
            'name' => 'Unlinked Member',
            'npk' => 'EMP-1002',
            'bank_name' => 'Bank Mandiri',
            'account_number' => '0987654321',
            'account_holder_name' => 'Unlinked Member',
            'is_active' => true,
        ]);

        MaterialMaster::create([
            'material_code' => 'NAK80-BAR',
            'normalized_code' => 'NAK80BAR',
            'raw_category' => 'Plastic Mold Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
        ]);

        $this->actingAs($this->localSupplier)
            ->getJson(route('ui.lookups.index', ['entity' => 'employees']))
            ->assertForbidden();

        $this->actingAs($this->localSupplier)
            ->getJson(route('ui.lookups.index', ['entity' => 'banks']))
            ->assertForbidden();

        $headResp = $this->actingAs($this->finance)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'employees',
                'context' => 'local',
                'filters' => ['name' => 'Budi_100%'],
            ]))
            ->assertOk();
        $this->assertSame([$eligibleEmp->hash], collect($headResp->json('rows'))->pluck('value')->all());

        $assignableResp = $this->actingAs($this->admin)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'employees',
                'context' => 'all',
                'exclude' => $deptAlpha->hash,
            ]))
            ->assertOk();
        $this->assertNotContains($eligibleEmp->hash, collect($assignableResp->json('rows'))->pluck('value')->all());
        $this->assertContains('Unlinked Member', collect($assignableResp->json('rows'))->pluck('label')->all());

        $deptResp = $this->actingAs($this->admin)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'departments',
                'exclude' => $deptAlpha->hash,
            ]))
            ->assertOk();
        $this->assertSame([$deptBeta->hash], collect($deptResp->json('rows'))->pluck('value')->all());

        $bankResp = $this->actingAs($this->ga)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'banks',
                'search' => 'BCA',
            ]))
            ->assertOk();
        $this->assertNotEmpty($bankResp->json('rows'));
        $this->assertContains('BCA', collect($bankResp->json('rows'))->pluck('value')->all());

        $matResp = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'materials',
                'value_key' => 'code',
                'search' => 'NAK80',
            ]))
            ->assertOk();
        $this->assertSame(['NAK80BAR'], collect($matResp->json('rows'))->pluck('value')->all());
    }

    public function test_all_lookup_entities_declare_calibrated_pixel_column_widths(): void
    {
        $registry = app(LookupRegistry::class);

        $entityActors = [
            'suppliers' => $this->admin,
            'source_documents' => $this->admin,
            'periods' => $this->admin,
            'materials' => $this->admin,
            'hs_code_rules' => $this->admin,
            'local_prs' => $this->admin,
            'local_pos' => $this->admin,
            'departments' => $this->admin,
            'employees' => $this->admin,
            'banks' => $this->admin,
            'users' => $this->admin,
            'supplier_materials' => $this->admin,
            'units' => $this->admin,
            'comparison_prs' => $this->purchasing,
            'historical_materials' => $this->purchasing,
            'comparison_pr_materials' => $this->purchasing,
            'historical_pr_materials' => $this->purchasing,
            'vs_best_materials' => $this->purchasing,
            'currencies' => $this->purchasing,
            'audit_suppliers' => $this->purchasing,
        ];

        foreach ($entityActors as $entity => $actor) {
            $payload = $registry->query($actor, $entity, []);
            $columns = $payload['columns'] ?? [];
            $this->assertNotEmpty($columns, "Expected non-empty columns for {$entity}");

            $hasGrow = false;
            foreach ($columns as $col) {
                $width = $col['width'] ?? null;
                $this->assertIsString($width, "Expected string width on {$entity}.{$col['key']}");
                $this->assertMatchesRegularExpression('/^\d+px$/', $width, "Expected integer px width on {$entity}.{$col['key']}");
                if (($col['grow'] ?? false) === true) {
                    $hasGrow = true;
                }
            }
            $this->assertTrue($hasGrow, "Expected at least one grow text column for {$entity}");
        }

        $unitCols = collect($registry->query($this->admin, 'units', [])['columns'])->keyBy('key');
        $this->assertGreaterThanOrEqual(108, (int) rtrim($unitCols['code']['width'], 'px'));

        $currencyCols = collect($registry->query($this->purchasing, 'currencies', [])['columns'])->keyBy('key');
        $this->assertGreaterThanOrEqual(108, (int) rtrim($currencyCols['code']['width'], 'px'));
    }

    public function test_lookup_supports_exact_column_matching_while_preserving_partial_qbe_by_default(): void
    {
        MaterialMaster::create([
            'material_code' => 'NAK80-BAR',
            'normalized_code' => 'NAK80BAR',
            'raw_category' => 'Plastic Mold Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
        ]);

        // Eloquent-backed entity (materials): partial vs exact_cols[] match
        $partial = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'materials',
                'filters' => ['material_code' => 'NAK80'],
            ]))
            ->assertOk();
        $this->assertContains('NAK80-BAR', collect($partial->json('rows'))->pluck('code')->all());

        $exactMiss = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'materials',
                'filters' => ['material_code' => 'NAK80'],
                'exact_cols' => ['material_code'],
            ]))
            ->assertOk();
        $this->assertSame([], $exactMiss->json('rows'));

        $exactHit = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'materials',
                'filters' => ['material_code' => 'nak80-bar'],
                'exact_cols' => ['material_code'],
            ]))
            ->assertOk();
        $this->assertSame(['NAK80-BAR'], collect($exactHit->json('rows'))->pluck('code')->all());

        // Static collection-backed entity (units): exact=1 & exact_cols[]
        $unitPartial = $this->actingAs($this->admin)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'units',
                'filters' => ['code' => 'k'],
            ]))
            ->assertOk();
        $this->assertContains('kg', collect($unitPartial->json('rows'))->pluck('code')->all());

        $unitExactMiss = $this->actingAs($this->admin)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'units',
                'filters' => ['code' => 'k'],
                'exact' => 1,
            ]))
            ->assertOk();
        $this->assertNotContains('kg', collect($unitExactMiss->json('rows'))->pluck('code')->all());
    }

    public function test_lookup_supports_structured_qbe_operators_across_sql_and_collection_entities(): void
    {
        MaterialMaster::create([
            'material_code' => 'ALPHA-01',
            'normalized_code' => 'ALPHA01',
            'raw_category' => 'Cold Work',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
        ]);
        MaterialMaster::create([
            'material_code' => 'BETA-02',
            'normalized_code' => 'BETA02',
            'raw_category' => null,
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
        ]);
        MaterialMaster::create([
            'material_code' => 'GAMMA-01',
            'normalized_code' => 'GAMMA01',
            'raw_category' => 'Hot Work Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
        ]);

        // Validation rejects unknown operators
        $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'materials',
                'filters' => ['material_code' => ['op' => 'bogus_op', 'val' => 'ALPHA']],
            ]))
            ->assertUnprocessable();

        // SQL text operators: not_contains, starts, ends, eq, neq, empty, not_empty
        $starts = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'materials',
                'filters' => ['material_code' => ['op' => 'starts', 'val' => 'ALP']],
            ]))
            ->assertOk();
        $this->assertSame(['ALPHA-01'], collect($starts->json('rows'))->pluck('code')->all());

        $ends = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'materials',
                'filters' => ['material_code' => ['op' => 'ends', 'val' => '-01']],
            ]))
            ->assertOk();
        $this->assertEqualsCanonicalizing(['ALPHA-01', 'GAMMA-01'], collect($ends->json('rows'))->pluck('code')->all());

        $notContains = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'materials',
                'filters' => ['material_code' => ['op' => 'not_contains', 'val' => '-01']],
            ]))
            ->assertOk();
        $this->assertSame(['BETA-02'], collect($notContains->json('rows'))->pluck('code')->all());

        $eq = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'materials',
                'filters' => ['material_code' => ['op' => 'eq', 'val' => 'beta-02']],
            ]))
            ->assertOk();
        $this->assertSame(['BETA-02'], collect($eq->json('rows'))->pluck('code')->all());

        $neq = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'materials',
                'filters' => ['material_code' => ['op' => 'neq', 'val' => 'BETA-02']],
            ]))
            ->assertOk();
        $this->assertEqualsCanonicalizing(['ALPHA-01', 'GAMMA-01'], collect($neq->json('rows'))->pluck('code')->all());

        $emptyCat = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'materials',
                'filters' => ['raw_category' => ['op' => 'empty']],
            ]))
            ->assertOk();
        $this->assertSame(['BETA-02'], collect($emptyCat->json('rows'))->pluck('code')->all());

        $notEmptyCat = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'materials',
                'filters' => ['raw_category' => ['op' => 'not_empty']],
            ]))
            ->assertOk();
        $this->assertEqualsCanonicalizing(['ALPHA-01', 'GAMMA-01'], collect($notEmptyCat->json('rows'))->pluck('code')->all());

        // Numeric SQL column (`periods.year`): gt, lt, between
        Period::create(['name' => 'Jan 2025', 'month' => 1, 'year' => 2025, 'status' => 'open', 'created_by' => $this->purchasing->id]);
        Period::create(['name' => 'Feb 2026', 'month' => 2, 'year' => 2026, 'status' => 'open', 'created_by' => $this->purchasing->id]);
        Period::create(['name' => 'Mar 2028', 'month' => 3, 'year' => 2028, 'status' => 'open', 'created_by' => $this->purchasing->id]);

        $gtYear = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'periods',
                'filters' => ['year' => ['op' => 'gt', 'val' => '2026']],
            ]))
            ->assertOk();
        $this->assertSame(['Mar 2028 (03/2028)'], collect($gtYear->json('rows'))->pluck('cells.name')->all());

        $betweenYear = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'periods',
                'filters' => ['year' => ['op' => 'between', 'val' => '2025', 'val_to' => '2026']],
            ]))
            ->assertOk();
        $this->assertEqualsCanonicalizing(['Jan 2025 (01/2025)', 'Feb 2026 (02/2026)'], collect($betweenYear->json('rows'))->pluck('cells.name')->all());

        // Composite OR column (`suppliers.name` -> company_name or users.name)
        $supStarts = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'suppliers',
                'filters' => ['name' => ['op' => 'starts', 'val' => 'Nippon']],
            ]))
            ->assertOk();
        $supNames = collect($supStarts->json('rows'))->pluck('cells.name')->all();
        $this->assertContains('Nippon Steel Co', $supNames);
        $this->assertNotContains('Kobe Steel Ltd', $supNames);

        // Collection-backed entity (`units`): not_contains, starts, eq, neq
        $unitStarts = $this->actingAs($this->admin)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'units',
                'filters' => ['code' => ['op' => 'starts', 'val' => 'k']],
            ]))
            ->assertOk();
        $unitCodes = collect($unitStarts->json('rows'))->pluck('code')->all();
        $this->assertContains('kg', $unitCodes);
        $this->assertNotContains('g', $unitCodes);

        $unitNotContains = $this->actingAs($this->admin)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'units',
                'filters' => ['code' => ['op' => 'not_contains', 'val' => 'kg']],
            ]))
            ->assertOk();
        $this->assertNotContains('kg', collect($unitNotContains->json('rows'))->pluck('code')->all());
    }
}

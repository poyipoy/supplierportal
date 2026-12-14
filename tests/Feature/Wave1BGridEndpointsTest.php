<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuthAuditLog;
use App\Models\ExchangeRate;
use App\Models\HistoricalBenchmarkLine;
use App\Models\HsCodeRule;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalPurchaseOrder;
use App\Models\MaterialAlias;
use App\Models\MaterialClaim;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Models\SupplierScope;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Grid\TableViewRegistry;
use App\Support\PurchasingNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class Wave1BGridEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $purchasing;

    private User $qc;

    private User $finance;

    private User $importSupplierA;

    private User $importSupplierB;

    private User $localSupplierA;

    private User $localSupplierB;

    private Period $periodOpen;

    private Period $periodClosed;

    private ExchangeRate $usdRate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'Portal Admin',
        ]);
        $this->purchasing = User::factory()->create([
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'Lead Buyer',
        ]);
        $this->qc = User::factory()->create([
            'role' => 'qc',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'QC Inspector',
        ]);
        $this->finance = User::factory()->create([
            'role' => 'finance',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'Finance Staff',
        ]);

        $this->importSupplierA = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'Alpha Import Steel',
        ]);
        Supplier::create(['user_id' => $this->importSupplierA->id, 'company_name' => 'Alpha Import Steel Ltd']);
        SupplierScope::query()->updateOrCreate(['supplier_id' => $this->importSupplierA->id, 'scope' => 'import']);

        $this->importSupplierB = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'Beta Import Alloys',
        ]);
        Supplier::create(['user_id' => $this->importSupplierB->id, 'company_name' => 'Beta Import Alloys Ltd']);
        SupplierScope::query()->updateOrCreate(['supplier_id' => $this->importSupplierB->id, 'scope' => 'import']);

        $this->localSupplierA = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'PT Lokal Pertama',
        ]);
        SupplierScope::query()->where('supplier_id', $this->localSupplierA->id)->delete();
        SupplierScope::query()->create(['supplier_id' => $this->localSupplierA->id, 'scope' => 'local']);

        $this->localSupplierB = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'PT Lokal Kedua',
        ]);
        SupplierScope::query()->where('supplier_id', $this->localSupplierB->id)->delete();
        SupplierScope::query()->create(['supplier_id' => $this->localSupplierB->id, 'scope' => 'local']);

        $this->periodOpen = Period::create([
            'name' => 'October 2026',
            'month' => 10,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $this->periodClosed = Period::create([
            'name' => 'September 2026',
            'month' => 9,
            'year' => 2026,
            'status' => 'closed',
            'created_by' => $this->purchasing->id,
        ]);

        $this->usdRate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => '2025-01-01',
            'created_by' => $this->purchasing->id,
        ]);
    }

    /**
     * Assert that no cell value in a GridResponse `data[]` payload contains server-injected raw HTML tags.
     *
     * @param  array<string, mixed>  $json
     */
    private function assertZeroRawHtmlInGridCells(array $json): void
    {
        foreach ($json['data'] ?? [] as $row) {
            foreach ($row['cells'] ?? [] as $colKey => $cell) {
                $serialized = json_encode($cell, JSON_THROW_ON_ERROR);
                $this->assertDoesNotMatchRegularExpression(
                    '/<(?:span|div|a|button|form|table|td|tr|ul|li|i|svg|img|script)\b/i',
                    $serialized,
                    "Grid cell [{$colKey}] must emit typed data, never raw HTML."
                );
            }
        }
    }

    /**
     * @return array{0: PurchaseOrder, 1: Quotation, 2: PrItem}
     */
    private function createImportOrderChain(User $supplier, string $poNumber, array $overrides = []): array
    {
        $period = $overrides['period'] ?? $this->periodOpen;
        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => $overrides['pr_number'] ?? ('REQ/'.$poNumber),
            'status' => $overrides['pr_status'] ?? 'completed',
        ]);
        $shape = $overrides['shape'] ?? 'Flat';
        $prItem = PrItem::create([
            'pr_id' => $pr->id,
            'hs_code' => '7228.30.10',
            'material_name' => $overrides['material_name'] ?? 'SKD11',
            'quantity' => $overrides['quantity'] ?? 2,
            'shape' => $shape,
            'thickness' => $shape === 'Round' ? null : 10,
            'width' => $shape === 'Round' ? null : 100,
            'd_outer' => $shape === 'Round' ? 50 : null,
            'length' => 200,
            'weight_needed' => $overrides['weight_needed'] ?? 5.0,
        ]);
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'exchange_rate_id' => $this->usdRate->id,
            'currency' => $overrides['currency'] ?? 'USD',
            'status' => $overrides['quotation_status'] ?? 'accepted',
            'submitted_at' => $overrides['submitted_at'] ?? '2026-10-01 09:00:00',
        ]);
        $pricePerKg = $overrides['price_per_kg'] ?? 8.5;
        $quotationItem = $quotation->items()->create([
            'pr_item_id' => $prItem->id,
            'is_available' => true,
            'price_per_kg' => $pricePerKg,
            'amount' => $overrides['amount'] ?? ($pricePerKg * 10),
        ]);

        $po = PurchaseOrder::create([
            'supplier_id' => $supplier->id,
            'currency' => $overrides['currency'] ?? 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'po_number' => $poNumber,
            'status' => $overrides['po_status'] ?? 'waiting_qc',
            'created_by' => $this->purchasing->id,
            'estimated_arrival' => '2026-10-15',
            'actual_arrival' => $overrides['actual_arrival'] ?? '2026-10-16',
        ]);
        $po->quotations()->attach($quotation->id);

        if (! empty($overrides['awarded'])) {
            PrItemAward::create([
                'pr_id' => $pr->id,
                'pr_item_id' => $prItem->id,
                'quotation_id' => $quotation->id,
                'quotation_item_id' => $quotationItem->id,
                'supplier_id' => $supplier->id,
                'purchase_order_id' => $po->id,
                'awarded_by' => $this->purchasing->id,
                'awarded_at' => now(),
            ])->forceFill([
                'ordered_qty' => 2,
                'ordered_total_weight_kg' => '10.0000',
                'ordered_price_per_kg' => (string) $pricePerKg,
                'ordered_amount' => bcmul((string) $pricePerKg, '10', 4),
            ])->save();
        }

        return [$po, $quotation, $prItem];
    }

    public function test_all_17_wave_1b_grid_endpoints_enforce_auth_rbac_scope_isolation_no_store_and_navigation_classification(): void
    {
        $localPo = LocalPurchaseOrder::create([
            'supplier_id' => $this->localSupplierA->id,
            'po_number' => 'LPO/2026/001',
            'po_date' => '2026-10-01',
            'total_amount' => '500000.00',
            'currency' => 'IDR',
            'status' => 'OPEN',
        ]);

        $matrix = [
            [
                'url' => route('admin.material-masters.grid-data'),
                'allowed' => [$this->admin],
                'denied' => [$this->purchasing, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('admin.hs-code-rules.grid-data'),
                'allowed' => [$this->admin],
                'denied' => [$this->purchasing, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('purchasing.master-data.material-masters.grid-data'),
                'allowed' => [$this->purchasing],
                'denied' => [$this->admin, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('purchasing.master-data.hs-code-rules.grid-data'),
                'allowed' => [$this->purchasing],
                'denied' => [$this->admin, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('admin.users.grid-data'),
                'allowed' => [$this->admin],
                'denied' => [$this->purchasing, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('admin.auth-audit-logs.grid-data'),
                'allowed' => [$this->admin],
                'denied' => [$this->purchasing, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('purchasing.comparison.vs-best.grid-data'),
                'allowed' => [$this->purchasing],
                'denied' => [$this->admin, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('purchasing.claims.action-needed.grid-data'),
                'allowed' => [$this->purchasing],
                'denied' => [$this->admin, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('purchasing.claims.history.grid-data'),
                'allowed' => [$this->purchasing],
                'denied' => [$this->admin, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('purchasing.periods.grid-data'),
                'allowed' => [$this->purchasing],
                'denied' => [$this->admin, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('qc.inspections.waiting.grid-data'),
                'allowed' => [$this->qc],
                'denied' => [$this->admin, $this->purchasing, $this->finance, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('qc.inspections.history.grid-data'),
                'allowed' => [$this->qc],
                'denied' => [$this->admin, $this->purchasing, $this->finance, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('supplier.claims.grid-data'),
                'allowed' => [$this->importSupplierA],
                'denied' => [$this->admin, $this->purchasing, $this->qc, $this->finance, $this->localSupplierA],
            ],
            [
                'url' => route('supplier.price-history.grid-data'),
                'allowed' => [$this->importSupplierA],
                'denied' => [$this->admin, $this->purchasing, $this->qc, $this->finance, $this->localSupplierA],
            ],
            [
                'url' => route('finance.local-procurement.goods-receipts.grid-data', $localPo),
                'allowed' => [$this->finance],
                'denied' => [$this->purchasing, $this->qc, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('purchasing.local-procurement.goods-receipts.grid-data', $localPo),
                'allowed' => [$this->purchasing],
                'denied' => [$this->finance, $this->qc, $this->importSupplierA, $this->localSupplierA],
            ],
            [
                'url' => route('local-supplier.purchase-orders.goods-receipts.grid-data', $localPo),
                'allowed' => [$this->localSupplierA],
                'denied' => [$this->localSupplierB, $this->importSupplierA, $this->finance, $this->purchasing, $this->qc],
            ],
        ];

        // Guest 401 checks MUST run before any actingAs() call in this test method
        foreach ($matrix as $entry) {
            $this->getJson($entry['url'])->assertUnauthorized();
        }

        foreach ($matrix as $entry) {
            $url = $entry['url'];

            foreach ($entry['denied'] as $deniedActor) {
                $this->actingAs($deniedActor)->getJson($url)->assertForbidden();
            }

            foreach ($entry['allowed'] as $allowedActor) {
                $response = $this->actingAs($allowedActor)->getJson($url)->assertOk();
                $cacheControl = (string) $response->headers->get('Cache-Control');
                $this->assertStringContainsString('no-store', $cacheControl, $url);
                $this->assertStringContainsString('private', $cacheControl, $url);
            }
        }

        // PurchasingNavigation treats all purchasing grid-data URLs as non-navigable data endpoints
        foreach ([
            '/purchasing/master-data/materials/grid-data',
            '/purchasing/master-data/hs-code-rules/grid-data',
            '/purchasing/comparison/vs-best/grid-data',
            '/purchasing/claims/action-needed/grid-data',
            '/purchasing/claims/history/grid-data',
            '/purchasing/periods/grid-data',
            '/purchasing/local-procurement/'.$localPo->getRouteKey().'/goods-receipts/grid-data',
        ] as $path) {
            $this->assertTrue(PurchasingNavigation::isDataEndpointUrl($path), $path);
            $this->assertFalse(PurchasingNavigation::isSafeUrl($path), $path);
        }
    }

    public function test_table_view_registry_guards_all_14_wave_1b_table_keys_and_forbids_supplier_team_sharing(): void
    {
        $expectedKeys = [
            'admin.material_masters' => ['allowed' => [$this->admin, $this->purchasing], 'denied' => [$this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA], 'team' => true],
            'admin.hs_code_rules' => ['allowed' => [$this->admin, $this->purchasing], 'denied' => [$this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA], 'team' => true],
            'admin.users' => ['allowed' => [$this->admin], 'denied' => [$this->purchasing, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA], 'team' => true],
            'admin.auth_audit_logs' => ['allowed' => [$this->admin], 'denied' => [$this->purchasing, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA], 'team' => true],
            'purchasing.comparison.vs_best' => ['allowed' => [$this->purchasing], 'denied' => [$this->admin, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA], 'team' => true],
            'purchasing.claims.action_needed' => ['allowed' => [$this->purchasing], 'denied' => [$this->admin, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA], 'team' => true],
            'purchasing.claims.history' => ['allowed' => [$this->purchasing], 'denied' => [$this->admin, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA], 'team' => true],
            'purchasing.periods' => ['allowed' => [$this->purchasing], 'denied' => [$this->admin, $this->qc, $this->finance, $this->importSupplierA, $this->localSupplierA], 'team' => true],
            'qc.inspections.waiting' => ['allowed' => [$this->qc], 'denied' => [$this->admin, $this->purchasing, $this->finance, $this->importSupplierA, $this->localSupplierA], 'team' => true],
            'qc.inspections.history' => ['allowed' => [$this->qc], 'denied' => [$this->admin, $this->purchasing, $this->finance, $this->importSupplierA, $this->localSupplierA], 'team' => true],
            'supplier.claims' => ['allowed' => [$this->importSupplierA], 'denied' => [$this->localSupplierA, $this->admin, $this->purchasing, $this->qc, $this->finance], 'team' => false],
            'supplier.price_history' => ['allowed' => [$this->importSupplierA], 'denied' => [$this->localSupplierA, $this->admin, $this->purchasing, $this->qc, $this->finance], 'team' => false],
            'local_procurement.goods_receipts' => ['allowed' => [$this->finance, $this->purchasing, $this->admin], 'denied' => [$this->qc, $this->importSupplierA, $this->localSupplierA], 'team' => true],
            'local_supplier.goods_receipts' => ['allowed' => [$this->localSupplierA], 'denied' => [$this->importSupplierA, $this->admin, $this->purchasing, $this->finance, $this->qc], 'team' => false],
        ];

        foreach ($expectedKeys as $tableKey => $spec) {
            $this->assertTrue(TableViewRegistry::exists($tableKey), "Registry missing {$tableKey}");

            foreach ($spec['allowed'] as $actor) {
                $this->assertTrue(TableViewRegistry::canAccess($actor, $tableKey), "{$actor->role} should access {$tableKey}");
                $this->assertSame($spec['team'], TableViewRegistry::canShareTeam($actor, $tableKey), "Team sharing mismatch for {$tableKey}");
            }
            foreach ($spec['denied'] as $actor) {
                $this->assertFalse(TableViewRegistry::canAccess($actor, $tableKey), "{$actor->role} must NOT access {$tableKey}");
                $this->assertFalse(TableViewRegistry::canShareTeam($actor, $tableKey), "{$actor->role} must NOT share team on {$tableKey}");
            }
        }

        // End-to-end API guard: local supplier cannot create a team view on local_supplier.goods_receipts
        $this->actingAs($this->localSupplierA)
            ->postJson(route('table-views.store', ['tableKey' => 'local_supplier.goods_receipts']), [
                'name' => 'Forbidden Shared View',
                'scope' => 'team',
                'state' => ['page_length' => 25],
            ])
            ->assertForbidden();

        // Import supplier cannot read saved views for local_supplier.goods_receipts
        $this->actingAs($this->importSupplierA)
            ->getJson(route('table-views.index', ['tableKey' => 'local_supplier.goods_receipts']))
            ->assertForbidden();
    }

    public function test_material_masters_and_hs_code_rules_tabbed_grids_qbe_and_multisort(): void
    {
        $matA = MaterialMaster::create([
            'material_code' => 'SKD11',
            'normalized_code' => 'skd11',
            'raw_category' => 'Cold Work Tool Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_FLAT_BAR_ROLLED,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        MaterialAlias::create([
            'material_master_id' => $matA->id,
            'alias' => 'DC11',
            'normalized_alias' => 'dc11',
            'created_by' => $this->admin->id,
        ]);

        MaterialMaster::create([
            'material_code' => 'A5052',
            'normalized_code' => 'a5052',
            'raw_category' => 'Aluminium Plate',
            'hs_category' => MaterialMaster::HS_CATEGORY_OTHER,
            'density_profile' => MaterialMaster::DENSITY_ALUMINIUM,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_NON_DAIDO,
            'is_active' => false,
            'created_by' => $this->admin->id,
        ]);

        HsCodeRule::create([
            'rule_key' => 'rule_skd11_flat',
            'hs_code' => '7228.30.10',
            'material_category' => MaterialMaster::HS_CATEGORY_ALLOY_FLAT_BAR_ROLLED,
            'shape' => 'Flat',
            'conditions' => ['thickness' => ['min' => 5, 'min_inclusive' => true]],
            'priority' => 10,
            'status' => HsCodeRule::STATUS_ACTIVE,
            'source_refs' => ['TEST-REF-1'],
            'created_by' => $this->admin->id,
        ]);
        HsCodeRule::create([
            'rule_key' => 'rule_conflict_round',
            'hs_code' => '7228.40.90',
            'material_category' => MaterialMaster::HS_CATEGORY_CARBON_ROUND_BAR,
            'shape' => 'Round',
            'conditions' => [],
            'priority' => 90,
            'status' => HsCodeRule::STATUS_CONFLICT,
            'source_refs' => ['TEST-REF-2'],
            'created_by' => $this->admin->id,
        ]);

        // SSR renders 2 tabbed grids with inactive pane hidden and zero DataTables CDN
        $ssr = $this->actingAs($this->admin)
            ->get(route('admin.material-hs-code.index'))
            ->assertOk()
            ->assertSee('data-grid-table-key="admin.material_masters"', false)
            ->assertSee('data-grid-table-key="admin.hs_code_rules"', false)
            ->assertSee('id="rules" role="tabpanel" aria-labelledby="rules-tab" tabindex="0" hidden', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);
        $this->assertStringNotContainsString('ui-col-data-name', $ssr->getContent());

        // Material masters grid QBE filter + multi-sort + legacy alias search (without exposing forbidden Aliases column)
        $matRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.master-data.material-masters.grid-data', [
                'search' => 'DC11',
                'filters' => [
                    'status' => ['op' => 'eq', 'val' => 'active'],
                ],
                'sort' => [
                    ['col' => 'material_code', 'dir' => 'asc'],
                    ['col' => 'density_profile', 'dir' => 'desc'],
                    ['col' => 'status', 'dir' => 'asc'],
                    ['col' => 'updated_at', 'dir' => 'desc'], // 4th capped to max:3
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonCount(3, 'meta.sort')
            ->assertJsonPath('data.0.cells.material_code.raw', 'SKD11');
        $this->assertArrayNotHasKey('aliases', $matRes->json('data.0.cells'));
        $this->assertZeroRawHtmlInGridCells($matRes->json());
        $this->assertIsArray($matRes->json('data.0.meta.material'));

        // HS code rules grid QBE filter + multi-sort + zero raw HTML
        $hsRes = $this->actingAs($this->admin)
            ->getJson(route('admin.hs-code-rules.grid-data', [
                'filters' => [
                    'status' => ['op' => 'eq', 'val' => 'conflict'],
                ],
                'sort' => [
                    ['col' => 'priority', 'dir' => 'desc'],
                    ['col' => 'hs_code', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.cells.hs_code.raw', '7228.40.90');
        $this->assertZeroRawHtmlInGridCells($hsRes->json());
    }

    public function test_admin_users_and_auth_audit_logs_infinite_grid_qbe_hashids_and_zero_raw_html(): void
    {
        $inactiveUser = User::factory()->create([
            'role' => 'accounting',
            'name' => 'Archived Accountant',
            'is_active' => false,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        // Admin Users SSR + grid-data
        $this->actingAs($this->admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('data-grid-table-key="admin.users"', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);

        $usersRes = $this->actingAs($this->admin)
            ->getJson(route('admin.users.grid-data', [
                'filters' => [
                    'role' => ['op' => 'eq', 'val' => 'accounting'],
                    'status' => ['op' => 'eq', 'val' => 'inactive'],
                ],
                'sort' => [
                    ['col' => 'name', 'dir' => 'asc'],
                    ['col' => 'created_at', 'dir' => 'desc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $inactiveUser->getRouteKey())
            ->assertJsonPath('data.0.cells.name.raw', 'Archived Accountant');
        $this->assertZeroRawHtmlInGridCells($usersRes->json());

        // Auth Audit Logs SSR (mode="infinite") + InfiniteRowModel block loading + Hashids user_id enforcement
        foreach (range(1, 5) as $idx) {
            AuthAuditLog::query()->create([
                'user_id' => $this->admin->id,
                'email_attempted' => $this->admin->email,
                'event' => $idx === 1 ? 'login_failed' : 'login_success',
                'ip_address' => '10.0.0.'.$idx,
                'user_agent' => 'Mozilla/5.0 AuditBot '.$idx,
                'metadata' => ['reason' => 'block_check_'.$idx],
            ]);
        }

        $this->actingAs($this->admin)
            ->get(route('admin.auth-audit-logs.index'))
            ->assertOk()
            ->assertSee('data-grid-table-key="admin.auth_audit_logs"', false)
            ->assertSee('data-grid-mode="records"', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);

        // Raw integer user_id MUST return 404 (Hashids only!)
        $this->actingAs($this->admin)
            ->getJson(route('admin.auth-audit-logs.grid-data', ['user_id' => $this->admin->id]))
            ->assertNotFound();

        // Infinite block loading [0..2) with Hashid user_id
        $auditRes = $this->actingAs($this->admin)
            ->getJson(route('admin.auth-audit-logs.grid-data', [
                'mode' => 'infinite',
                'start_row' => 0,
                'end_row' => 2,
                'user_id' => $this->admin->getRouteKey(),
                'sort' => [
                    ['col' => 'created_at', 'dir' => 'desc'],
                    ['col' => 'event', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('infinite.start_row', 0)
            ->assertJsonPath('infinite.end_row', 2)
            ->assertJsonPath('infinite.last_row', 5);
        $this->assertZeroRawHtmlInGridCells($auditRes->json());

        // QBE filter by event on infinite endpoint
        $failedRes = $this->actingAs($this->admin)
            ->getJson(route('admin.auth-audit-logs.grid-data', [
                'mode' => 'infinite',
                'start_row' => 0,
                'end_row' => 25,
                'filters' => [
                    'event' => ['op' => 'eq', 'val' => 'login_failed'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('infinite.last_row', 1)
            ->assertJsonPath('data.0.cells.event.raw', 'login_failed');
        $this->assertZeroRawHtmlInGridCells($failedRes->json());
    }

    public function test_vs_best_infinite_grid_reuses_query_service_warms_cache_and_syncs_live_qbe_summary(): void
    {
        $this->travelTo('2026-10-28 10:00:00');
        Cache::flush();

        // Historical best for SCM440 Flat: awarded frozen price = 6.0 USD/kg
        $this->createImportOrderChain($this->importSupplierA, 'PO/HIST/BEST', [
            'material_name' => 'SCM440',
            'shape' => 'Flat',
            'price_per_kg' => 6.0,
            'po_status' => 'completed',
            'submitted_at' => '2026-02-01 09:00:00',
            'awarded' => true,
        ]);

        // Current offer 1: above best (10.0 vs 6.0)
        $prAbove = PurchaseRequisition::create([
            'period_id' => $this->periodOpen->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/CUR/ABOVE',
            'status' => 'bidding',
        ]);
        $itemAbove = $prAbove->items()->create([
            'material_name' => 'SCM440',
            'quantity' => 2,
            'shape' => 'Flat',
            'thickness' => 10,
            'width' => 100,
            'length' => 200,
            'weight_needed' => 5,
        ]);
        $quoteAbove = Quotation::create([
            'pr_id' => $prAbove->id,
            'supplier_id' => $this->importSupplierA->id,
            'exchange_rate_id' => $this->usdRate->id,
            'currency' => 'USD',
            'status' => 'submitted',
            'submitted_at' => '2026-10-05 09:00:00',
        ]);
        $quoteAbove->items()->create([
            'pr_item_id' => $itemAbove->id,
            'is_available' => true,
            'price_per_kg' => 10.0,
            'amount' => 100,
        ]);

        // Current offer 2: competitive (5.5 vs 6.0)
        $prComp = PurchaseRequisition::create([
            'period_id' => $this->periodOpen->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/CUR/COMP',
            'status' => 'bidding',
        ]);
        $itemComp = $prComp->items()->create([
            'material_name' => 'SCM440',
            'quantity' => 2,
            'shape' => 'Flat',
            'thickness' => 10,
            'width' => 100,
            'length' => 200,
            'weight_needed' => 5,
        ]);
        $quoteComp = Quotation::create([
            'pr_id' => $prComp->id,
            'supplier_id' => $this->importSupplierB->id,
            'exchange_rate_id' => $this->usdRate->id,
            'currency' => 'USD',
            'status' => 'submitted',
            'submitted_at' => '2026-10-06 09:00:00',
        ]);
        $quoteComp->items()->create([
            'pr_item_id' => $itemComp->id,
            'is_available' => true,
            'price_per_kg' => 5.5,
            'amount' => 55,
        ]);

        // SSR full page renders AG Grid (mode=infinite, variant=detail) without DataTables CDN
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.vs-best'))
            ->assertOk()
            ->assertSee('id="vsBestTable"', false)
            ->assertSee('"drillAction":"detail"', false)
            ->assertSee('"demotePrimaryLink":true', false)
            ->assertSee('data-grid-table-key="purchasing.comparison.vs_best"', false)
            ->assertSee('data-grid-mode="records"', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);

        // Unfiltered infinite request returns meta.summary + warms unfiltered summary cache + applies real multi-sort columns
        $unfiltered = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.vs-best.grid-data', [
                'mode' => 'infinite',
                'start_row' => 0,
                'end_row' => 25,
                'currency' => 'USD',
                'sort' => [
                    ['col' => 'potential_difference', 'dir' => 'desc'],
                    ['col' => 'material_name', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('meta.currency', 'USD')
            ->assertJsonCount(2, 'meta.sort')
            ->assertJsonPath('meta.sort.0.col', 'potential_difference')
            ->assertJsonPath('meta.sort.1.col', 'material_name')
            ->assertJsonStructure([
                'data',
                'infinite' => ['start_row', 'end_row', 'last_row'],
                'meta' => [
                    'currency',
                    'summary' => [
                        'total_rows',
                        'competitive_count',
                        'above_count',
                        'total_potential_difference_idr',
                        'average_diff_idr_per_kg',
                    ],
                ],
            ]);
        $this->assertZeroRawHtmlInGridCells($unfiltered->json());
        $firstVsBestRow = $unfiltered->json('data.0');
        $firstDetailAction = collect($firstVsBestRow['actions'] ?? [])->firstWhere('key', 'detail');
        $this->assertIsArray($firstDetailAction);
        $this->assertSame($firstVsBestRow['cells']['material_name']['href'] ?? null, $firstDetailAction['url'] ?? null);
        $this->assertGreaterThanOrEqual(2, (int) $unfiltered->json('meta.summary.total_rows'));
        $cacheKey = 'purchasing:vs_best_summary_unfiltered:v5:'.BusinessTime::today()->toDateString().':USD:'.HistoricalBenchmarkLine::cacheVersion()
            .':'.PurchaseOrder::totalsCacheVersion();
        $this->assertTrue(Cache::has($cacheKey), 'Unfiltered vs-best grid-data must warm the v5 summary cache.');

        // QBE filter on computed column `status = above_history` syncs live meta.summary
        $aboveOnly = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.vs-best.grid-data', [
                'mode' => 'infinite',
                'start_row' => 0,
                'end_row' => 25,
                'currency' => 'USD',
                'filters' => [
                    'status' => ['op' => 'eq', 'val' => 'above_history'],
                ],
            ]))
            ->assertOk();
        $this->assertZeroRawHtmlInGridCells($aboveOnly->json());
        $this->assertSame(1, (int) $aboveOnly->json('meta.summary.total_rows'));
        $this->assertSame(1, (int) $aboveOnly->json('meta.summary.above_count'));
        $this->assertSame(0, (int) $aboveOnly->json('meta.summary.competitive_count'));

        // Global search by shape ('Flat') and dimension ('200') MUST match BOTH grid rows and meta.summary (parity with VsBestPriceQueryService)
        foreach (['Flat', '200'] as $searchTerm) {
            $searchRes = $this->actingAs($this->purchasing)
                ->getJson(route('purchasing.comparison.vs-best.grid-data', [
                    'mode' => 'infinite',
                    'start_row' => 0,
                    'end_row' => 25,
                    'currency' => 'USD',
                    'search' => $searchTerm,
                ]))
                ->assertOk();
            $this->assertZeroRawHtmlInGridCells($searchRes->json());
            $this->assertGreaterThanOrEqual(2, (int) $searchRes->json('pagination.total'), "Search [{$searchTerm}] must return matching grid rows");
            $this->assertSame(
                (int) $searchRes->json('meta.summary.total_rows'),
                (int) $searchRes->json('pagination.total'),
                "Search [{$searchTerm}] grid row total must match meta.summary.total_rows",
            );
        }
    }

    public function test_purchasing_claims_periods_and_qc_inspections_grids_qbe_multisort_and_shared_filters(): void
    {
        [$poWaiting] = $this->createImportOrderChain($this->importSupplierA, 'PO/QC/WAIT-01', [
            'po_status' => 'waiting_qc',
            'actual_arrival' => '2026-10-16',
        ]);
        [$poNg] = $this->createImportOrderChain($this->importSupplierA, 'PO/QC/NG-02', [
            'po_status' => 'claim_needed',
            'actual_arrival' => '2026-10-14',
        ]);
        [$poClaimed] = $this->createImportOrderChain($this->importSupplierB, 'PO/QC/CLM-03', [
            'po_status' => 'completed',
            'actual_arrival' => '2026-10-10',
        ]);

        // Unclaimed NG inspection -> appears in purchasing.claims.action_needed AND qc.inspections.history
        QcInspection::create([
            'po_id' => $poNg->id,
            'inspected_by' => $this->qc->id,
            'status' => 'ng',
            'inspected_at' => '2026-10-15 10:00:00',
        ]);

        $claimedInspection = QcInspection::create([
            'po_id' => $poClaimed->id,
            'inspected_by' => $this->qc->id,
            'status' => 'ng',
            'inspected_at' => '2026-10-11 10:00:00',
        ]);

        $claim = MaterialClaim::create([
            'inspection_id' => $claimedInspection->id,
            'po_id' => $poClaimed->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $this->importSupplierB->id,
            'status' => 'pending',
            'description' => 'Surface rust on coil',
            'resolution_expected' => 'Replacement',
            'deadline' => '2026-10-30',
        ]);

        // 1. Purchasing Claims (2 tabbed grids)
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.claims.index'))
            ->assertOk()
            ->assertSee('data-grid-table-key="purchasing.claims.action_needed"', false)
            ->assertSee('data-grid-table-key="purchasing.claims.history"', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);

        $actionRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.claims.action-needed.grid-data', [
                'sort' => [
                    ['col' => 'status', 'dir' => 'desc'],
                    ['col' => 'po_number', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'meta.sort')
            ->assertJsonPath('meta.sort.0.col', 'status')
            ->assertJsonPath('meta.sort.1.col', 'po_number')
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.cells.po_number.raw', 'PO/QC/NG-02');
        $this->assertZeroRawHtmlInGridCells($actionRes->json());

        // Virtual claim_number QBE filter accepts CLM-<HASH> and rejects raw integer ID
        $historyMatch = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.claims.history.grid-data', [
                'filters' => [
                    'claim_number' => ['op' => 'contains', 'val' => $claim->claim_number],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $claim->getRouteKey())
            ->assertJsonPath('data.0.cells.claim_number.formatted', $claim->claim_number);
        $this->assertZeroRawHtmlInGridCells($historyMatch->json());

        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.claims.history.grid-data', [
                'filters' => [
                    'claim_number' => ['op' => 'contains', 'val' => (string) $claim->id],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);

        // 2. Purchasing Periods
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.periods.index'))
            ->assertOk()
            ->assertSee('data-grid-table-key="purchasing.periods"', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);

        $periodsRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.periods.grid-data', [
                'filters' => [
                    'status' => ['op' => 'eq', 'val' => 'open'],
                ],
                'sort' => [
                    ['col' => 'year', 'dir' => 'desc'],
                    ['col' => 'name', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'meta.sort')
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.cells.name.raw', 'October 2026');
        $this->assertZeroRawHtmlInGridCells($periodsRes->json());

        // Numeric year column handles both numeric and non-numeric global search cleanly in MySQL
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.periods.grid-data', ['search' => '2026']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2);
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.periods.grid-data', ['search' => 'October']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);

        // 3. QC Inspections (2 tabbed grids sharing InspectionExportFilters)
        $this->actingAs($this->qc)
            ->get(route('qc.inspections.index'))
            ->assertOk()
            ->assertSee('data-grid-table-key="qc.inspections.waiting"', false)
            ->assertSee('data-grid-table-key="qc.inspections.history"', false)
            ->assertSee('data-export-grid-source="#historyTable"', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);

        $qcWait = $this->actingAs($this->qc)
            ->getJson(route('qc.inspections.waiting.grid-data', [
                'filters' => [
                    'supplier_name' => ['op' => 'contains', 'val' => 'Alpha Import'],
                ],
                'sort' => [
                    ['col' => 'actual_arrival', 'dir' => 'asc'],
                    ['col' => 'po_number', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poWaiting->getRouteKey())
            ->assertJsonPath('data.0.cells.po_number.raw', 'PO/QC/WAIT-01');
        $this->assertZeroRawHtmlInGridCells($qcWait->json());

        // InspectionExportFilters shared filters (status + start_date/end_date) + QBE supplier_name
        $qcHist = $this->actingAs($this->qc)
            ->getJson(route('qc.inspections.history.grid-data', [
                'status' => 'ng',
                'start_date' => '2026-10-10',
                'end_date' => '2026-10-12',
                'filters' => [
                    'supplier_name' => ['op' => 'contains', 'val' => 'Beta Import'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $claimedInspection->getRouteKey());
        $this->assertZeroRawHtmlInGridCells($qcHist->json());
    }

    public function test_supplier_claims_and_price_history_infinite_grid_enforce_strict_supplier_isolation(): void
    {
        [$poA] = $this->createImportOrderChain($this->importSupplierA, 'PO/SUP/ALPHA-01', [
            'material_name' => 'SKD11',
            'price_per_kg' => 7.25,
            'po_status' => 'completed',
        ]);
        [$poB] = $this->createImportOrderChain($this->importSupplierB, 'PO/SUP/BETA-02', [
            'material_name' => 'NAK80',
            'price_per_kg' => 12.50,
            'po_status' => 'completed',
        ]);

        $inspA = QcInspection::create(['po_id' => $poA->id, 'inspected_by' => $this->qc->id, 'status' => 'ng', 'inspected_at' => now()]);
        $inspB = QcInspection::create(['po_id' => $poB->id, 'inspected_by' => $this->qc->id, 'status' => 'ng', 'inspected_at' => now()]);

        $claimA = MaterialClaim::create([
            'inspection_id' => $inspA->id,
            'po_id' => $poA->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $this->importSupplierA->id,
            'status' => 'pending',
            'description' => 'Alpha tolerance defect',
            'resolution_expected' => 'Credit note',
            'deadline' => '2026-11-15',
        ]);
        $claimB = MaterialClaim::create([
            'inspection_id' => $inspB->id,
            'po_id' => $poB->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $this->importSupplierB->id,
            'status' => 'pending',
            'description' => 'Beta secret claim',
            'resolution_expected' => 'Replace',
            'deadline' => '2026-11-15',
        ]);

        // 1. Supplier Claims SSR + strict isolation
        $this->actingAs($this->importSupplierA)
            ->get(route('supplier.claims.index'))
            ->assertOk()
            ->assertSee('data-grid-table-key="supplier.claims"', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);

        $supClaims = $this->actingAs($this->importSupplierA)
            ->getJson(route('supplier.claims.grid-data', [
                'sort' => [
                    ['col' => 'created_at', 'dir' => 'desc'],
                    ['col' => 'status', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $claimA->getRouteKey())
            ->assertJsonPath('data.0.cells.claim_number.formatted', $claimA->claim_number);
        $this->assertZeroRawHtmlInGridCells($supClaims->json());
        $this->assertStringNotContainsString('PO/SUP/BETA-02', $supClaims->getContent());

        // Supplier A searching for Supplier B's claim_number gets 0 rows
        $this->actingAs($this->importSupplierA)
            ->getJson(route('supplier.claims.grid-data', [
                'filters' => [
                    'claim_number' => ['op' => 'contains', 'val' => $claimB->claim_number],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);

        // 2. Supplier Price History SSR (mode=infinite) + strict isolation + infinite block
        $this->actingAs($this->importSupplierA)
            ->get(route('supplier.price-history.index'))
            ->assertOk()
            ->assertSee('data-grid-table-key="supplier.price_history"', false)
            ->assertSee('data-grid-mode="records"', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);

        $priceHist = $this->actingAs($this->importSupplierA)
            ->getJson(route('supplier.price-history.grid-data', [
                'mode' => 'infinite',
                'start_row' => 0,
                'end_row' => 25,
                'sort' => [
                    ['col' => 'last_submitted_at', 'dir' => 'desc'],
                    ['col' => 'latest_price', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'meta.sort')
            ->assertJsonPath('meta.sort.0.col', 'last_submitted_at')
            ->assertJsonPath('meta.sort.1.col', 'latest_price')
            ->assertJsonPath('infinite.last_row', 1)
            ->assertJsonPath('data.0.cells.material_name.raw', 'SKD11');
        $this->assertZeroRawHtmlInGridCells($priceHist->json());
        $this->assertStringNotContainsString('NAK80', $priceHist->getContent());
        $this->assertStringNotContainsString('PO/SUP/BETA-02', $priceHist->getContent());
    }

    public function test_local_goods_receipts_grid_supports_multisort_max_3_detail_striping_and_strict_ownership_isolation(): void
    {
        $po = LocalPurchaseOrder::create([
            'supplier_id' => $this->localSupplierA->id,
            'po_number' => 'LPO/GR/2026/001',
            'po_date' => '2026-10-01',
            'total_amount' => '1500000.00',
            'currency' => 'IDR',
            'status' => 'OPEN',
        ]);

        $grA = LocalGoodsReceipt::create([
            'local_purchase_order_id' => $po->id,
            'gr_number' => 'GR-001',
            'gr_date' => '2026-10-02',
            'qty' => '5.000',
            'uom' => 'pcs',
            'description' => 'Precision Bearing',
            'status' => 'AVAILABLE',
            'source' => 'MANUAL',
        ]);
        LocalGoodsReceipt::create([
            'local_purchase_order_id' => $po->id,
            'gr_number' => 'GR-002',
            'gr_date' => '2026-10-03',
            'qty' => '2.000',
            'uom' => 'pcs',
            'description' => 'Hydraulic Seal Kit',
            'status' => 'AVAILABLE',
            'source' => 'IMPORT',
        ]);
        LocalGoodsReceipt::create([
            'local_purchase_order_id' => $po->id,
            'gr_number' => 'GR-999-CANCELLED',
            'gr_date' => '2026-10-04',
            'qty' => '1.000',
            'uom' => 'pcs',
            'description' => 'Cancelled Item',
            'status' => 'CANCELLED',
            'source' => 'MANUAL',
        ]);

        // Staff SSR renders detail AG Grid with nameColumn Hybrid Striping and zero DataTables CDN
        $this->actingAs($this->finance)
            ->get(route('finance.local-procurement.show', $po))
            ->assertOk()
            ->assertSee('id="poGoodsReceiptsTable"', false)
            ->assertSee('data-gr-table', false)
            ->assertSee('data-grid-table-key="local_procurement.goods_receipts"', false)
            ->assertSee('data-grid-variant="detail"', false)
            ->assertSee('"nameColumn":true', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);

        // Local Supplier SSR renders read-only detail AG Grid with local_supplier.goods_receipts key
        $this->actingAs($this->localSupplierA)
            ->get(route('local-supplier.purchase-orders.show', $po))
            ->assertOk()
            ->assertSee('id="poGoodsReceiptsTable"', false)
            ->assertSee('data-grid-table-key="local_supplier.goods_receipts"', false)
            ->assertSee('data-grid-variant="detail"', false)
            ->assertSee('"nameColumn":true', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);

        // Staff grid-data sees all 3 rows, supports multi-sort max:3 (4th dropped), and provides modal metadata
        $staffGrid = $this->actingAs($this->finance)
            ->getJson(route('finance.local-procurement.goods-receipts.grid-data', [
                'purchaseOrder' => $po,
                'sort' => [
                    ['col' => 'status', 'dir' => 'asc'],
                    ['col' => 'gr_date', 'dir' => 'desc'],
                    ['col' => 'gr_number', 'dir' => 'asc'],
                    ['col' => 'qty', 'dir' => 'desc'], // 4th capped to max:3
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonCount(3, 'meta.sort');
        $this->assertZeroRawHtmlInGridCells($staffGrid->json());
        $byHash = collect($staffGrid->json('data'))->keyBy('id');
        $this->assertTrue($byHash->has($grA->getRouteKey()));
        $this->assertIsArray($byHash[$grA->getRouteKey()]['meta']['edit_data']);

        // Staff QBE filter by source=IMPORT
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.local-procurement.goods-receipts.grid-data', [
                'purchaseOrder' => $po,
                'filters' => [
                    'source' => ['op' => 'eq', 'val' => 'IMPORT'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.cells.gr_number.raw', 'GR-002');

        // Local supplier sees only 2 non-cancelled GRs, has no edit_data, and cannot request CANCELLED
        $supGrid = $this->actingAs($this->localSupplierA)
            ->getJson(route('local-supplier.purchase-orders.goods-receipts.grid-data', [
                'purchaseOrder' => $po,
                'sort' => [
                    ['col' => 'gr_date', 'dir' => 'asc'],
                    ['col' => 'gr_number', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('data.0.cells.gr_number.raw', 'GR-001');
        $this->assertZeroRawHtmlInGridCells($supGrid->json());
        $this->assertStringNotContainsString('GR-999-CANCELLED', $supGrid->getContent());
        $this->assertArrayNotHasKey('edit_data', $supGrid->json('data.0.meta'));

        $this->actingAs($this->localSupplierA)
            ->getJson(route('local-supplier.purchase-orders.goods-receipts.grid-data', [
                'purchaseOrder' => $po,
                'status' => 'CANCELLED',
            ]))
            ->assertUnprocessable();

        // Raw integer LocalPurchaseOrder ID rejected with 404
        $this->actingAs($this->localSupplierA)
            ->getJson('/local-supplier/purchase-orders/'.$po->id.'/goods-receipts/grid-data')
            ->assertNotFound();

        // Staff AG Grid endpoint accepts multi-sort up to 3 columns without error
        $this->actingAs($this->finance)
            ->getJson(route('finance.local-procurement.goods-receipts.grid-data', [
                'purchaseOrder' => $po,
                'sort' => [
                    ['col' => 'gr_date', 'dir' => 'desc'],
                    ['col' => 'gr_number', 'dir' => 'asc'],
                    ['col' => 'qty', 'dir' => 'desc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_timestamp_backed_grid_date_cells_align_raw_and_formatted_in_business_timezone(): void
    {
        // 2026-10-15 19:00:00 UTC == 2026-10-16 02:00:00 Asia/Jakarta (WIB next-day boundary)
        $utcEvening = '2026-10-15 19:00:00';

        $mat = MaterialMaster::create([
            'material_code' => 'TZ-MAT-01',
            'normalized_code' => 'tz-mat-01',
            'raw_category' => 'Tool Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_OTHER,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_UNKNOWN,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $mat->forceFill(['updated_at' => $utcEvening])->saveQuietly();

        $rule = HsCodeRule::create([
            'rule_key' => 'rule_tz_boundary',
            'hs_code' => '7228.99.00',
            'material_category' => MaterialMaster::HS_CATEGORY_OTHER,
            'shape' => 'Flat',
            'conditions' => ['thickness' => ['min' => 1, 'min_inclusive' => true]],
            'priority' => 50,
            'status' => HsCodeRule::STATUS_ACTIVE,
            'source_refs' => ['TZ-TEST'],
            'created_by' => $this->admin->id,
        ]);
        $rule->forceFill(['updated_at' => $utcEvening])->saveQuietly();

        $tzUser = User::factory()->create([
            'role' => 'employee',
            'name' => 'WIB Boundary User',
            'is_active' => true,
        ]);
        $tzUser->forceFill(['created_at' => $utcEvening])->saveQuietly();

        [$po] = $this->createImportOrderChain($this->importSupplierA, 'PO/TZ/2026/001', ['po_status' => 'claim_needed']);
        $insp = QcInspection::create([
            'po_id' => $po->id,
            'inspected_by' => $this->qc->id,
            'status' => 'ng',
            'inspected_at' => $utcEvening,
        ]);
        $claim = MaterialClaim::create([
            'inspection_id' => $insp->id,
            'po_id' => $po->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $this->importSupplierA->id,
            'status' => 'pending',
            'description' => 'TZ boundary claim',
            'resolution_expected' => 'Replacement',
            'deadline' => '2026-10-30',
        ]);
        $claim->forceFill(['created_at' => $utcEvening])->saveQuietly();

        $this->actingAs($this->admin)
            ->getJson(route('admin.material-masters.grid-data', ['search' => 'TZ-MAT-01']))
            ->assertOk()
            ->assertJsonPath('data.0.cells.updated_at.raw', '2026-10-16')
            ->assertJsonPath('data.0.cells.updated_at.formatted', '16 Oct 2026');

        $this->actingAs($this->admin)
            ->getJson(route('admin.hs-code-rules.grid-data', ['search' => '7228.99.00']))
            ->assertOk()
            ->assertJsonPath('data.0.cells.updated_at.raw', '2026-10-16')
            ->assertJsonPath('data.0.cells.updated_at.formatted', '16 Oct 2026');

        $this->actingAs($this->admin)
            ->getJson(route('admin.users.grid-data', ['search' => 'WIB Boundary User']))
            ->assertOk()
            ->assertJsonPath('data.0.cells.created_at.raw', '2026-10-16')
            ->assertJsonPath('data.0.cells.created_at.formatted', '16 Oct 2026');

        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.claims.history.grid-data', [
                'filters' => ['claim_number' => ['op' => 'eq', 'val' => $claim->claim_number]],
            ]))
            ->assertOk()
            ->assertJsonPath('data.0.cells.created_at.raw', '2026-10-16')
            ->assertJsonPath('data.0.cells.created_at.formatted', '16 Oct 2026');

        $this->actingAs($this->importSupplierA)
            ->getJson(route('supplier.claims.grid-data', [
                'filters' => ['claim_number' => ['op' => 'eq', 'val' => $claim->claim_number]],
            ]))
            ->assertOk()
            ->assertJsonPath('data.0.cells.created_at.raw', '2026-10-16')
            ->assertJsonPath('data.0.cells.created_at.formatted', '16 Oct 2026');
    }
}

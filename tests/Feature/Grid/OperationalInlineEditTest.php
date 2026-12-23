<?php

namespace Tests\Feature\Grid;

use App\Http\Controllers\LocalGoodsReceiptTableController;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LocalGoodsReceipt;
use App\Models\Supplier;
use App\Models\SupplierGoodsLocation;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\LocalInvoice\LocalProcurementMasterService;
use App\Support\Grid\EmployeeGridBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class OperationalInlineEditTest extends TestCase
{
    use RefreshDatabase;

    private User $finance;

    private User $ga;

    private User $purchasing;

    private User $importSupplier;

    private User $otherImportSupplier;

    private User $localSupplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->finance = User::factory()->create([
            'role' => 'finance',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $this->ga = User::factory()->create([
            'role' => 'ga',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $this->purchasing = User::factory()->create([
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->importSupplier = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        SupplierScope::firstOrCreate(['supplier_id' => $this->importSupplier->id, 'scope' => 'import']);
        $this->importSupplier->forgetSupplierScopes();

        $this->otherImportSupplier = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        SupplierScope::firstOrCreate(['supplier_id' => $this->otherImportSupplier->id, 'scope' => 'import']);
        $this->otherImportSupplier->forgetSupplierScopes();

        $this->localSupplier = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $this->localSupplier->supplierScopes()->delete();
        $this->localSupplier->supplierScopes()->create(['scope' => 'local']);
        $this->localSupplier->forgetSupplierScopes();
    }

    public function test_employees_inline_edit_enforces_ga_vs_finance_department_boundary_head_guard_and_account_sync(): void
    {
        $deptOps = Department::create(['name' => 'Operations', 'is_active' => true]);
        $deptEng = Department::create(['name' => 'Engineering', 'is_active' => true]);
        $deptInactive = Department::create(['name' => 'Archived Dept', 'is_active' => false]);

        $empLogin = User::factory()->create([
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $headLogin = User::factory()->create([
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $emp = Employee::create([
            'user_id' => $empLogin->id,
            'name' => 'Budi Santoso',
            'npk' => 'NPK-1001',
            'department_id' => $deptOps->id,
            'department' => 'Operations',
            'bank_name' => 'BCA',
            'account_number' => '1122334455',
            'account_holder_name' => 'Budi Santoso',
            'is_active' => true,
        ]);
        $headEmp = Employee::create([
            'user_id' => $headLogin->id,
            'name' => 'Kepala Divisi',
            'npk' => 'NPK-9001',
            'department_id' => $deptOps->id,
            'department' => 'Operations',
            'bank_name' => 'MANDIRI',
            'account_number' => '9988776655',
            'account_holder_name' => 'Kepala Divisi',
            'is_active' => true,
        ]);
        $deptOps->update(['head_employee_id' => $headEmp->id]);

        // GA grid columns must not configure department as inline-editable.
        $gaIndexCols = $this->actingAs($this->ga)
            ->get(route('ga.employees.index'))
            ->assertOk()
            ->viewData('gridColumns');
        $gaDeptCol = collect($gaIndexCols)->firstWhere('field', 'department');
        $this->assertArrayNotHasKey('inline', $gaDeptCol);

        $financeCols = app(EmployeeGridBuilder::class)->columnDefinitions(true, [['value' => $deptEng->hash, 'label' => 'Engineering']]);
        $this->assertTrue(collect($financeCols)->firstWhere('field', 'department')['inline']['editable']);

        // GA grid data disables department in row metadata.
        $gaGrid = $this->actingAs($this->ga)
            ->getJson(route('ga.employees.grid-data', ['per_page' => 50]))
            ->assertOk()
            ->json('data');
        $gaEmpRow = collect($gaGrid)->firstWhere('id', $emp->hash);
        $this->assertSame(['department'], $gaEmpRow['meta']['inline']['disabled_fields']);

        // GA attempting to tamper with department is strictly forbidden (403).
        $this->actingAs($this->ga)
            ->patchJson(route('ga.employees.inline-update'), [
                'rows' => [[
                    'id' => $emp->hash,
                    'version' => $gaEmpRow['meta']['inline']['version'],
                    'changes' => ['department' => $deptEng->hash],
                ]],
            ])
            ->assertForbidden();

        // GA editing name succeeds while bank column is rejected cleanly by column allowlist.
        $this->actingAs($this->ga)
            ->patchJson(route('ga.employees.inline-update'), [
                'rows' => [[
                    'id' => $emp->hash,
                    'version' => $gaEmpRow['meta']['inline']['version'],
                    'changes' => ['bank_name' => 'BRI'],
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('rows.0.changes.bank_name');

        $gaRename = $this->actingAs($this->ga)
            ->patchJson(route('ga.employees.inline-update'), [
                'rows' => [[
                    'id' => $emp->hash,
                    'version' => $gaEmpRow['meta']['inline']['version'],
                    'changes' => ['name' => 'Budi GA Updated'],
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'saved');
        $this->assertSame('Budi GA Updated', $emp->fresh()->name);

        // Stale GA version triggers 409 with current_row.
        $this->actingAs($this->ga)
            ->patchJson(route('ga.employees.inline-update'), [
                'rows' => [[
                    'id' => $emp->hash,
                    'version' => $gaEmpRow['meta']['inline']['version'],
                    'changes' => ['name' => 'Stale GA'],
                ]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('results.0.current_row.id', $emp->hash);

        // Finance can move employee to active department AND deactivate in a partial batch alongside a blocked head deactivation -> 207.
        $finGrid = $this->actingAs($this->finance)
            ->getJson(route('finance.employees.grid-data', ['per_page' => 50]))
            ->assertOk()
            ->json('data');
        $finEmpRow = collect($finGrid)->firstWhere('id', $emp->hash);
        $finHeadRow = collect($finGrid)->firstWhere('id', $headEmp->hash);

        $batch = $this->actingAs($this->finance)
            ->patchJson(route('finance.employees.inline-update'), [
                'rows' => [
                    [
                        'id' => $emp->hash,
                        'version' => $finEmpRow['meta']['inline']['version'],
                        'changes' => [
                            'name' => 'Budi Finance Updated',
                            'department' => $deptEng->hash,
                            'status' => 'inactive',
                        ],
                    ],
                    [
                        'id' => $headEmp->hash,
                        'version' => $finHeadRow['meta']['inline']['version'],
                        'changes' => [
                            'name' => 'Should Rollback Head',
                            'status' => 'inactive',
                        ],
                    ],
                ],
            ])
            ->assertStatus(207);

        $this->assertSame('saved', $batch->json('results.0.status'));
        $this->assertSame('validation_error', $batch->json('results.1.status'));
        $this->assertArrayHasKey('status', $batch->json('results.1.errors'));

        $empFresh = $emp->fresh();
        $this->assertSame('Budi Finance Updated', $empFresh->name);
        $this->assertSame($deptEng->id, $empFresh->department_id);
        $this->assertSame('Engineering', $empFresh->department);
        $this->assertFalse($empFresh->is_active);
        $this->assertSame('NPK-1001', $empFresh->npk);
        $this->assertSame('BCA', $empFresh->bank_name);
        $this->assertSame('1122334455', $empFresh->account_number);
        $this->assertFalse($empLogin->fresh()->is_active);
        // Atomic rollback verified on Department Head row.
        $this->assertSame('Kepala Divisi', $headEmp->fresh()->name);
        $this->assertTrue($headEmp->fresh()->is_active);

        // Moving to inactive department is rejected on 'department'.
        $vEmp2 = $batch->json('results.0.row.meta.inline.version');
        $this->actingAs($this->finance)
            ->patchJson(route('finance.employees.inline-update'), [
                'rows' => [[
                    'id' => $emp->hash,
                    'version' => $vEmp2,
                    'changes' => ['department' => $deptInactive->hash],
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['results' => [['errors' => ['department']]]]);
    }

    public function test_supplier_goods_locations_inline_edit_preserves_contact_fields_and_blocks_cross_supplier_idor(): void
    {
        $ownLoc = SupplierGoodsLocation::create([
            'supplier_id' => $this->importSupplier->id,
            'name' => 'Osaka Mill',
            'contact' => 'Kenji',
            'address' => '1-2-3 Namba',
            'city' => 'Osaka',
            'country' => 'Legacy Japan Text',
            'telephone' => '+81-6-0000-1111',
            'mobile' => '+81-90-1234-5678',
            'fax' => '+81-6-0000-2222',
            'email' => 'osaka@mill.example',
            'is_default' => true,
            'created_by' => $this->importSupplier->id,
            'updated_by' => $this->importSupplier->id,
        ]);
        $foreignLoc = SupplierGoodsLocation::create([
            'supplier_id' => $this->otherImportSupplier->id,
            'name' => 'Foreign Mill',
            'address' => '99 Harbor Rd',
            'city' => 'Busan',
            'country' => 'KR',
            'is_default' => true,
            'created_by' => $this->otherImportSupplier->id,
            'updated_by' => $this->otherImportSupplier->id,
        ]);

        $rows = $this->actingAs($this->importSupplier)
            ->getJson(route('supplier.goods-locations.grid-data', ['per_page' => 50]))
            ->assertOk()
            ->json('data');

        $row = collect($rows)->firstWhere('id', $ownLoc->getRouteKey());
        $this->assertNotNull($row);
        $this->assertSame(
            'Legacy Japan Text',
            $row['meta']['inline']['extra_options']['country'][0]['value'] ?? null,
        );

        // Editing city without changing legacy unmapped country preserves legacy country, phones, email, and is_default.
        $res1 = $this->actingAs($this->importSupplier)
            ->patchJson(route('supplier.goods-locations.inline-update'), [
                'rows' => [[
                    'id' => $ownLoc->getRouteKey(),
                    'version' => $row['meta']['inline']['version'],
                    'changes' => [
                        'name' => 'Osaka Main Plant',
                        'city' => 'Kobe',
                    ],
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'saved');

        $fresh = $ownLoc->fresh();
        $this->assertSame('Osaka Main Plant', $fresh->name);
        $this->assertSame('Kobe', $fresh->city);
        $this->assertSame('Legacy Japan Text', $fresh->country);
        $this->assertSame('+81-6-0000-1111', $fresh->telephone);
        $this->assertSame('+81-90-1234-5678', $fresh->mobile);
        $this->assertSame('+81-6-0000-2222', $fresh->fax);
        $this->assertSame('osaka@mill.example', $fresh->email);
        $this->assertTrue((bool) $fresh->is_default);

        // Changing country enforces valid ISO code, then accepts 'JP'.
        $v2 = $res1->json('results.0.row.meta.inline.version');
        $this->actingAs($this->importSupplier)
            ->patchJson(route('supplier.goods-locations.inline-update'), [
                'rows' => [[
                    'id' => $ownLoc->getRouteKey(),
                    'version' => $v2,
                    'changes' => ['country' => 'ZZ'],
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['results' => [['errors' => ['country']]]]);

        $res2 = $this->actingAs($this->importSupplier)
            ->patchJson(route('supplier.goods-locations.inline-update'), [
                'rows' => [[
                    'id' => $ownLoc->getRouteKey(),
                    'version' => $v2,
                    'changes' => ['country' => 'jp', 'contact' => null],
                ]],
            ])
            ->assertOk();
        $this->assertSame('JP', $ownLoc->fresh()->country);
        $this->assertNull($ownLoc->fresh()->contact);

        // Cross-supplier IDOR attempt fails with 'not_found' and does not leak foreign record.
        $this->actingAs($this->importSupplier)
            ->patchJson(route('supplier.goods-locations.inline-update'), [
                'rows' => [[
                    'id' => $foreignLoc->getRouteKey(),
                    'version' => 'any-version-token-123',
                    'changes' => ['city' => 'Hijacked'],
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('results.0.status', 'not_found');
        $this->assertSame('Busan', $foreignLoc->fresh()->city);

        // Stale version yields 409 Conflict with current_row.
        $this->actingAs($this->importSupplier)
            ->patchJson(route('supplier.goods-locations.inline-update'), [
                'rows' => [[
                    'id' => $ownLoc->getRouteKey(),
                    'version' => $v2,
                    'changes' => ['city' => 'Stale'],
                ]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.current_row.id', $ownLoc->getRouteKey());

        // Local-only supplier cannot use import goods-locations inline endpoint.
        $this->actingAs($this->localSupplier)
            ->patchJson(route('supplier.goods-locations.inline-update'), [
                'rows' => [[
                    'id' => $ownLoc->getRouteKey(),
                    'version' => $res2->json('results.0.row.meta.inline.version'),
                    'changes' => ['city' => 'Blocked'],
                ]],
            ])
            ->assertForbidden();
    }

    public function test_local_goods_receipts_inline_edit_gates_available_rows_preserves_financial_fields_and_blocks_cross_po_and_supplier(): void
    {
        $this->assertFalse(Route::has('local-supplier.purchase-orders.goods-receipts.inline-update'));

        Supplier::create([
            'user_id' => $this->localSupplier->id,
            'company_name' => 'PT Steel Lokal',
            'category' => 'Raw Material',
            'is_pkp' => false,
            'payment_term_days' => 30,
        ]);

        $master = app(LocalProcurementMasterService::class);
        $poA = $master->createPurchaseOrder($this->finance, [
            'po_number' => 'PO-LGR-001',
            'supplier_id' => $this->localSupplier->id,
            'po_date' => '2026-10-01',
            'total_amount' => '5000000.00',
            'description' => 'PO A',
        ]);
        $poB = $master->createPurchaseOrder($this->finance, [
            'po_number' => 'PO-LGR-002',
            'supplier_id' => $this->localSupplier->id,
            'po_date' => '2026-10-02',
            'total_amount' => '3000000.00',
            'description' => 'PO B',
        ]);

        $grAvailable = $master->createGoodsReceipt($this->finance, $poA, [
            'gr_number' => 'GR-001',
            'gr_date' => '2026-10-05',
            'qty' => '10.500',
            'uom' => 'pcs',
            'unit_price' => '100000.00',
            'receipt_amount' => '1050000.00',
            'po_line_reference' => 'LINE-10',
            'description' => 'Steel Sheet',
            'notes' => 'Keep internal inspection note',
        ]);
        $grReserved = $master->createGoodsReceipt($this->finance, $poA, [
            'gr_number' => 'GR-002',
            'gr_date' => '2026-10-06',
            'qty' => '5',
            'uom' => 'kg',
            'description' => 'Reserved Bar',
        ]);
        $grReserved->forceFill(['status' => LocalGoodsReceipt::STATUS_RESERVED])->save();

        $grOtherPo = $master->createGoodsReceipt($this->finance, $poB, [
            'gr_number' => 'GR-OTHER-PO',
            'gr_date' => '2026-10-07',
            'qty' => '2',
            'uom' => 'box',
            'description' => 'PO B Item',
        ]);

        // Finance gridData exposes editable=true only on AVAILABLE row.
        $finRows = $this->actingAs($this->finance)
            ->getJson(route('finance.local-procurement.goods-receipts.grid-data', $poA))
            ->assertOk()
            ->json('data');

        $availRow = collect($finRows)->firstWhere('id', $grAvailable->getRouteKey());
        $resRow = collect($finRows)->firstWhere('id', $grReserved->getRouteKey());
        $this->assertTrue($availRow['meta']['inline']['editable']);
        $this->assertFalse($resRow['meta']['inline']['editable']);

        // Local-supplier endpoint emits NO inline metadata and readOnly column defs omit inline.
        $supplierCols = LocalGoodsReceiptTableController::gridColumnDefinitions(readOnly: true);
        foreach ($supplierCols as $col) {
            $this->assertArrayNotHasKey('inline', $col);
        }
        $supplierRows = $this->actingAs($this->localSupplier)
            ->getJson(route('local-supplier.purchase-orders.goods-receipts.grid-data', $poA))
            ->assertOk()
            ->json('data');
        $this->assertArrayNotHasKey('inline', $supplierRows[0]['meta'] ?? []);

        // Partial batch on PO A: AVAILABLE row saves cleanly via Purchasing, RESERVED row rejected, cross-PO GR rejected as not_found -> 207.
        $batch = $this->actingAs($this->purchasing)
            ->patchJson(route('purchasing.local-procurement.goods-receipts.inline-update', $poA), [
                'rows' => [
                    [
                        'id' => $grAvailable->getRouteKey(),
                        'version' => $availRow['meta']['inline']['version'],
                        'changes' => [
                            'gr_number' => 'GR-001-REV',
                            'gr_date' => '2026-10-12',
                            'description' => 'Steel Plate Grade A',
                            'qty' => '12.25',
                            'uom' => 'KG',
                        ],
                    ],
                    [
                        'id' => $grReserved->getRouteKey(),
                        'version' => $resRow['meta']['inline']['version'],
                        'changes' => ['qty' => '9'],
                    ],
                    [
                        'id' => $grOtherPo->getRouteKey(),
                        'version' => 'any-token',
                        'changes' => ['description' => 'Cross-PO IDOR'],
                    ],
                ],
            ])
            ->assertStatus(207);

        $this->assertSame('saved', $batch->json('results.0.status'));
        $this->assertSame('validation_error', $batch->json('results.1.status'));
        $this->assertArrayHasKey('gr_number', $batch->json('results.1.errors'));
        $this->assertSame('not_found', $batch->json('results.2.status'));

        $fresh = $grAvailable->fresh();
        $this->assertSame('GR-001-REV', $fresh->gr_number);
        $this->assertSame('2026-10-12', $fresh->gr_date?->format('Y-m-d'));
        $this->assertSame('Steel Plate Grade A', $fresh->description);
        $this->assertSame('12.2500', $fresh->qty);
        $this->assertSame('kg', $fresh->uom);
        // Preserved financial & line metadata!
        $this->assertSame('Keep internal inspection note', $fresh->notes);
        $this->assertSame('100000.00', $fresh->unit_price);
        $this->assertSame('1050000.00', $fresh->receipt_amount);
        $this->assertSame('LINE-10', $fresh->po_line_reference);
        // Cross-PO untouched.
        $this->assertSame('PO B Item', $grOtherPo->fresh()->description);

        // Stale version returns 409 Conflict, and localSupplier gets 403.
        $this->actingAs($this->finance)
            ->patchJson(route('finance.local-procurement.goods-receipts.inline-update', $poA), [
                'rows' => [[
                    'id' => $grAvailable->getRouteKey(),
                    'version' => $availRow['meta']['inline']['version'],
                    'changes' => ['description' => 'Stale Edit'],
                ]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('results.0.current_row.id', $grAvailable->getRouteKey());

        $this->actingAs($this->localSupplier)
            ->patchJson(route('finance.local-procurement.goods-receipts.inline-update', $poA), [
                'rows' => [[
                    'id' => $grAvailable->getRouteKey(),
                    'version' => $batch->json('results.0.row.meta.inline.version'),
                    'changes' => ['description' => 'Supplier Forbidden'],
                ]],
            ])
            ->assertForbidden();
    }
}

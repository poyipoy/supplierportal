<?php

namespace Tests\Feature\Security;

use App\Models\AuthAuditLog;
use App\Models\ExchangeRate;
use App\Models\MaterialClaim;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Yajra\DataTables\Facades\DataTables;

class DataTablesOracleHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_safe_datatables_engines_block_sensitive_columns_and_un_eager_loaded_nested_relations(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Oracle Target User']);
        $admin->forceFill(['two_factor_secret' => 'TOP-SECRET-TOTP'])->saveQuietly();

        $supplier = User::factory()->create(['role' => 'supplier', 'name' => 'Oracle Supplier']);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'name' => 'Oracle Buyer']);
        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => '2026-08-01',
            'created_by' => $purchasing->id,
        ]);
        $period = Period::create([
            'name' => 'August 2026',
            'month' => 8,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $purchasing->id,
        ]);
        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $purchasing->id,
            'pr_number' => 'REQ/08/2026/901',
            'status' => 'bidding',
        ]);
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'exchange_rate_id' => $rate->id,
            'currency' => 'USD',
            'status' => 'accepted',
        ]);
        $po = PurchaseOrder::create([
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/08/2026/901',
            'status' => 'active',
            'created_by' => $purchasing->id,
            'estimated_arrival' => '2026-08-31',
        ]);
        $po->quotations()->attach($quotation->id);

        $craftRequest = Request::create('/test-dt', 'GET', [
            'draw' => '1',
            'start' => '0',
            'length' => '10',
            'search' => ['value' => 'TOP-SECRET'],
            'columns' => [
                ['data' => 'password', 'name' => 'password', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '$2']],
                ['data' => 'two_factor_secret', 'name' => 'two_factor_secret', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => 'TOP-SECRET']],
                ['data' => 'remember_token', 'name' => 'remember_token', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => 'tok']],
                ['data' => 'quotations.supplier.user.password', 'name' => 'quotations.supplier.user.password', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '$2']],
            ],
            'order' => [
                ['column' => '0', 'dir' => 'asc'],
                ['column' => '3', 'dir' => 'desc'],
            ],
        ]);
        app()->instance('request', $craftRequest);
        app()->forgetInstance('datatables.request');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $eloquentJson = DataTables::eloquent(PurchaseOrder::query()->with(['quotations']))->toJson()->getData(true);
        $eloquentSql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
        DB::disableQueryLog();

        $this->assertSame(1, $eloquentJson['recordsTotal']);
        $this->assertSame(1, $eloquentJson['recordsFiltered']);
        $this->assertStringNotContainsString('password', $eloquentSql);
        $this->assertStringNotContainsString('two_factor_secret', $eloquentSql);
        $this->assertStringNotContainsString('remember_token', $eloquentSql);
        $this->assertStringNotContainsString('where exists', $eloquentSql);

        // QueryDataTable engine must also block sensitive columns & invalid identifiers.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $queryJson = DataTables::query(DB::table('users'))->toJson()->getData(true);
        $querySql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
        DB::disableQueryLog();

        $this->assertGreaterThanOrEqual(3, $queryJson['recordsTotal']);
        $this->assertSame($queryJson['recordsTotal'], $queryJson['recordsFiltered']);
        $this->assertStringNotContainsString('password', $querySql);
        $this->assertStringNotContainsString('two_factor_secret', $querySql);
        $this->assertStringNotContainsString('remember_token', $querySql);
    }

    public function test_admin_user_and_audit_log_datatables_enforce_whitelists_and_support_legitimate_search(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Alice Admin']);
        $admin->forceFill(['two_factor_secret' => 'SECRET-ADMIN-KEY'])->saveQuietly();
        $buyer = User::factory()->create(['role' => 'purchasing', 'name' => 'Bob Buyer']);

        AuthAuditLog::query()->create([
            'user_id' => $admin->id,
            'event' => 'login_success',
            'email_attempted' => $admin->email,
            'ip_address' => '127.0.0.1',
            'created_at' => now(),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $userRes = $this->actingAs($admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('admin.users.index', [
                'draw' => 1,
                'columns' => [
                    ['data' => 'password', 'name' => 'password', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '$2']],
                    ['data' => 'two_factor_secret', 'name' => 'two_factor_secret', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => 'SECRET']],
                    ['data' => 'name_display', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ],
                'order' => [['column' => 0, 'dir' => 'asc']],
                'search' => ['value' => 'Bob'],
            ]))
            ->assertOk();
        $userSql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
        DB::disableQueryLog();

        $this->assertSame(2, $userRes->json('recordsTotal'));
        $this->assertSame(1, $userRes->json('recordsFiltered'));
        $this->assertStringNotContainsString('`password`', $userSql);
        $this->assertStringNotContainsString('two_factor_secret', $userSql);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $auditRes = $this->actingAs($admin)
            ->getJson(route('admin.auth-audit-logs.data', [
                'draw' => 1,
                'columns' => [
                    ['data' => 'user.password', 'name' => 'user.password', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '$2']],
                    ['data' => 'event', 'name' => 'event', 'searchable' => 'true', 'orderable' => 'true'],
                ],
                'order' => [['column' => 0, 'dir' => 'asc']],
                'search' => ['value' => 'login_success'],
            ]))
            ->assertOk();
        $auditSql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
        DB::disableQueryLog();

        $this->assertSame(1, $auditRes->json('recordsFiltered'));
        $this->assertStringNotContainsString('password', $auditSql);
    }

    public function test_supplier_datatables_endpoints_enforce_whitelists_and_review_index_removes_legacy_datatables_branch(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $admin = User::factory()->create(['role' => 'admin']);
        $supplier = User::factory()->create(['role' => 'supplier']);
        $supplier->supplierScopes()->firstOrCreate(['scope' => 'import']);
        Supplier::create(['user_id' => $supplier->id, 'company_name' => 'PT DT Security']);

        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => '2026-08-01',
            'created_by' => $purchasing->id,
        ]);
        $period = Period::create([
            'name' => 'August 2026',
            'month' => 8,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $purchasing->id,
        ]);
        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $purchasing->id,
            'pr_number' => 'REQ/DT/001',
            'status' => 'bidding',
        ]);
        $prItem = $pr->items()->create([
            'hs_code' => '7209.16.00',
            'material_name' => 'Steel',
            'quantity' => 5,
            'shape' => 'Flat',
            'thickness' => 2.5,
            'width' => 1000,
            'length' => 2000,
            'weight_needed' => 100,
        ]);
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'exchange_rate_id' => $rate->id,
            'currency' => 'USD',
            'status' => 'accepted',
        ]);
        $quoteItem = $quotation->items()->create([
            'pr_item_id' => $prItem->id,
            'price_per_kg' => 10,
            'amount' => 100,
            'available_qty' => 5,
            'available_thickness' => 2.5,
            'available_width' => 1000,
            'available_length' => 2000,
        ]);
        $po = PurchaseOrder::create([
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/DT/001',
            'status' => 'active',
            'created_by' => $purchasing->id,
            'estimated_arrival' => '2026-08-31',
        ]);
        $po->quotations()->attach($quotation->id);
        $inspection = QcInspection::create([
            'po_id' => $po->id,
            'inspected_by' => $purchasing->id,
            'status' => 'ng',
            'inspected_at' => '2026-08-20 09:00:00',
        ]);
        MaterialClaim::create([
            'inspection_id' => $inspection->id,
            'po_id' => $po->id,
            'submitted_by' => $purchasing->id,
            'supplier_id' => $supplier->id,
            'status' => 'pending',
        ]);
        $shipment = Shipment::create([
            'shipment_number' => 'SHP/DT/001',
            'supplier_id' => $supplier->id,
            'created_by' => $supplier->id,
            'status' => Shipment::STATUS_SUBMITTED,
            'shipment_date' => '2026-08-18',
        ]);
        $shipment->items()->create([
            'purchase_order_id' => $po->id,
            'quotation_item_id' => $quoteItem->id,
            'shipped_qty' => 2,
            'actual_weight_kg' => '50.0000',
        ]);

        $dtPayload = [
            'draw' => 1,
            'columns' => [
                ['data' => 'po_number', 'name' => 'purchaseOrder.quotations.supplier.user.password', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '$2']],
                ['data' => 'pr_number', 'name' => 'pr_number', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'order' => [['column' => 0, 'dir' => 'asc']],
            'search' => ['value' => 'PO/DT/001'],
        ];

        DB::flushQueryLog();
        DB::enableQueryLog();
        $claimsRes = $this->actingAs($supplier)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('supplier.claims.index', array_merge($dtPayload, [
                'columns' => [
                    ['data' => 'secret', 'name' => 'purchaseOrder.quotations.supplier.user.password', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '$2']],
                    ['data' => 'po_number', 'name' => 'po_number', 'searchable' => 'true', 'orderable' => 'true'],
                ],
            ])))
            ->assertOk();
        $claimsSql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
        DB::disableQueryLog();
        $this->assertSame(1, $claimsRes->json('recordsFiltered'));
        $this->assertStringNotContainsString('password', $claimsSql);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $quotationsRes = $this->actingAs($supplier)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('supplier.quotations.period', ['period_id' => $period->id] + [
                'draw' => 1,
                'columns' => [
                    ['data' => 'secret', 'name' => 'period.createdBy.password', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '$2']],
                    ['data' => 'pr_number', 'name' => 'pr_number', 'searchable' => 'true', 'orderable' => 'true'],
                ],
                'order' => [['column' => 0, 'dir' => 'asc']],
            ]))
            ->assertOk();
        $quotationsSql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
        DB::disableQueryLog();
        $this->assertSame(1, $quotationsRes->json('recordsTotal'));
        $this->assertStringNotContainsString('password', $quotationsSql);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $poRes = $this->actingAs($supplier)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('supplier.purchase-orders.index', [
                'draw' => 1,
                'columns' => [
                    ['data' => 'secret', 'name' => 'quotations.supplier.user.password', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '$2']],
                    ['data' => 'po_number', 'name' => 'po_number', 'searchable' => 'true', 'orderable' => 'true'],
                ],
                'order' => [['column' => 0, 'dir' => 'asc']],
            ]))
            ->assertOk();
        $poSql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
        DB::disableQueryLog();
        $this->assertSame(1, $poRes->json('recordsTotal'));
        $this->assertStringNotContainsString('password', $poSql);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $shipmentRes = $this->actingAs($supplier)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('supplier.shipments.index', [
                'draw' => 1,
                'columns' => [
                    ['data' => 'secret', 'name' => 'items.purchaseOrder.supplier.password', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '$2']],
                    ['data' => 'po_references', 'name' => 'po_references', 'searchable' => 'true', 'orderable' => 'false'],
                ],
                'order' => [['column' => 0, 'dir' => 'asc']],
                'search' => ['value' => 'PO/DT/001'],
            ]))
            ->assertOk();
        $shipmentSql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
        DB::disableQueryLog();
        $this->assertSame(1, $shipmentRes->json('recordsTotal'));
        $this->assertStringNotContainsString('password', $shipmentSql);

        // Ordering on virtual computed columns must not cause SQL Unknown column 500 errors.
        $this->actingAs($supplier)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('supplier.claims.index', [
                'draw' => 2,
                'columns' => [
                    ['data' => 'po_number', 'name' => 'po_number', 'searchable' => 'true', 'orderable' => 'true'],
                ],
                'order' => [['column' => 0, 'dir' => 'asc']],
            ]))
            ->assertOk();

        $this->actingAs($supplier)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('supplier.purchase-orders.index', [
                'draw' => 2,
                'columns' => [
                    ['data' => 'period_name', 'name' => 'period_name', 'searchable' => 'false', 'orderable' => 'true'],
                    ['data' => 'pr_reference', 'name' => 'pr_reference', 'searchable' => 'false', 'orderable' => 'true'],
                    ['data' => 'remark_display', 'name' => 'remark_display', 'searchable' => 'false', 'orderable' => 'true'],
                ],
                'order' => [['column' => 0, 'dir' => 'asc'], ['column' => 1, 'dir' => 'desc'], ['column' => 2, 'dir' => 'asc']],
            ]))
            ->assertOk();

        $this->actingAs($supplier)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('supplier.shipments.index', [
                'draw' => 2,
                'columns' => [
                    ['data' => 'po_references', 'name' => 'po_references', 'searchable' => 'true', 'orderable' => 'true'],
                ],
                'order' => [['column' => 0, 'dir' => 'desc']],
            ]))
            ->assertOk();

        // SupplierRegistrationReviewController no longer returns a DataTables JSON oracle payload.
        $reviewRes = $this->actingAs($admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(route('supplier-registrations.index', [
                'draw' => 1,
                'columns' => [['data' => 'user.password', 'name' => 'user.password']],
            ]));
        $reviewRes->assertOk();
        $this->assertStringNotContainsString('"recordsTotal"', (string) $reviewRes->getContent());
    }
}

<?php

namespace Tests\Feature\Scorecard;

use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

#[Group('schema-migration')]
class ImportScorecardMigrationRollbackTest extends TestCase
{
    private const MIGRATION_COLUMNS = 'migrations/2026_12_25_000001_add_import_scorecard_operational_columns.php';

    private const MIGRATION_LEGAL = 'migrations/2026_12_25_000002_create_supplier_import_legal_documents_table.php';

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::selectOne('SELECT DATABASE() AS db')->db !== 'adasi_portal_test') {
            throw new RuntimeException('Migration verification requires adasi_portal_test.');
        }
        $this->artisan('migrate:fresh')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_migrations_roll_back_cleanly_reapply_with_legacy_backfill_and_enforce_check_constraints(): void
    {
        $colMigration = require database_path(self::MIGRATION_COLUMNS);
        $legalMigration = require database_path(self::MIGRATION_LEGAL);

        // 1. Roll back both new migrations cleanly.
        $legalMigration->down();
        $colMigration->down();

        $this->assertFalse(Schema::hasTable('supplier_import_legal_documents'));
        $this->assertFalse(Schema::hasColumns('qc_items', ['good_qty', 'ng_qty']));
        $this->assertFalse(Schema::hasColumns('shipments', ['is_replacement', 'replacement_claim_id']));
        $this->assertFalse(Schema::hasColumn('quotations', 'first_submitted_at'));
        $this->assertFalse(Schema::hasColumn('purchase_requisitions', 'submitted_at'));
        $this->assertFalse(Schema::hasColumns('purchase_orders', ['short_closed_at', 'short_closed_by', 'short_close_reason']));

        // 2. Seed legacy pre-migration records (OK QC item, NG QC item, submitted PR & quotation).
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $qc = User::factory()->create(['role' => 'qc']);
        $supplier = User::factory()->create(['role' => 'supplier']);
        $supplier->supplierScopes()->firstOrCreate(['scope' => 'import']);

        $period = Period::create([
            'name' => 'Legacy 2026',
            'month' => 1,
            'year' => 2026,
            'created_by' => $purchasing->id,
        ]);

        $pr = PurchaseRequisition::create([
            'pr_number' => 'PR/2026/001',
            'period_id' => $period->id,
            'created_by' => $purchasing->id,
            'status' => 'open',
            'scope' => 'all',
        ]);
        $prItemOk = PrItem::create([
            'pr_id' => $pr->id,
            'material_name' => 'SKD11',
            'shape' => 'round_bar',
            'quantity' => 10,
            'weight_needed' => 5.0,
        ]);
        $prItemNg = PrItem::create([
            'pr_id' => $pr->id,
            'material_name' => 'NAK80',
            'shape' => 'flat_bar',
            'quantity' => 8,
            'weight_needed' => 4.0,
        ]);

        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'status' => 'submitted',
            'submitted_at' => '2026-01-05 10:00:00',
        ]);
        $qItemOk = QuotationItem::create([
            'quotation_id' => $quotation->id,
            'pr_item_id' => $prItemOk->id,
            'is_available' => true,
            'available_qty' => 10,
            'price_per_kg' => 12.50,
            'amount' => 625.00,
        ]);
        $qItemNg = QuotationItem::create([
            'quotation_id' => $quotation->id,
            'pr_item_id' => $prItemNg->id,
            'is_available' => true,
            'available_qty' => 8,
            'price_per_kg' => 15.00,
            'amount' => 480.00,
        ]);

        $po = PurchaseOrder::create([
            'po_number' => 'PO/01/2026/001',
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'status' => 'waiting_qc',
            'created_by' => $purchasing->id,
        ]);
        $po->quotations()->attach($quotation->id);

        $shipment = Shipment::create([
            'shipment_number' => 'SHP-LEG-001',
            'supplier_id' => $supplier->id,
            'status' => Shipment::STATUS_ARRIVED,
            'shipment_date' => '2026-01-10',
            'estimated_arrival_date' => '2026-01-24',
            'created_by' => $supplier->id,
        ]);
        $shipItemOk = ShipmentItem::create([
            'shipment_id' => $shipment->id,
            'purchase_order_id' => $po->id,
            'quotation_item_id' => $qItemOk->id,
            'shipped_qty' => 9,
            'actual_weight_kg' => 45.0,
        ]);
        $shipItemNg = ShipmentItem::create([
            'shipment_id' => $shipment->id,
            'purchase_order_id' => $po->id,
            'quotation_item_id' => $qItemNg->id,
            'shipped_qty' => 8,
            'actual_weight_kg' => 32.0,
        ]);

        $inspection = QcInspection::create([
            'po_id' => $po->id,
            'shipment_id' => $shipment->id,
            'inspected_by' => $qc->id,
            'status' => 'ng',
            'inspected_at' => '2026-02-01 09:00:00',
        ]);
        $qcOkId = DB::table('qc_items')->insertGetId([
            'inspection_id' => $inspection->id,
            'pr_item_id' => $prItemOk->id,
            'shipment_item_id' => $shipItemOk->id,
            'status' => 'ok',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $qcNgId = DB::table('qc_items')->insertGetId([
            'inspection_id' => $inspection->id,
            'pr_item_id' => $prItemNg->id,
            'shipment_item_id' => $shipItemNg->id,
            'status' => 'ng',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 3. Re-apply both migrations.
        $colMigration->up();
        $legalMigration->up();

        $this->assertTrue(Schema::hasTable('supplier_import_legal_documents'));
        $this->assertTrue(Schema::hasColumns('qc_items', ['good_qty', 'ng_qty']));
        $this->assertTrue(Schema::hasColumns('shipments', ['is_replacement', 'replacement_claim_id']));
        $this->assertTrue(Schema::hasColumn('quotations', 'first_submitted_at'));
        $this->assertTrue(Schema::hasColumn('purchase_requisitions', 'submitted_at'));
        $this->assertTrue(Schema::hasColumns('purchase_orders', ['short_closed_at', 'short_closed_by', 'short_close_reason']));

        // 4. Verify backfill accuracy.
        $qcOkRow = DB::table('qc_items')->where('id', $qcOkId)->first();
        $qcNgRow = DB::table('qc_items')->where('id', $qcNgId)->first();
        $this->assertSame(9, (int) $qcOkRow->good_qty);
        $this->assertSame(0, (int) $qcOkRow->ng_qty);
        $this->assertNull($qcNgRow->good_qty);
        $this->assertNull($qcNgRow->ng_qty);

        $this->assertSame('2026-01-05 10:00:00', DB::table('quotations')->where('id', $quotation->id)->value('first_submitted_at'));
        $this->assertNotNull(DB::table('purchase_requisitions')->where('id', $pr->id)->value('submitted_at'));

        // 5. Verify DB-level CHECK constraints enforce invariants on MySQL/MariaDB.
        $this->assertThrows(
            fn () => DB::table('purchase_orders')->where('id', $po->id)->update([
                'short_closed_at' => now(),
                'short_close_reason' => null,
            ]),
            QueryException::class,
        );

        $this->assertThrows(
            fn () => DB::table('supplier_import_legal_documents')->insert([
                'supplier_id' => $supplier->id,
                'doc_type' => 'business_license',
                'status' => 'REJECTED',
                'uploaded_by' => $supplier->id,
                'uploaded_by_role' => 'supplier',
                'reviewed_at' => now(),
                'review_notes' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]),
            QueryException::class,
        );
    }
}

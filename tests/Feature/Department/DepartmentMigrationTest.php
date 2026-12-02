<?php

namespace Tests\Feature\Department;

use App\Models\MasterDataAuditLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

#[Group('schema-migration')]
class DepartmentMigrationTest extends TestCase
{
    private const MIGRATION_DEPARTMENTS = 'migrations/2026_12_03_000001_create_departments_and_link_employees.php';

    private const MIGRATION_SNAPSHOTS = 'migrations/2026_12_03_000002_add_department_snapshots.php';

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

    public function test_migrations_backfill_legacy_data_enforce_fks_and_guard_rollbacks(): void
    {
        $this->assertContains(DB::getDriverName(), ['mysql', 'mariadb']);
        $this->assertTrue(Schema::hasColumns('departments', [
            'id', 'name', 'head_employee_id', 'is_active', 'created_by', 'updated_by', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumn('employees', 'department_id'));
        $this->assertTrue(Schema::hasColumn('ga_claims', 'department_id'));
        $this->assertTrue(Schema::hasColumn('payment_vouchers', 'payee_department_id'));

        $snapshotsMigration = require database_path(self::MIGRATION_SNAPSHOTS);
        $departmentsMigration = require database_path(self::MIGRATION_DEPARTMENTS);

        // Roll both migrations back on an empty database first to simulate pre-migration legacy data.
        $snapshotsMigration->down();
        $departmentsMigration->down();

        $this->assertFalse(Schema::hasTable('departments'));
        $this->assertFalse(Schema::hasColumn('employees', 'department_id'));
        $this->assertFalse(Schema::hasColumn('ga_claims', 'department_id'));
        $this->assertFalse(Schema::hasColumn('payment_vouchers', 'payee_department_id'));

        $actor = User::factory()->create(['role' => 'ga', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $now = now();

        // Seed legacy employees with variant casing and extra whitespace.
        $emp1Id = DB::table('employees')->insertGetId([
            'name' => 'Budi Satu',
            'department' => 'Production',
            'bank_name' => 'BCA',
            'account_number' => '1111111111',
            'account_holder_name' => 'Budi Satu',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $emp2Id = DB::table('employees')->insertGetId([
            'name' => 'Budi Dua',
            'department' => 'Production',
            'bank_name' => 'BCA',
            'account_number' => '2222222222',
            'account_holder_name' => 'Budi Dua',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $emp3Id = DB::table('employees')->insertGetId([
            'name' => 'Budi Tiga',
            'department' => '  production  ',
            'bank_name' => 'BCA',
            'account_number' => '3333333333',
            'account_holder_name' => 'Budi Tiga',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $emp4Id = DB::table('employees')->insertGetId([
            'name' => 'Budi Empat',
            'department' => 'LOGISTIC  &   WAREHOUSE',
            'bank_name' => 'BCA',
            'account_number' => '4444444444',
            'account_holder_name' => 'Budi Empat',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Seed a legacy GA claim and legacy Payment Vouchers before running up().
        $claimId = DB::table('ga_claims')->insertGetId([
            'claim_number' => 'CLM-MIG-001',
            'employee_id' => $emp3Id,
            'claim_type' => 'Reimburse/Claim',
            'claim_date' => '2026-12-01',
            'amount' => '150000.00',
            'description' => 'Legacy claim',
            'status' => 'SUBMITTED',
            'revision_number' => 1,
            'submitted_by' => $actor->id,
            'submitted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Voucher matched by snapshot text (different case/spacing).
        $voucherByTextId = DB::table('payment_vouchers')->insertGetId([
            'voucher_number' => 'PV-MIG-001',
            'voucher_date' => '2026-12-01',
            'source_department' => 'GA',
            'status' => 'FINAL',
            'payment_method' => 'BANK',
            'payee_type' => 'EMPLOYEE',
            'payee_employee_id' => $emp4Id,
            'payee_name_snapshot' => 'Budi Empat',
            'payee_department_snapshot' => '  PRODUCTION ',
            'dpp_amount' => '100000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '100000.00',
            'terbilang_snapshot' => 'Seratus Ribu Rupiah',
            'description' => 'Matched by text snapshot',
            'created_by' => $actor->id,
            'issued_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Voucher with null snapshot text -> fallback to employee's department_id.
        $voucherByFallbackId = DB::table('payment_vouchers')->insertGetId([
            'voucher_number' => 'PV-MIG-002',
            'voucher_date' => '2026-12-01',
            'source_department' => 'GA',
            'status' => 'FINAL',
            'payment_method' => 'BANK',
            'payee_type' => 'EMPLOYEE',
            'payee_employee_id' => $emp4Id,
            'payee_name_snapshot' => 'Budi Empat',
            'payee_department_snapshot' => null,
            'dpp_amount' => '50000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '50000.00',
            'terbilang_snapshot' => 'Lima Puluh Ribu Rupiah',
            'description' => 'Matched by employee fallback',
            'created_by' => $actor->id,
            'issued_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Supplier voucher -> payee_department_id stays null.
        $voucherSupplierId = DB::table('payment_vouchers')->insertGetId([
            'voucher_number' => 'PV-MIG-003',
            'voucher_date' => '2026-12-01',
            'source_department' => 'PURCHASING',
            'status' => 'FINAL',
            'payment_method' => 'BANK',
            'payee_type' => 'SUPPLIER',
            'payee_name_snapshot' => 'PT Supplier',
            'payee_department_snapshot' => null,
            'dpp_amount' => '200000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '200000.00',
            'terbilang_snapshot' => 'Dua Ratus Ribu Rupiah',
            'description' => 'Supplier voucher',
            'created_by' => $actor->id,
            'issued_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Run both up() migrations.
        $departmentsMigration->up();
        $snapshotsMigration->up();

        // Verify normalized department creation and canonical names.
        $departments = DB::table('departments')->orderBy('name')->get();
        $this->assertCount(2, $departments);

        $productionDept = $departments->firstWhere('name', 'Production');
        $logisticDept = $departments->firstWhere('name', 'LOGISTIC & WAREHOUSE');
        $this->assertNotNull($productionDept);
        $this->assertNotNull($logisticDept);

        // Verify employees linked and mirror normalized.
        $emp3 = DB::table('employees')->where('id', $emp3Id)->first();
        $this->assertSame((int) $productionDept->id, (int) $emp3->department_id);
        $this->assertSame('Production', $emp3->department);

        $emp4 = DB::table('employees')->where('id', $emp4Id)->first();
        $this->assertSame((int) $logisticDept->id, (int) $emp4->department_id);
        $this->assertSame('LOGISTIC & WAREHOUSE', $emp4->department);

        // Verify snapshot backfills.
        $this->assertSame(
            (int) $productionDept->id,
            (int) DB::table('ga_claims')->where('id', $claimId)->value('department_id')
        );
        $this->assertSame(
            (int) $productionDept->id,
            (int) DB::table('payment_vouchers')->where('id', $voucherByTextId)->value('payee_department_id')
        );
        $this->assertSame(
            (int) $logisticDept->id,
            (int) DB::table('payment_vouchers')->where('id', $voucherByFallbackId)->value('payee_department_id')
        );
        $this->assertNull(
            DB::table('payment_vouchers')->where('id', $voucherSupplierId)->value('payee_department_id')
        );

        // Verify FK restrictOnDelete prevents hard-deleting a referenced department.
        try {
            DB::table('departments')->where('id', $productionDept->id)->delete();
            $this->fail('Referenced department must not be hard-deleted.');
        } catch (QueryException) {
            $this->assertSame(2, DB::table('departments')->count());
        }

        // Verify rollback guard 1: snapshots migration refuses when ga_claims.department_id diverges from employees.department_id.
        DB::table('employees')->where('id', $emp3Id)->update([
            'department_id' => $logisticDept->id,
            'department' => $logisticDept->name,
        ]);

        try {
            $snapshotsMigration->down();
            $this->fail('Snapshots rollback must refuse when ga_claims.department_id diverges from employees.department_id.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('department_id', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('ga_claims', 'department_id'));

        // Align employee back, then verify voucher-only divergence guard (when text snapshot is null).
        DB::table('employees')->where('id', $emp3Id)->update([
            'department_id' => $productionDept->id,
            'department' => $productionDept->name,
        ]);
        DB::table('payment_vouchers')->where('id', $voucherByFallbackId)->update([
            'payee_department_id' => $productionDept->id,
        ]);

        try {
            $snapshotsMigration->down();
            $this->fail('Snapshots rollback must refuse when payment_vouchers.payee_department_id without text snapshot diverges from employees.department_id.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('payee_department_id', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('payment_vouchers', 'payee_department_id'));

        // Align fallback voucher back so snapshots migration can roll back cleanly.
        DB::table('payment_vouchers')->where('id', $voucherByFallbackId)->update([
            'payee_department_id' => $logisticDept->id,
        ]);
        $snapshotsMigration->down();
        $this->assertFalse(Schema::hasColumn('ga_claims', 'department_id'));
        $this->assertFalse(Schema::hasColumn('payment_vouchers', 'payee_department_id'));

        // Verify rollback guard 2: departments migration refuses when head_employee_id is set.
        DB::table('departments')->where('id', $productionDept->id)->update([
            'head_employee_id' => $emp1Id,
        ]);

        try {
            $departmentsMigration->down();
            $this->fail('Departments rollback must refuse while head_employee_id is set.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('head_employee_id', $exception->getMessage());
        }

        // Clear head, add audit row -> verify rollback guard 3.
        DB::table('departments')->where('id', $productionDept->id)->update([
            'head_employee_id' => null,
        ]);
        DB::table('master_data_audit_logs')->insert([
            'entity_type' => MasterDataAuditLog::ENTITY_DEPARTMENT,
            'entity_id' => $productionDept->id,
            'action' => MasterDataAuditLog::CREATED,
            'before' => null,
            'after' => json_encode(['name' => 'Production']),
            'actor_id' => $actor->id,
            'actor_role' => $actor->role,
            'created_at' => $now,
        ]);

        try {
            $departmentsMigration->down();
            $this->fail('Departments rollback must refuse while department audit rows exist.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('audit', $exception->getMessage());
        }

        // Remove audit row, verify clean rollback and re-apply to leave schema intact.
        DB::table('master_data_audit_logs')->where('entity_type', MasterDataAuditLog::ENTITY_DEPARTMENT)->delete();
        $departmentsMigration->down();
        $this->assertFalse(Schema::hasTable('departments'));
        $this->assertFalse(Schema::hasColumn('employees', 'department_id'));

        $departmentsMigration->up();
        $snapshotsMigration->up();
        $this->assertTrue(Schema::hasTable('departments'));
        $this->assertTrue(Schema::hasColumn('ga_claims', 'department_id'));
        $this->assertTrue(Schema::hasColumn('payment_vouchers', 'payee_department_id'));
    }
}

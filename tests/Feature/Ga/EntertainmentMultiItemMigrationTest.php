<?php

namespace Tests\Feature\Ga;

use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

#[Group('schema-migration')]
class EntertainmentMultiItemMigrationTest extends TestCase
{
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

    public function test_migration_backfills_existing_rows_enables_multi_item_and_guards_lossy_rollback(): void
    {
        $this->assertContains(DB::getDriverName(), ['mysql', 'mariadb']);

        $migrationPath = database_path('migrations/2026_12_05_000003_revise_entertainment_items_and_add_company_branch.php');
        $this->assertFileExists($migrationPath);
        $migration = require $migrationPath;

        // Roll back to the pre-migration schema on the empty test database.
        $migration->down();

        $this->assertFalse(Schema::hasColumn('ga_claims', 'company_branch'));
        $this->assertFalse(Schema::hasColumn('payment_vouchers', 'company_branch'));
        $this->assertFalse(Schema::hasColumn('ga_entertainment_details', 'amount'));
        $this->assertFalse(Schema::hasColumn('ga_entertainment_details', 'total_person'));
        $this->assertFalse(Schema::hasColumn('ga_entertainment_details', 'sort_order'));

        $submitter = User::factory()->create(['role' => 'employee']);
        $employee = Employee::create([
            'user_id' => $submitter->id,
            'name' => 'Rina Migration',
            'department' => 'Sales',
            'bank_name' => 'BANK BCA',
            'account_number' => '5270884411',
            'account_holder_name' => 'Rina Migration',
            'is_active' => true,
        ]);

        // Seed legacy 1:1 Entertainment Sales row.
        $entClaimId = DB::table('ga_claims')->insertGetId([
            'claim_number' => 'CLM-MIG-ENT-1',
            'employee_id' => $employee->id,
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'claim_date' => '2026-08-03',
            'amount' => '450000.00',
            'description' => 'Jamuan customer lama',
            'status' => GaClaim::STATUS_READY_TO_PAY,
            'submitted_by' => $submitter->id,
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $entDetailId = DB::table('ga_entertainment_details')->insertGetId([
            'ga_claim_id' => $entClaimId,
            'given_on' => '2026-08-03',
            'entertainment_type' => 'meal',
            'venue_name' => 'Restoran Lama',
            'venue_address' => 'Semarang',
            'business_purpose' => 'Negosiasi kontrak',
            'recorded_by' => $submitter->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('ga_entertainment_relations')->insert([
            [
                'ga_entertainment_detail_id' => $entDetailId,
                'sort_order' => 0,
                'relation_name' => 'Doddy',
                'position' => 'Purchasing',
                'company_name' => 'PT Nerangi Sarana Karya',
                'business_type' => 'Workshop',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'ga_entertainment_detail_id' => $entDetailId,
                'sort_order' => 1,
                'relation_name' => 'Iddo',
                'position' => 'Engineering',
                'company_name' => 'PT Nerangi Sarana Karya',
                'business_type' => 'Workshop',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Seed legacy 1:1 Advance Entertainment row with settlement realization.
        $advClaimId = DB::table('ga_claims')->insertGetId([
            'claim_number' => 'CLM-MIG-ADV-1',
            'employee_id' => $employee->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_ENTERTAINMENT,
            'claim_date' => '2026-08-01',
            'amount' => '1000000.00',
            'description' => 'Advance customer Semarang',
            'status' => GaClaim::STATUS_PAID,
            'submitted_by' => $submitter->id,
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('ga_advance_settlements')->insert([
            'advance_claim_id' => $advClaimId,
            'advance_amount' => '1000000.00',
            'realization_amount' => '875000.00',
            'difference_amount' => '125000.00',
            'refund_transfer_date' => '2026-08-06',
            'outcome' => 'REFUND',
            'status' => 'SUBMITTED',
            'revision_number' => 1,
            'submitted_by' => $submitter->id,
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $advDetailId = DB::table('ga_entertainment_details')->insertGetId([
            'ga_claim_id' => $advClaimId,
            'given_on' => '2026-08-04',
            'entertainment_type' => 'meal',
            'venue_name' => 'Soto Ayam Dargo',
            'venue_address' => 'Semarang',
            'business_purpose' => 'Pertanggungjawaban advance',
            'recorded_by' => $submitter->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('ga_entertainment_relations')->insert([
            [
                'ga_entertainment_detail_id' => $advDetailId,
                'sort_order' => 0,
                'relation_name' => 'Denis',
                'position' => 'Purchasing',
                'company_name' => 'PT Geomed',
                'business_type' => 'Medical',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'ga_entertainment_detail_id' => $advDetailId,
                'sort_order' => 1,
                'relation_name' => 'Hari',
                'position' => 'Warehouse',
                'company_name' => 'PT Geomed',
                'business_type' => 'Medical',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'ga_entertainment_detail_id' => $advDetailId,
                'sort_order' => 2,
                'relation_name' => 'Sayid',
                'position' => 'Engineering',
                'company_name' => 'PT Geomed',
                'business_type' => 'Medical',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Run up() twice to confirm idempotency and backfill correctness.
        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('ga_claims', ['id' => $entClaimId, 'company_branch' => 'deltamas']);
        $this->assertDatabaseHas('ga_claims', ['id' => $advClaimId, 'company_branch' => 'deltamas']);
        $this->assertDatabaseHas('ga_entertainment_details', [
            'id' => $entDetailId,
            'sort_order' => 0,
            'amount' => '450000.00',
            'total_person' => 2,
        ]);
        $this->assertDatabaseHas('ga_entertainment_details', [
            'id' => $advDetailId,
            'sort_order' => 0,
            'amount' => '875000.00',
            'total_person' => 3,
        ]);

        // Inserting a second event for the same claim must now succeed (1:N).
        $secondDetailId = DB::table('ga_entertainment_details')->insertGetId([
            'ga_claim_id' => $entClaimId,
            'sort_order' => 1,
            'given_on' => '2026-08-05',
            'entertainment_type' => 'dinner',
            'venue_name' => 'Kopi Nako',
            'venue_address' => 'Semarang',
            'amount' => '350900.00',
            'total_person' => 4,
            'business_purpose' => null,
            'recorded_by' => $submitter->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertGreaterThan(0, $secondDetailId);

        // CHECK constraints enforce valid branch keys, positive amount, and total_person >= 1.
        $this->expectDatabaseConstraintFailure(function () use ($entClaimId): void {
            DB::table('ga_claims')->where('id', $entClaimId)->update(['company_branch' => 'bandung']);
        });
        $this->expectDatabaseConstraintFailure(function () use ($entClaimId, $submitter): void {
            DB::table('ga_entertainment_details')->insert([
                'ga_claim_id' => $entClaimId,
                'sort_order' => 2,
                'given_on' => '2026-08-06',
                'entertainment_type' => 'dinner',
                'venue_name' => 'Bad Amount',
                'venue_address' => 'Semarang',
                'amount' => '0.00',
                'total_person' => 2,
                'recorded_by' => $submitter->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
        $this->expectDatabaseConstraintFailure(function () use ($entClaimId, $submitter): void {
            DB::table('ga_entertainment_details')->insert([
                'ga_claim_id' => $entClaimId,
                'sort_order' => 3,
                'given_on' => '2026-08-06',
                'entertainment_type' => 'dinner',
                'venue_name' => 'Bad Persons',
                'venue_address' => 'Semarang',
                'amount' => '100000.00',
                'total_person' => 0,
                'recorded_by' => $submitter->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
        $this->expectDatabaseConstraintFailure(function () use ($submitter): void {
            DB::table('payment_vouchers')->insert([
                'voucher_number' => 'VC/2608/9999',
                'voucher_date' => '2026-08-06',
                'source_department' => PaymentVoucher::DEPT_FINANCE,
                'company_branch' => 'surabaya',
                'status' => PaymentVoucher::STATUS_FINAL,
                'payment_method' => PaymentVoucher::METHOD_BANK,
                'payee_type' => PaymentVoucher::PAYEE_MANUAL,
                'payee_name_snapshot' => 'Invalid Branch Co',
                'bank_name_snapshot' => 'BCA',
                'bank_account_snapshot' => '123456',
                'bank_account_holder_snapshot' => 'Invalid Branch Co',
                'description' => 'Constraint check',
                'dpp_amount' => '100000.00',
                'ppn_amount' => '0.00',
                'pph_amount' => '0.00',
                'bank_fee' => '0.00',
                'net_amount' => '100000.00',
                'terbilang_snapshot' => 'Seratus Ribu Rupiah',
                'created_by' => $submitter->id,
                'issued_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        // down() must refuse rollback while multi-event rows exist.
        try {
            $migration->down();
            $this->fail('Rollback must refuse to collapse claims with multiple entertainment events.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('multiple', strtolower($e->getMessage()));
        }

        // Remove second event, then verify non-default company_branch also blocks lossy rollback.
        DB::table('ga_entertainment_details')->where('id', $secondDetailId)->delete();
        DB::table('ga_claims')->where('id', $entClaimId)->update(['company_branch' => 'tangerang']);

        try {
            $migration->down();
            $this->fail('Rollback must refuse to discard non-default company_branch values.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('company_branch', $e->getMessage());
        }

        // Clean 1:1 default-branch state rolls back and re-migrates cleanly.
        DB::table('ga_claims')->where('id', $entClaimId)->update(['company_branch' => 'deltamas']);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('ga_entertainment_details', 'amount'));

        $migration->up();
        $this->assertTrue(Schema::hasColumn('ga_entertainment_details', 'amount'));
        $this->assertTrue(Schema::hasColumn('ga_claims', 'company_branch'));
        $this->assertTrue(Schema::hasColumn('payment_vouchers', 'company_branch'));
    }

    private function expectDatabaseConstraintFailure(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected database CHECK constraint failure.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}

<?php

namespace Tests\Feature\Procurement;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

#[Group('schema-migration')]
class SealedBiddingMigrationTest extends TestCase
{
    use ProcurementFixtures;

    private const MIGRATION = 'migrations/2026_12_23_000003_add_sealed_bidding_to_purchase_requisitions.php';

    protected function setUp(): void
    {
        parent::setUp();
        // DDL commits implicitly: keep this test outside RefreshDatabase's transaction.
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

    public function test_old_rows_stay_unsealed_and_a_sealed_requisition_blocks_the_rollback(): void
    {
        $columns = ['is_sealed', 'offers_opened_at', 'offers_opened_by'];
        $migration = require database_path(self::MIGRATION);
        $migration->down();
        foreach ($columns as $column) {
            $this->assertFalse(Schema::hasColumn('purchase_requisitions', $column));
        }

        $this->setUpProcurementActors();
        // A submitted requisition without a deadline, written before the columns exist.
        $old = $this->createRequisition([[]], 'submitted');
        $migration->up();

        $this->assertTrue(Schema::hasColumns('purchase_requisitions', $columns));
        $this->assertFalse((bool) DB::table('purchase_requisitions')->where('id', $old->id)->value('is_sealed'));

        foreach (['draft', 'rejected'] as $status) {
            DB::table('purchase_requisitions')->where('id', $old->id)->update(['status' => $status, 'is_sealed' => true]);
        }
        $this->assertThrows(
            fn () => DB::table('purchase_requisitions')->where('id', $old->id)->update(['status' => 'submitted']),
            QueryException::class,
        );
        $this->assertThrows(fn () => $migration->down(), RuntimeException::class);
        $this->assertTrue(Schema::hasColumn('purchase_requisitions', 'is_sealed'));
    }
}

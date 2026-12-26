<?php

namespace Tests\Feature\Procurement;

use App\Models\PrBiddingEvent;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

#[Group('schema-migration')]
class QuotationDeadlineMigrationTest extends TestCase
{
    use ProcurementFixtures;

    private const MIGRATION = 'migrations/2026_12_23_000002_add_quotation_deadline_to_purchase_requisitions.php';

    private const SEALED_MIGRATION = 'migrations/2026_12_23_000003_add_sealed_bidding_to_purchase_requisitions.php';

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

    public function test_the_schema_is_checked_and_refuses_to_drop_history(): void
    {
        $this->assertTrue(Schema::hasColumn('purchase_requisitions', 'quotation_deadline_at'));
        $this->assertTrue(Schema::hasColumns('pr_bidding_events', ['id', 'pr_id', 'event', 'payload', 'reason', 'actor_id', 'created_at']));

        $migration = require database_path(self::MIGRATION);
        // Sealed bidding sits on top: its CHECK names the deadline column, so it rolls back first.
        $sealedMigration = require database_path(self::SEALED_MIGRATION);
        $sealedMigration->down();
        $migration->down();
        $this->assertFalse(Schema::hasTable('pr_bidding_events'));
        $this->assertFalse(Schema::hasColumn('purchase_requisitions', 'quotation_deadline_at'));
        $migration->up();
        $sealedMigration->up();

        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $this->assertNull($pr->quotation_deadline_at, 'Existing requisitions stay open.');

        $this->assertThrows(
            fn () => DB::table('pr_bidding_events')->insert(['pr_id' => $pr->id, 'event' => 'deadline_shortened']),
            QueryException::class,
        );

        $pr->forceFill(['quotation_deadline_at' => now()->addDay()])->save();
        $this->assertThrows(fn () => $migration->down(), RuntimeException::class);

        DB::table('purchase_requisitions')->update(['quotation_deadline_at' => null]);
        PrBiddingEvent::create(['pr_id' => $pr->id, 'event' => PrBiddingEvent::OFFERS_OPENED, 'payload' => []]);
        $this->assertThrows(fn () => $migration->down(), RuntimeException::class);
        $this->assertTrue(Schema::hasTable('pr_bidding_events'));
    }
}

<?php

namespace Tests\Feature\Qc;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\QcInspectionFixtures;
use Tests\TestCase;

#[Group('schema-migration')]
class QcDefectCodeMigrationTest extends TestCase
{
    use QcInspectionFixtures;

    private const MIGRATION = 'migrations/2026_12_30_000001_add_defect_code_to_qc_items.php';

    protected function setUp(): void
    {
        parent::setUp();
        // DDL commits implicitly: keep this test outside RefreshDatabase's transaction.
        if (DB::selectOne('SELECT DATABASE() AS db')->db !== 'adasi_portal_test') {
            throw new RuntimeException('Migration verification requires adasi_portal_test.');
        }
        $this->artisan('migrate:fresh')->assertSuccessful();
        $this->setUpQcUsers();
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_older_inspections_stay_without_a_type_and_a_recorded_type_blocks_the_rollback(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/490', $this->qcMaterials(2));
        $this->inspectionFor($po, $shipment, $items, [1 => ['status' => 'ng', 'good_qty' => 1, 'ng_qty' => 1]]);
        $before = DB::table('qc_items')->orderBy('id')->get()->map(fn (object $row): array => array_diff_key((array) $row, ['defect_code' => true]))->all();
        $migration = require database_path(self::MIGRATION);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('qc_items', 'defect_code'));
        $this->assertEquals($before, DB::table('qc_items')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all());

        // Run twice: a deployment that stopped halfway can simply be started again.
        $migration->up();
        $migration->up();
        $this->assertSame([null, null], DB::table('qc_items')->orderBy('id')->pluck('defect_code')->all());

        $this->assertThrows(fn () => DB::table('qc_items')->where('status', 'ok')->update(['defect_code' => 'rust']), QueryException::class);
        $this->assertSame(1, DB::table('qc_items')->where('status', 'ng')->update(['defect_code' => 'rust']));

        $this->assertThrows(fn () => $migration->down(), RuntimeException::class);
        $this->assertSame([null, 'rust'], DB::table('qc_items')->orderBy('id')->pluck('defect_code')->all());
    }
}

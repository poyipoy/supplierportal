<?php

namespace Tests\Feature\BusinessCalendar;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

#[Group('schema-migration')]
class BusinessHolidayMigrationTest extends TestCase
{
    private const MIGRATION = 'migrations/2026_12_23_000001_create_business_holidays_table.php';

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

    public function test_migration_loads_2027_and_refuses_to_drop_rows_a_person_touched(): void
    {
        $this->assertContains(DB::getDriverName(), ['mysql', 'mariadb']);
        $this->assertTrue(Schema::hasColumns('business_holidays', [
            'id', 'date', 'name', 'type', 'is_closed', 'created_by', 'updated_by', 'created_at', 'updated_at',
        ]));
        $this->assertSame(18, DB::table('business_holidays')->where('type', 'national')->count());
        $this->assertSame(8, DB::table('business_holidays')->where('type', 'joint_leave')->count());
        $this->assertSame(26, DB::table('business_holidays')->where('is_closed', true)->count());

        $row = ['name' => 'Extra', 'created_at' => now(), 'updated_at' => now()];
        $this->assertRefused(fn () => DB::table('business_holidays')->insert([...$row, 'date' => '2028-01-02', 'type' => 'other']));
        $this->assertRefused(fn () => DB::table('business_holidays')->insert([...$row, 'date' => '2027-01-01', 'type' => 'company']));

        $migration = require database_path(self::MIGRATION);
        $migration->down();
        $this->assertFalse(Schema::hasTable('business_holidays'));

        $migration->up();
        $this->assertSame(26, DB::table('business_holidays')->count());

        $admin = User::factory()->create(['role' => 'admin']);
        foreach (['created_by', 'updated_by'] as $column) {
            DB::table('business_holidays')->where('date', '2027-01-01')->update([$column => $admin->id]);

            try {
                $migration->down();
                $this->fail("Rollback must refuse while {$column} is set.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('business holiday', $exception->getMessage());
            }
            $this->assertSame(26, DB::table('business_holidays')->count());
            DB::table('business_holidays')->where('date', '2027-01-01')->update([$column => null]);
        }

        // A deleted row, or an author whose account was deleted, leaves only the audit trail.
        DB::table('master_data_audit_logs')->insert([
            'entity_type' => 'business_holiday', 'entity_id' => 1, 'action' => 'deleted', 'created_at' => now(),
        ]);

        try {
            $migration->down();
            $this->fail('Rollback must refuse while holiday history exists.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('business holiday', $exception->getMessage());
        }
        $this->assertSame(26, DB::table('business_holidays')->count());
    }

    private function assertRefused(callable $write): void
    {
        try {
            $write();
            $this->fail('The database accepted an invalid holiday row.');
        } catch (QueryException) {
            $this->assertSame(26, DB::table('business_holidays')->count());
        }
    }
}

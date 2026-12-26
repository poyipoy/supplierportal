<?php

namespace Tests\Feature\Timeline;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

#[Group('schema-migration')]
class DocumentTimelineMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_24_000001_create_document_timeline_events_table.php';

    /** DDL commits implicitly, so this class runs without the wrapping transaction. */
    protected array $connectionsToTransact = [];

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_the_table_is_dropped_only_while_it_has_no_history(): void
    {
        $this->assertSame('adasi_portal_test', DB::selectOne('SELECT DATABASE() AS db')->db);
        $this->assertTrue(Schema::hasColumns('document_timeline_events', [
            'id', 'subject_type', 'subject_id', 'event', 'from_status', 'to_status', 'actor_id', 'reason', 'context', 'occurred_at',
        ]));
        $this->assertFalse(Schema::hasColumn('document_timeline_events', 'updated_at'));
        $this->assertSame(6, (int) DB::selectOne(
            'SELECT DATETIME_PRECISION AS p FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            ['document_timeline_events', 'occurred_at'],
        )->p);

        $migration = require database_path(self::MIGRATION);
        $migration->down();
        $this->assertFalse(Schema::hasTable('document_timeline_events'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('document_timeline_events'));

        DB::table('document_timeline_events')->insert([
            'subject_type' => 'po', 'subject_id' => 1, 'event' => 'created', 'occurred_at' => '2026-12-24 01:00:00.000001',
        ]);

        try {
            $migration->down();
            $this->fail('Rollback must refuse while history exists.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('timeline', strtolower($exception->getMessage()));
        }
        $this->assertSame(1, DB::table('document_timeline_events')->count());
    }
}

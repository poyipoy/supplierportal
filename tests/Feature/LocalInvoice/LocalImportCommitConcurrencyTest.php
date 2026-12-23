<?php

namespace Tests\Feature\LocalInvoice;

use App\Jobs\ProcessLocalProcurementImport;
use App\Models\LocalFinanceAuditLog;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalPurchaseOrder;
use App\Services\LocalInvoice\LocalProcurementImportService;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GrImportFixtures;
use Tests\TestCase;

/** Runs the save against a second, independent database connection. */
class LocalImportCommitConcurrencyTest extends TestCase
{
    use DatabaseTruncation;
    use GrImportFixtures;

    private const RECEIPT_INSERT = '/^insert into `?local_goods_receipts/i';

    // Retain the migration-owned singleton used to serialize PO ZIP admission.
    protected $exceptTables = ['local_po_document_capacity'];

    private Connection $other;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->setUpGrImport();
        config(['database.connections.other_session' => config('database.connections.'.config('database.default'))]);
        $this->other = DB::connection('other_session');
        $this->other->statement('SET SESSION innodb_lock_wait_timeout = 1');
        config(['local_procurement_imports.commit_lock_wait_seconds' => ['web' => 0, 'worker' => 0]]);
    }

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('adasi_portal_test', DB::connection()->getDatabaseName());
    }

    protected function tearDown(): void
    {
        $this->other->disconnect();
        $this->truncateTablesForAllConnections();
        parent::tearDown();
    }

    public static function commitPaths(): array
    {
        return ['row path' => [false], 'set-based path' => [true]];
    }

    /** Runs $action once, in the other session, just before the import inserts its receipts. */
    private function whileSaving(callable $action): void
    {
        $done = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$done, $action) {
            if (! $done && preg_match(self::RECEIPT_INSERT, $sql)) {
                $done = true;
                $action();
            }
        });
    }

    private function registerInOtherSession(LocalPurchaseOrder $po, string $grNumber): void
    {
        $this->other->table('local_goods_receipts')->insert(['gr_number' => $grNumber, 'local_purchase_order_id' => $po->id, 'gr_date' => '2026-10-02',
            'qty' => '1', 'uom' => 'pcs', 'status' => 'AVAILABLE', 'source' => 'MANUAL', 'created_at' => now(), 'updated_at' => now()]);
    }

    #[DataProvider('commitPaths')]
    public function test_receipts_outside_the_file_are_not_blocked_during_the_save(bool $setBased): void
    {
        config(['local_procurement_imports.set_based_commit' => $setBased]);
        $this->po('PO-A');
        $outside = $this->po('PO-Z');
        [, $token] = $this->readyGrImport([['GR-100', 'PO-A'], ['GR-300', 'PO-A'], ['GR-500', 'PO-A']]);
        // Numbers that fall in the gaps between the imported ones: a gap lock would time out here.
        $this->whileSaving(function () use ($outside) {
            $this->registerInOtherSession($outside, 'GR-200');
            $this->registerInOtherSession($outside, 'GR-400');
            $this->other->table('users')->where('id', $this->actor->id)->sharedLock()->first();
        });

        $import = app(LocalProcurementImportService::class)->confirm($this->actor, $token, 'GR');

        $this->assertSame('COMPLETED', $import->status, $import->failure ?? '');
        $this->assertSame(5, LocalGoodsReceipt::count());
    }

    #[DataProvider('commitPaths')]
    public function test_a_number_registered_during_the_save_stops_the_whole_file(bool $setBased): void
    {
        config(['local_procurement_imports.set_based_commit' => $setBased]);
        $this->po('PO-A');
        $outside = $this->po('PO-Z');
        [, $token] = $this->readyGrImport([['GR-1', 'PO-A'], ['GR-2', 'PO-A'], ['GR-3', 'PO-A']]);
        $this->whileSaving(fn () => $this->registerInOtherSession($outside, 'GR-2'));

        $import = app(LocalProcurementImportService::class)->confirm($this->actor, $token, 'GR');

        $this->assertSame('VALIDATION_FAILED', $import->status);
        $this->assertSame(__('local_procurement.import.data_changed'), $import->failure);
        $this->assertSame(['GR-2'], LocalGoodsReceipt::pluck('gr_number')->all());
        $this->assertSame(0, LocalFinanceAuditLog::where('action', 'gr_created')->count());
        $this->assertTrue(app(LocalProcurementImportService::class)->canRevalidate($import));
    }

    public function test_the_request_leaves_the_save_to_the_worker_while_another_save_runs(): void
    {
        $this->po('PO-A');
        [$import, $token] = $this->readyGrImport([['GR-1', 'PO-A']]);
        $service = app(LocalProcurementImportService::class);
        $lock = 'local-import-commit:GR:'.substr(hash('sha256', DB::getDatabaseName()), 0, 16);
        $this->assertSame(1, $this->other->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock])->acquired);

        $this->actingAs($this->actor)->postJson(route('finance.local-procurement.import.gr.confirm'), ['token' => $token])
            ->assertAccepted()->assertJsonPath('status', 'IMPORTING');

        $this->assertSame(0, LocalGoodsReceipt::count());
        $job = Queue::pushed(ProcessLocalProcurementImport::class, fn ($job) => $job->stage === 'confirm')->sole();
        $this->assertSame($import->fresh()->owner_job_key, $job->runKey);
        try {
            $job->handle($service);
            $this->fail('The worker must retry later.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Another import of the same kind is still being saved.', $exception->getMessage());
        }
        $this->assertSame('IMPORTING', $import->fresh()->status);

        $this->other->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
        $job->handle($service);
        $this->assertSame('COMPLETED', $import->fresh()->status);
        $this->assertSame(1, LocalGoodsReceipt::count());
        // The save gives the lock back.
        $this->assertSame(1, $this->other->selectOne('SELECT IS_FREE_LOCK(?) AS free', [$lock])->free);
    }

    #[DataProvider('commitPaths')]
    public function test_a_deadlock_is_retried_with_the_same_isolation_level(bool $setBased): void
    {
        config(['local_procurement_imports.set_based_commit' => $setBased]);
        $this->po('PO-A');
        [, $token] = $this->readyGrImport([['GR-1', 'PO-A']]);
        $failures = 0;
        $levels = 0;
        DB::connection()->beforeExecuting(function (string $sql) use (&$failures, &$levels) {
            if (str_starts_with($sql, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED')) {
                $levels++;
            }
            if ($failures < 2 && preg_match(self::RECEIPT_INSERT, $sql)) {
                $failures++;
                throw new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        $import = app(LocalProcurementImportService::class)->confirm($this->actor, $token, 'GR');

        $this->assertSame('COMPLETED', $import->status);
        $this->assertSame([2, 3], [$failures, $levels]);
        $this->assertSame(1, LocalFinanceAuditLog::where('action', 'gr_created')->count());
    }
}

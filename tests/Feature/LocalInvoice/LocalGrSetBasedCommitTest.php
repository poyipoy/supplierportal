<?php

namespace Tests\Feature\LocalInvoice;

use App\Models\LocalFinanceAuditLog;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalPurchaseOrder;
use App\Services\LocalInvoice\LocalProcurementImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GrImportFixtures;
use Tests\TestCase;

/** The INSERT ... SELECT save must be indistinguishable from the row path, and step aside when anything changed. */
class LocalGrSetBasedCommitTest extends TestCase
{
    use GrImportFixtures;
    use RefreshDatabase;

    private int $setBasedInserts = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->setUpGrImport();
        config(['local_procurement_imports.set_based_commit' => true, 'local_procurement_imports.set_based_window' => 2]);
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'INSERT INTO local_goods_receipts')) {
                $this->setBasedInserts++;
            }
        });
    }

    /** Everything stored for the import except IDs, which differ between two runs. */
    private function savedState(): array
    {
        $numbers = LocalPurchaseOrder::pluck('po_number', 'id');
        $receipts = DB::table('local_goods_receipts')->orderBy('gr_number')->get()->map(function ($row) use ($numbers) {
            $values = (array) $row;
            $values['local_purchase_order_id'] = $numbers[$values['local_purchase_order_id']];
            unset($values['id']);

            return $values;
        })->all();
        $audits = DB::table('local_finance_audit_logs')->where('action', 'gr_created')->get()->map(function ($row) use ($numbers) {
            $after = json_decode($row->after_values, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame((int) $row->auditable_id, $after['id']);
            $after['local_purchase_order_id'] = $numbers[$after['local_purchase_order_id']];
            unset($after['id']);
            ksort($after);

            return ['type' => $row->auditable_type, 'actor' => $row->actor_id, 'before' => $row->before_values,
                'metadata' => $row->metadata, 'created_at' => $row->created_at, 'after' => $after];
        })->sortBy('after.gr_number')->values()->all();

        return compact('receipts', 'audits');
    }

    public function test_both_paths_save_identical_receipts_audits_and_counts(): void
    {
        $this->travelTo('2026-12-17 03:04:05');
        $this->po('PO-A');
        $this->po('Po-b');
        $registered = $this->po('PO-C');
        $registered->goodsReceipts()->create(['gr_number' => 'GR-OLD', 'gr_date' => '2026-10-02', 'qty' => '2.5', 'uom' => 'kg', 'status' => 'RESERVED', 'source' => 'MANUAL']);
        $rows = [
            ['GR-1', 'PO-A', '1', 'pcs', '2026-10-02', 'Plain'],
            ['GR-2', 'po-a', '0.125', 'KG', '2026-09-30', 'Quote " backslash \\ slash / tab'."\t".'end'],
            ['GR-2', 'PO-A', '10.5', 'kg', '2026-09-30', 'Second line'],
            ['GR-3', 'PO-B', '99999999.999', 'set', '2026-01-01', 'Ünïcode 日本語 ½ & <b> 🧱'],
            ['GR-old', 'PO-C', '2.500', 'kg', '2026-10-02', 'Already registered'],
            ['GR-4', 'PO-C', '7', 'mtr', '2026-12-31'],
            ["GR'5", 'PO-B', '12.340', 'rol', '2026-12-31', 'null'],
        ];
        $results = [];
        foreach (['row' => false, 'set' => true] as $path => $setBased) {
            config(['local_procurement_imports.set_based_commit' => $setBased]);
            [$import, $token] = $this->readyGrImport($rows);
            $this->setBasedInserts = 0;
            $saved = app(LocalProcurementImportService::class)->confirm($this->actor, $token, 'GR');
            $this->assertSame('COMPLETED', $saved->status, $saved->failure ?? '');
            $this->assertSame($setBased, $this->setBasedInserts > 1, 'More than one window must be written by the set-based path only.');
            $confirmation = LocalFinanceAuditLog::where('action', 'gr_import_confirmed')->sole()->metadata;
            unset($confirmation['import_id'], $confirmation['checksum']);
            $results[$path] = $this->savedState() + ['summary' => $saved->summary, 'confirmation' => $confirmation];

            DB::table('local_goods_receipts')->where('gr_number', '!=', 'GR-OLD')->delete();
            DB::table('local_finance_audit_logs')->whereIn('action', ['gr_created', 'gr_import_confirmed'])->delete();
        }

        $this->assertCount(6, $results['row']['receipts']);
        $this->assertCount(5, $results['row']['audits']);
        $this->assertSame(1, $results['set']['summary']['existing_gr']);
        $this->assertSame($results['row'], $results['set']);
    }

    /** @return array<string, array{callable}> */
    public static function changesAfterPreview(): array
    {
        return [
            'PO cancelled' => [fn () => LocalPurchaseOrder::where('po_number', 'PO-B')->update(['status' => 'CANCELLED'])],
            'PO closed' => [fn () => LocalPurchaseOrder::where('po_number', 'PO-B')->update(['status' => 'CLOSED'])],
            'GR registered differently' => [fn () => LocalPurchaseOrder::where('po_number', 'PO-B')->sole()->goodsReceipts()
                ->create(['gr_number' => 'GR-3', 'gr_date' => '2026-10-02', 'qty' => '5', 'uom' => 'pcs', 'status' => 'AVAILABLE', 'source' => 'MANUAL'])],
            'GR registered and cancelled' => [fn () => LocalPurchaseOrder::where('po_number', 'PO-B')->sole()->goodsReceipts()
                ->create(['gr_number' => 'GR-3', 'gr_date' => '2026-10-02', 'qty' => '1', 'uom' => 'pcs', 'status' => 'CANCELLED', 'source' => 'MANUAL'])],
        ];
    }

    #[DataProvider('changesAfterPreview')]
    public function test_a_change_after_the_preview_gives_the_row_path_message_and_saves_nothing(callable $change): void
    {
        $this->po('PO-A');
        $this->po('PO-B');
        $failures = [];
        foreach ([false, true] as $setBased) {
            config(['local_procurement_imports.set_based_commit' => $setBased]);
            [$import, $token] = $this->readyGrImport([['GR-1', 'PO-A'], ['GR-2', 'PO-A'], ['GR-3', 'PO-B']]);
            $change();
            $before = LocalGoodsReceipt::count();
            $import = app(LocalProcurementImportService::class)->confirm($this->actor, $token, 'GR');
            $this->assertSame('VALIDATION_FAILED', $import->status);
            $this->assertSame($before, LocalGoodsReceipt::count());
            $this->assertSame(0, LocalFinanceAuditLog::where('action', 'gr_created')->count());
            $failures[] = $import->failure;

            LocalGoodsReceipt::query()->delete();
            LocalPurchaseOrder::query()->update(['status' => 'OPEN']);
        }
        $this->assertNotEmpty($failures[0]);
        $this->assertSame($failures[0], $failures[1]);
        $this->assertSame(0, $this->setBasedInserts);
    }

    public function test_an_import_staged_before_the_switch_is_saved_by_the_row_path(): void
    {
        $this->po('PO-A');
        config(['local_procurement_imports.set_based_commit' => false]);
        [, $token] = $this->readyGrImport([['GR-1', 'PO-A'], ['GR-2', 'PO-A']]);
        config(['local_procurement_imports.set_based_commit' => true]);

        $import = app(LocalProcurementImportService::class)->confirm($this->actor, $token, 'GR');

        $this->assertSame('COMPLETED', $import->status);
        $this->assertSame(2, LocalGoodsReceipt::count());
        $this->assertSame(0, $this->setBasedInserts);
    }

    public function test_a_budget_overrun_between_windows_rolls_back_every_receipt_and_audit(): void
    {
        $this->po('PO-A');
        [, $token] = $this->readyGrImport(array_map(fn (int $i) => ["GR-{$i}", 'PO-A'], range(1, 5)));
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'INSERT INTO local_goods_receipts')) {
                config(['local_procurement_imports.commit_seconds' => -1]);
            }
        });

        $import = app(LocalProcurementImportService::class)->confirm($this->actor, $token, 'GR');

        $this->assertSame(1, $this->setBasedInserts);
        $this->assertSame('FAILED', $import->status);
        $this->assertSame(__('local_procurement.large_import.budget_exceeded'), $import->failure);
        $this->assertSame(0, LocalGoodsReceipt::count());
        $this->assertSame(0, LocalFinanceAuditLog::where('action', 'gr_created')->count());
    }

    public function test_a_number_that_the_database_treats_as_registered_asks_for_a_new_check(): void
    {
        // The unique index ignores accents, the preview does not.
        $this->po('PO-A')->goodsReceipts()->create(['gr_number' => 'GR-É', 'gr_date' => '2026-10-02', 'qty' => '1', 'uom' => 'pcs', 'status' => 'AVAILABLE', 'source' => 'MANUAL']);
        [, $token] = $this->readyGrImport([['GR-1', 'PO-A'], ['GR-E', 'PO-A']]);

        $import = app(LocalProcurementImportService::class)->confirm($this->actor, $token, 'GR');

        $this->assertSame('VALIDATION_FAILED', $import->status);
        $this->assertSame(__('local_procurement.import.data_changed'), $import->failure);
        $this->assertSame(1, LocalGoodsReceipt::count());
    }

    public function test_records_are_read_from_the_first_record_of_the_import(): void
    {
        config(['local_procurement_imports.set_based_commit' => false]);
        $this->po('PO-A');
        $this->readyGrImport([['GR-1', 'PO-A'], ['GR-2', 'PO-A']]);
        [$import, $token] = $this->readyGrImport([['GR-3', 'PO-A']]);
        $starts = [];
        DB::listen(function ($query) use (&$starts) {
            if (str_contains($query->sql, 'from `local_procurement_import_records` force index')) {
                $starts[] = $query->bindings[3];
            }
        });

        app(LocalProcurementImportService::class)->confirm($this->actor, $token, 'GR');

        $first = (int) DB::table('local_procurement_import_records')->where('import_id', $import->id)->min('id');
        $this->assertGreaterThan(1, $first);
        $this->assertSame([$first - 1], array_values(array_unique($starts)));
    }
}

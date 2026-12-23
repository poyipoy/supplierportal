<?php

namespace Tests\Feature\LocalInvoice;

use App\Models\LocalProcurementImport;
use App\Models\User;
use App\Services\LocalInvoice\LocalProcurementImportHealth;
use App\Services\LocalInvoice\LocalProcurementImportProgress;
use App\Services\LocalInvoice\LocalProcurementImportService;
use App\Services\LocalInvoice\LocalProcurementStreamingReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GrImportFixtures;
use Tests\TestCase;

/** Phase 3 and stage 4: queue place and limit, remaining time, repeated files, error report, notices, metrics, health panel. */
class LocalImportResilienceTest extends TestCase
{
    use GrImportFixtures;
    use RefreshDatabase;

    private const ROWS = [['GR-1', 'PO-A'], ['GR-2', 'PO-A']];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->setUpGrImport();
        $this->po('PO-A');
        Cache::store('file')->flush();
    }

    private function queued(?User $actor = null): LocalProcurementImport
    {
        config(['local_procurement_imports.fast_path_max_rows' => 0]);
        [$import] = app(LocalProcurementImportService::class)->start($actor ?? $this->actor, $this->grWorkbook(self::ROWS), 'GR');

        return $import;
    }

    private function operator(): User
    {
        return User::factory()->create(['role' => 'finance', 'is_active' => true]);
    }

    private function progressOnly(LocalProcurementImport $import, User $actor)
    {
        return $this->actingAs($actor)->getJson(route('finance.local-procurement.imports.status', $import).'?progress_only=1')->assertOk();
    }

    public function test_waiting_imports_know_their_place_in_the_portal_queue(): void
    {
        [$first, $second, $third] = [$this->queued(), $this->queued($other = $this->operator()), $this->queued($last = $this->operator())];
        $this->travel(1)->seconds();

        $this->progressOnly($first, $this->actor)->assertJsonPath('queue_position', 1);
        $this->progressOnly($second, $other)->assertJsonPath('queue_position', 2);

        app(LocalProcurementImportService::class)->preview($first->id);
        $this->assertSame('READY', $first->fresh()->status);
        $this->progressOnly($second, $other)->assertJsonPath('queue_position', 1);
        $this->progressOnly($first, $this->actor)->assertJsonPath('queue_position', null);
        $this->progressOnly($third, $last)->assertJsonPath('queue_position', 2);
    }

    public function test_new_uploads_for_the_worker_are_refused_while_the_queue_is_full(): void
    {
        config(['local_procurement_imports.max_queue_work' => 2]);
        $this->queued();
        $this->queued($this->operator());
        $before = LocalProcurementImport::count();

        $this->actingAs($this->operator())->postJson(route('finance.local-procurement.import.gr.preview'), ['import_file' => $this->grWorkbook(self::ROWS)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.import_file.0', __('local_procurement.large_import.queue_full', ['count' => 2]));
        $this->assertSame($before, LocalProcurementImport::count());

        // A small file is still checked in the request: it never enters the queue.
        config(['local_procurement_imports.fast_path_max_rows' => 2000]);
        $this->actingAs($this->operator())->postJson(route('finance.local-procurement.import.gr.preview'), ['import_file' => $this->grWorkbook(self::ROWS)])
            ->assertOk()->assertJsonPath('status', 'READY');
    }

    public function test_saving_a_reviewed_import_is_never_refused_by_the_queue_limit(): void
    {
        config(['local_procurement_imports.fast_path_commit_max_records' => 0]);
        [, $token] = $this->readyGrImport(self::ROWS);
        config(['local_procurement_imports.max_queue_work' => 1]);
        $this->queued($this->operator());

        $this->actingAs($this->actor)->postJson(route('finance.local-procurement.import.gr.confirm'), ['token' => $token])
            ->assertAccepted()->assertJsonPath('status', 'IMPORTING');
    }

    public function test_the_remaining_time_comes_from_the_rows_done_since_the_phase_started(): void
    {
        $import = $this->queued();
        $import->update(['status' => 'READING', 'attempt' => 1]);
        $progress = app(LocalProcurementImportProgress::class);
        $progress->write($import, 'READING', 0, 70000, 'run');
        $this->travel(10)->seconds();
        $progress->write($import, 'READING', 5000, 70000, 'run');

        $read = $progress->read($import->fresh());

        $this->assertSame(5000, $read['current']);
        $this->assertSame(500, $read['rate_per_second']);
        $this->assertSame(130, $read['eta_seconds']);
        $this->assertSame('indeterminate', $read['mode'], 'The row total while reading is only an estimate.');

        $this->travel(90)->seconds();
        $this->assertNull($progress->read($import->fresh())['eta_seconds'], 'A stale report gives no estimate.');
    }

    public function test_the_estimate_needs_some_work_first(): void
    {
        $import = $this->queued();
        $import->update(['status' => 'VALIDATING', 'attempt' => 1]);
        $progress = app(LocalProcurementImportProgress::class);
        $progress->write($import, 'VALIDATING', 0, 2000, 'run');
        $this->travel(1)->seconds();
        $progress->write($import, 'VALIDATING', 10, 2000, 'run');

        $read = $progress->read($import->fresh());
        $this->assertNull($read['eta_seconds']);
        $this->assertSame('determinate', $read['mode']);
    }

    public function test_a_csv_row_estimate_scales_the_sample_to_the_file_size(): void
    {
        $path = Storage::disk('private')->path('estimate.csv');
        file_put_contents($path, str_repeat(str_repeat('x', 99)."\n", 3001));

        // An estimate: the sample ends inside a line.
        $this->assertEqualsWithDelta(3000, app(LocalProcurementStreamingReader::class)->estimatedRows($path, 'csv'), 30);
        $this->assertNull(app(LocalProcurementStreamingReader::class)->estimatedRows($path, 'xls'));
    }

    public function test_a_file_whose_size_says_it_is_too_big_for_the_request_goes_straight_to_the_worker(): void
    {
        // Three rows, but the worksheet claims 5,000: the request trusts the cheap estimate and reads nothing.
        $file = $this->grWorkbook(self::ROWS, function (\ZipArchive $zip) {
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->addFromString('xl/worksheets/sheet1.xml', preg_replace('/<dimension ref="[^"]+"\/>/', '<dimension ref="A1:U5000"/>', $sheet));
        });
        [$import] = app(LocalProcurementImportService::class)->start($this->actor, $file, 'GR');

        $this->assertSame('QUEUED', $import->status);
        $this->assertSame(0, (int) $import->processed_rows);
        app(LocalProcurementImportService::class)->preview($import->id);
        $this->assertSame('READY', $import->fresh()->status, 'A wrong estimate only moves the work to the worker.');

        [$small] = app(LocalProcurementImportService::class)->start($this->actor, $this->grWorkbook(self::ROWS), 'GR');
        $this->assertSame('READY', $small->status);
    }

    public function test_a_file_saved_before_is_pointed_out_without_blocking(): void
    {
        $other = $this->operator();
        $earlier = LocalProcurementImport::create(['user_id' => $other->id, 'kind' => 'GR', 'locale' => 'en', 'status' => 'COMPLETED',
            'token_hash' => str_repeat('a', 64), 'checksum' => '', 'original_filename' => 'old.xlsx', 'expires_at' => now(), 'finished_at' => now()->subDay()]);
        [$import] = $this->readyGrImport(self::ROWS);
        $earlier->update(['checksum' => $import->checksum]);

        $this->actingAs($this->actor)->getJson(route('finance.local-procurement.imports.status', $import))->assertOk()
            ->assertJsonPath('status', 'READY')->assertJsonPath('previous_import.by_you', false)
            ->assertJsonPath('token', app(LocalProcurementImportService::class)->tokenFor($import));
    }

    public function test_the_error_report_ends_with_the_file_value_and_a_fix(): void
    {
        [$import] = app(LocalProcurementImportService::class)->start($this->actor, $this->grWorkbook([['GR-1', 'PO-MISSING', 'abc']]), 'GR');
        $this->assertSame('VALIDATION_FAILED', $import->status);

        $csv = $this->actingAs($this->actor)->get(route('finance.local-procurement.imports.errors.download', $import))->assertOk()->streamedContent();
        $lines = array_map('str_getcsv', array_filter(explode("\n", trim(substr($csv, 3)))));

        $this->assertSame([__('local_procurement.large_import.error_value'), __('local_procurement.large_import.error_fix')], array_slice($lines[0], 6));
        $qty = collect($lines)->first(fn ($line) => $line[1] === __('js.local_import.column.qty'));
        $this->assertNotNull($qty, $csv);
        $this->assertSame('abc', $qty[6]);
        $this->assertSame(__('js.local_import.fix_ROW_INVALID'), $qty[7]);
    }

    public function test_the_worker_tells_the_owner_once_per_finished_stage_and_records_its_cost(): void
    {
        config(['local_procurement_imports.fast_path_commit_max_records' => 0]);
        $service = app(LocalProcurementImportService::class);
        $import = $this->queued();
        $service->preview($import->id);
        $service->preview($import->id);
        $this->assertSame('READY', $import->fresh()->status);
        $service->confirm($this->actor, $service->tokenFor($import->fresh()), 'GR');
        $service->commit($import->id);
        $import->refresh();

        $this->assertSame('COMPLETED', $import->status);
        $events = $this->actor->notifications()->get()->map(fn ($notification) => $notification->data['event'] ?? null)->sort()->values()->all();
        $this->assertSame(['local_import.completed', 'local_import.ready'], $events);
        $this->assertEqualsCanonicalizing(['read', 'consolidate', 'commit'], array_keys($import->stage_metrics));
        $this->assertSame(2, $import->stage_metrics['read']['rows']);
        $this->assertSame('COMPLETED', $import->stage_metrics['commit']['outcome']);
        $this->assertTrue($import->stage_metrics['commit']['worker']);
        $this->assertArrayHasKey('cpu_seconds', $import->stage_metrics['read']);
    }

    public function test_a_save_in_the_request_sends_no_notice(): void
    {
        [, $token] = $this->readyGrImport(self::ROWS);
        $import = app(LocalProcurementImportService::class)->confirm($this->actor, $token, 'GR');

        $this->assertSame('COMPLETED', $import->status);
        $this->assertSame(0, $this->actor->notifications()->count());
        $this->assertFalse($import->stage_metrics['commit']['worker']);
    }

    public function test_the_health_panel_is_for_admins_and_flags_costly_stages(): void
    {
        $import = $this->queued();
        $import->update(['stage_metrics' => ['read' => ['seconds' => 200, 'cpu_percent' => 95, 'rows' => 70000, 'rows_per_second' => 350, 'peak_mb' => 300]]]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $snapshot = app(LocalProcurementImportHealth::class)->snapshot();
        $this->assertSame(1, $snapshot['queue']['statuses']['QUEUED']);
        $this->assertEqualsCanonicalizing(['cpu', 'memory', 'slow'], $snapshot['recent'][0]['flags']);

        $this->actingAs($admin)->get(route('admin.import-health.index'))->assertOk()
            ->assertSee('data-import-health', false)->assertSee(__('local_procurement.health.flag.slow'));
        $this->actingAs($this->actor)->get(route('admin.import-health.index'))->assertForbidden();
    }
}

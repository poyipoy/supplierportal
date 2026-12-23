<?php

namespace Tests\Feature\LocalInvoice;

use App\Jobs\ProcessLocalProcurementImport;
use App\Models\FileInspection;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalProcurementImport;
use App\Services\FileSecurity\FileAccessGuard;
use App\Services\FileSecurity\NativeArchiveInspector;
use App\Services\LocalInvoice\LocalGrImportService;
use App\Services\LocalInvoice\LocalProcurementImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\GrImportFixtures;
use Tests\TestCase;

/** One content inspection per file, done by the worker when the workbook is large. */
class LocalImportInspectionTest extends TestCase
{
    use GrImportFixtures;
    use RefreshDatabase;

    private const ROWS = [['GR-1', 'PO-A'], ['GR-2', 'PO-A']];

    private object $inspector;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->setUpGrImport();
        $this->po('PO-A');
        $this->inspector = new class extends NativeArchiveInspector
        {
            public int $contentInspections = 0;

            public bool $timesOut = false;

            public function inspectOffice(string $path, string $type, string $policy = 'office'): void
            {
                $this->contentInspections++;
                if ($this->timesOut) {
                    $this->withDeadline(1.0);
                }
                parent::inspectOffice($path, $type, $policy);
            }
        };
        $this->app->instance(NativeArchiveInspector::class, $this->inspector);
    }

    private function treatEveryWorkbookAsLarge(): void
    {
        config(['local_procurement_imports.large_file.expanded_xlsx_bytes' => 1]);
    }

    private function upload(UploadedFile $file): LocalProcurementImport
    {
        return app(LocalProcurementImportService::class)->start($this->actor, $file, 'GR')[0];
    }

    private function inspection(LocalProcurementImport $import): FileInspection
    {
        return $import->attachments()->sole()->fileInspection;
    }

    private function runWorker(LocalProcurementImport $import): LocalProcurementImport
    {
        app(LocalProcurementImportService::class)->preview($import->id);

        return $import->refresh();
    }

    public function test_a_small_workbook_is_inspected_once_and_answered_in_the_request(): void
    {
        $import = $this->upload($this->grWorkbook(self::ROWS));

        $this->assertSame('READY', $import->status);
        $this->assertSame(1, $this->inspector->contentInspections);
        $this->assertSame('VALIDATED', $this->inspection($import)->status);
        $this->assertSame($import->checksum, $this->inspection($import)->sha256);
    }

    public function test_the_worker_does_not_inspect_a_validated_file_again(): void
    {
        config(['local_procurement_imports.fast_path_max_rows' => 1]);
        $import = $this->upload($this->grWorkbook(self::ROWS));
        $this->assertSame('QUEUED', $import->status);

        $this->assertSame('READY', $this->runWorker($import)->status);
        $this->assertSame(1, $this->inspector->contentInspections);
    }

    public function test_the_worker_inspects_again_after_the_policy_changed(): void
    {
        config(['local_procurement_imports.fast_path_max_rows' => 1]);
        $import = $this->upload($this->grWorkbook(self::ROWS));
        config(['native_file_security.policy_version' => 'native-v2']);

        $this->assertSame('READY', $this->runWorker($import)->status);
        $this->assertSame(2, $this->inspector->contentInspections);
    }

    public function test_a_large_workbook_is_queued_unread_and_inspected_by_the_worker(): void
    {
        $this->treatEveryWorkbookAsLarge();
        $import = $this->upload($this->grWorkbook(self::ROWS));

        $this->assertSame('QUEUED', $import->status);
        Queue::assertPushed(ProcessLocalProcurementImport::class, 1);
        $this->assertSame(0, $this->inspector->contentInspections);
        $this->assertSame('PENDING', $this->inspection($import)->status);
        try {
            app(FileAccessGuard::class)->assertReadable($import->attachments()->sole());
            $this->fail('A file whose content was not inspected must not be readable.');
        } catch (NotFoundHttpException) {
        }

        $this->assertSame('READY', $this->runWorker($import)->status);
        $this->assertSame(1, $this->inspector->contentInspections);
        $this->assertSame('VALIDATED', $this->inspection($import)->status);
        app(FileAccessGuard::class)->assertReadable($import->attachments()->sole());
    }

    public function test_a_dangerous_large_workbook_is_refused_before_any_row_is_staged(): void
    {
        $this->treatEveryWorkbookAsLarge();
        $import = $this->upload($this->grWorkbook(self::ROWS, function (\ZipArchive $zip) {
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->addFromString('xl/worksheets/sheet1.xml', preg_replace('/(<\?xml[^>]*\?>)/', '$1<!DOCTYPE worksheet [<!ENTITY x "y">]>', $sheet));
        }));

        $this->runWorker($import);

        $this->assertSame('VALIDATION_FAILED', $import->status);
        $this->assertSame(__('file_security.errors.office'), $import->failure);
        $this->assertSame(0, DB::table('local_procurement_import_rows')->count());
        $this->assertSame(0, DB::table('local_procurement_import_records')->count());
        $this->assertSame('REJECTED', $this->inspection($import)->status);
        $this->assertFalse(app(LocalProcurementImportService::class)->canRevalidate($import));
    }

    public function test_a_dangerous_small_workbook_is_still_refused_in_the_request(): void
    {
        $file = $this->grWorkbook(self::ROWS, fn (\ZipArchive $zip) => $zip->addFromString('xl/vbaProject.bin', 'macro'));

        $this->actingAs($this->actor)->postJson(route('finance.local-procurement.import.gr.preview'), ['import_file' => $file])
            ->assertUnprocessable()->assertJsonValidationErrors('import_file');
        $this->assertSame(0, LocalProcurementImport::count());
        $this->assertSame(0, FileInspection::count());
    }

    public function test_an_inspection_that_ran_out_of_time_can_be_repeated(): void
    {
        $this->treatEveryWorkbookAsLarge();
        $import = $this->upload($this->grWorkbook(self::ROWS));
        $this->inspector->timesOut = true;
        $this->runWorker($import);
        $this->assertSame('VALIDATION_FAILED', $import->status);
        $this->assertSame(__('file_security.errors.timeout'), $import->failure);
        $this->assertSame('PENDING', $this->inspection($import)->status);

        $this->inspector->timesOut = false;
        $import = app(LocalProcurementImportService::class)->revalidate($this->actor, $import, $import->attempt);
        $this->assertSame('QUEUED', $import->status);
        $this->assertSame('READY', $this->runWorker($import)->status);
        $this->assertSame('VALIDATED', $this->inspection($import)->status);
    }

    public function test_a_stored_file_that_changed_before_the_inspection_is_never_read(): void
    {
        $this->treatEveryWorkbookAsLarge();
        $import = $this->upload($this->grWorkbook(self::ROWS));
        copy($this->grWorkbook([['GR-X', 'PO-A']])->getPathname(), \Storage::disk('private')->path($import->attachments()->sole()->file_path));

        try {
            $this->runWorker($import);
            $this->fail('A changed file must stop the import.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Import checksum mismatch.', $exception->getMessage());
        }
        $this->assertSame('PENDING', $this->inspection($import)->status);
        $this->assertSame(0, LocalGoodsReceipt::count());
    }

    public function test_csv_may_be_larger_than_xlsx(): void
    {
        $preview = fn (UploadedFile $file) => $this->actingAs($this->actor)->postJson(route('finance.local-procurement.import.gr.preview'), ['import_file' => $file]);
        $csv = function (int $bytes): UploadedFile {
            $path = \Storage::disk('private')->path('large-'.uniqid().'.csv');
            $line = str_repeat(',', 8).'Description,GR-1,,PO-A,,,,1,pcs,,,2026-10-02,'."\n";
            file_put_contents($path, str_repeat(',', 20)."\n".str_repeat($line, (int) ceil($bytes / strlen($line))));

            return new UploadedFile($path, 'receipts.csv', null, null, true);
        };

        $preview($csv(11 * 1024 * 1024))->assertAccepted()->assertJsonPath('status', 'QUEUED');
        $this->assertSame('VALIDATED', FileInspection::sole()->status);
        $preview($csv(25 * 1024 * 1024 + 1))->assertUnprocessable()
            ->assertJsonPath('errors.import_file.0', __('local_procurement.validation.sheet_size'));
        $preview(UploadedFile::fake()->create('receipts.xlsx', 10241))->assertUnprocessable()
            ->assertJsonPath('errors.import_file.0', __('local_procurement.validation.sheet_size'));
    }

    public function test_each_error_is_reported_once_per_row_and_column(): void
    {
        $row = ['gr_number' => 'GR-1', 'po_number' => 'PO-A', 'qty' => '1', 'uom' => 'pcs', 'gr_date' => '2026-10-02', 'unit_price' => '-1'];
        $errors = app(LocalGrImportService::class)->validate([
            ['_row' => 2] + $row, ['_row' => 2] + $row, ['_row' => 3] + $row, $row, ['_row' => 4, 'receipt_amount' => 'x'] + $row,
        ], true)['errors'];

        $this->assertSame([[2, 'unit_price'], [3, 'unit_price'], [0, 'unit_price'], [4, 'unit_price'], [4, 'receipt_amount']],
            array_map(fn (array $error) => [$error['row'], $error['column']], $errors));
    }
}

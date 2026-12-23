<?php

namespace Tests\Support;

use App\Models\LocalProcurementImport;
use App\Models\LocalPurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\LocalInvoice\LocalProcurementImportService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** A Finance operator, a Local supplier and Infor GR workbooks for import tests. */
trait GrImportFixtures
{
    private User $actor;

    private User $supplier;

    private function setUpGrImport(): void
    {
        Storage::fake('private');
        $this->actor = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::create(['supplier_id' => $this->supplier->id, 'scope' => 'local']);
        Supplier::create(['user_id' => $this->supplier->id, 'company_name' => 'PT Import Fixture', 'category' => 'Parts',
            'is_pkp' => false, 'payment_term_days' => 30]);
    }

    private function po(string $number, string $status = 'OPEN'): LocalPurchaseOrder
    {
        return LocalPurchaseOrder::create(['po_number' => $number, 'supplier_id' => $this->supplier->id, 'po_date' => '2026-10-01',
            'total_amount' => '1000.00', 'currency' => 'IDR', 'status' => $status, 'source' => 'MANUAL']);
    }

    /** @param list<array{0: string, 1: string, 2?: string, 3?: string, 4?: string, 5?: string}> $rows gr, po, qty, uom, date, description */
    private function grWorkbook(array $rows, ?callable $edit = null): UploadedFile
    {
        $path = Storage::disk('private')->path('fixture-'.uniqid().'.xlsx');
        $writer = new Writer;
        $writer->openToFile($path);
        $header = array_fill(0, 21, '');
        $header[9] = 'Receipt';
        $header[11] = 'Order Line';
        $header[15] = 'Received Quantity';
        $header[19] = 'Actual Receipt Date';
        $writer->addRow(Row::fromValues($header));
        foreach ($rows as $row) {
            $cells = array_fill(0, 21, '');
            $cells[8] = $row[5] ?? '';
            $cells[9] = $row[0];
            $cells[11] = $row[1];
            $cells[15] = $row[2] ?? '1';
            $cells[16] = $row[3] ?? 'pcs';
            $cells[19] = $row[4] ?? '2026-10-02';
            $writer->addRow(Row::fromValues($cells));
        }
        $writer->close();
        if ($edit) {
            $zip = new \ZipArchive;
            $zip->open($path);
            $edit($zip);
            $zip->close();
        }

        return new UploadedFile($path, 'receipts.xlsx', null, null, true);
    }

    /** @return array{LocalProcurementImport, string} */
    private function readyGrImport(array $rows): array
    {
        $service = app(LocalProcurementImportService::class);
        [$import] = $service->start($this->actor, $this->grWorkbook($rows), 'GR');
        if ($import->status === 'QUEUED') {
            $service->preview($import->id);
            $import->refresh();
        }
        $this->assertSame('READY', $import->status, $import->failure ?? json_encode($import->summary));

        return [$import, $service->tokenFor($import)];
    }
}

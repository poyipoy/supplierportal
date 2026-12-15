<?php

namespace Tests\Feature\LocalInvoice;

use App\Models\LocalProcurementImport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Ringkasan error per jenis, filter kode + kolom, dan unduhan CSV untuk import PO/GR
 * dengan ribuan baris error (modal Infor "Messages").
 */
class LocalImportErrorOverviewTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private LocalProcurementImport $import;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = User::factory()->create(['role' => 'finance']);
        $this->import = LocalProcurementImport::create(['user_id' => $this->actor->id, 'kind' => 'GR', 'locale' => 'en', 'status' => 'VALIDATION_FAILED',
            'token_hash' => hash('sha256', 'overview'), 'checksum' => str_repeat('b', 64), 'original_filename' => 'GR Sept 2026.xlsx', 'attempt' => 1, 'expires_at' => now()->addHour()]);
        $records = [];
        foreach (range(2, 251) as $row) {
            $errors = [['row' => $row, 'column' => 'po_number', 'code' => 'PO_NOT_FOUND', 'message' => "PO X-$row not found", 'context' => ['po_number' => "X-$row"]]];
            if ($row % 50 === 0) {
                // Dua error di kolom yang sama pada satu baris: dihitung dua error, satu baris.
                $errors[] = ['row' => $row, 'column' => 'uom', 'message' => 'This field is required.'];
                $errors[] = ['row' => $row, 'column' => 'uom', 'message' => 'Select a valid unit of measure.'];
            }
            $records[] = ['import_id' => $this->import->id, 'attempt' => 1, 'kind' => 'GR', 'document_key' => 'gr-'.$row, 'source_row' => $row,
                'source_count' => 1, 'values' => json_encode(['action' => 'CONFLICT']), 'errors' => json_encode($errors)];
        }
        $records[0]['errors'] = json_encode([['row' => 2, 'column' => 'qty', 'message' => '=HYPERLINK("http://evil")']]);
        DB::table('local_procurement_import_records')->insert($records);
        // Attempt lama tidak boleh ikut dihitung.
        DB::table('local_procurement_import_records')->insert(array_merge($records[1], ['attempt' => 0, 'document_key' => 'stale']));
    }

    public function test_summary_groups_every_error_by_code_and_column_across_all_pages(): void
    {
        $groups = $this->actingAs($this->actor)
            ->getJson(route('finance.local-procurement.imports.errors', [$this->import, 'summary' => 1]))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('groups');

        $this->assertSame([
            ['code' => 'PO_NOT_FOUND', 'column' => 'po_number', 'errors' => 249, 'rows' => 249],
            ['code' => 'ROW_INVALID', 'column' => 'uom', 'errors' => 10, 'rows' => 5],
            ['code' => 'ROW_INVALID', 'column' => 'qty', 'errors' => 1, 'rows' => 1],
        ], $groups);
    }

    public function test_filter_returns_only_matching_rows_and_errors(): void
    {
        $this->actingAs($this->actor);
        $response = $this->getJson(route('finance.local-procurement.imports.errors', [$this->import, 'code' => 'ROW_INVALID', 'column' => 'uom']))->assertOk();

        $this->assertSame(1, $response->json('last_page'));
        $this->assertSame(5, $response->json('total'));
        $this->assertCount(10, $response->json('data'));
        $this->assertSame(['uom'], array_values(array_unique(array_column($response->json('data'), 'column'))));

        $this->getJson(route('finance.local-procurement.imports.errors', [$this->import, 'code' => "x' OR 1=1", 'column' => 'uom']))->assertStatus(422);
    }

    public function test_csv_contains_every_error_with_bom_and_neutralised_formulas(): void
    {
        $response = $this->actingAs($this->actor)->get(route('finance.local-procurement.imports.errors.download', $this->import));
        $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('GR-Sept-2026-errors.csv', (string) $response->headers->get('Content-Disposition'));
        $csv = $response->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = array_values(array_filter(explode("\n", trim($csv))));
        $this->assertCount(1 + 1 + 249 + 10, $lines, 'Header + every error from the active attempt only.');
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertStringContainsString('X-251', $csv);
    }

    public function test_other_users_cannot_read_summary_or_download(): void
    {
        $other = User::factory()->create(['role' => 'finance']);
        $this->actingAs($other)->getJson(route('finance.local-procurement.imports.errors', [$this->import, 'summary' => 1]))->assertForbidden();
        $this->actingAs($other)->get(route('finance.local-procurement.imports.errors.download', $this->import))->assertForbidden();
        $supplier = User::factory()->create(['role' => 'supplier']);
        $this->actingAs($supplier)->get(route('finance.local-procurement.imports.errors.download', $this->import))->assertForbidden();
    }
}

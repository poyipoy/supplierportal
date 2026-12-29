<?php

namespace Tests\Feature\Scorecard;

use App\Data\Scorecard\ScorecardPeriod;
use App\Exports\ImportSupplierScorecardExport;
use App\Models\ExportJob;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Scorecard\ImportSupplierScorecardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ImportSupplierScorecardAccessAndExportTest extends TestCase
{
    use RefreshDatabase;

    private function createImportSupplier(string $name = 'PT Import Alpha'): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'name' => $name]);
        $user->supplierScopes()->firstOrCreate(['scope' => 'import']);
        Supplier::create(['user_id' => $user->id, 'company_name' => $name, 'category' => 'Steel']);

        return $user->fresh('supplier');
    }

    private function createLocalOnlySupplier(string $name = 'PT Local Beta'): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'name' => $name]);
        $user->supplierScopes()->where('scope', 'import')->delete();
        $user->supplierScopes()->firstOrCreate(['scope' => 'local']);
        Supplier::create(['user_id' => $user->id, 'company_name' => $name, 'category' => 'Parts']);

        return $user->fresh('supplier');
    }

    public function test_purchasing_and_admin_can_access_dashboard_detail_and_export_7_sheet_xlsx(): void
    {
        Storage::fake('private');

        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $admin = User::factory()->create(['role' => 'admin']);
        $supplier = $this->createImportSupplier('=HYPERLINK("http://evil.test","Import Steel")');

        // Purchasing dashboard & detail
        $this->actingAs($purchasing)
            ->get(route('purchasing.supplier-scorecards.index', ['period' => 6]))
            ->assertOk()
            ->assertSee('data-supplier-scorecard="import"', false)
            ->assertSee(__('scorecard.export.button'));

        $this->actingAs($purchasing)
            ->get(route('purchasing.supplier-scorecards.show', ['vendor' => $supplier, 'period' => 12]))
            ->assertOk()
            ->assertSee('data-supplier-scorecard="import"', false)
            ->assertSee(__('scorecard.export.button'));

        // Admin dashboard & detail
        $this->actingAs($admin)
            ->get(route('admin.supplier-scorecards.index'))
            ->assertOk()
            ->assertSee('data-supplier-scorecard="import"', false);

        $this->actingAs($admin)
            ->get(route('admin.supplier-scorecards.show', $supplier))
            ->assertOk()
            ->assertSee(__('scorecard.export.button'));

        // Raw numeric vendor ID must 404 (Hashids enforced)
        $this->actingAs($purchasing)
            ->get('/purchasing/supplier-scorecards/'.$supplier->id)
            ->assertNotFound();

        // Allowlisted ?tab=kpi-legality deep-link renders cleanly and passes return_to=scorecard
        $this->actingAs($purchasing)
            ->get(route('purchasing.supplier-scorecards.show', ['vendor' => $supplier, 'period' => 12, 'tab' => 'kpi-legality']))
            ->assertOk()
            ->assertSee('name="return_to" value="scorecard"', false);

        // Dispatch async 7-sheet export via Purchasing (sync queue in tests runs immediately!)
        $response = $this->actingAs($purchasing)
            ->postJson(route('purchasing.supplier-scorecards.export'), [
                'period' => 12,
                'vendor' => $supplier->hash,
            ])
            ->assertStatus(202)
            ->assertJsonStructure(['export_job_id', 'status_url', 'exports_url']);

        $exportJob = ExportJob::query()->latest('id')->firstOrFail();
        $this->assertSame(ImportSupplierScorecardExport::class, $exportJob->export_class);
        $this->assertSame(ExportJob::STATUS_COMPLETED, $exportJob->status);
        Storage::disk('private')->assertExists($exportJob->file_path);

        // Verify workbook has EXACTLY the 7 required sheets and neutralizes formula injection
        $fullPath = Storage::disk('private')->path($exportJob->file_path);
        $spreadsheet = IOFactory::load($fullPath);
        $this->assertSame(
            ['Ringkasan Skor', 'Quality', 'Quantity', 'Harga', 'Pengiriman', 'After Sales', 'Legalitas'],
            $spreadsheet->getSheetNames(),
        );
        $supplierCell = (string) $spreadsheet->getSheetByName('Ringkasan Skor')->getCell('B5')->getValue();
        $this->assertStringStartsWith("'", $supplierCell, 'Excel formula injection must be neutralized with leading quote.');

        // Download authorized for owner Purchasing, forbidden for Supplier
        $this->actingAs($purchasing)
            ->get(route('exports.download', $exportJob))
            ->assertOk();
        $this->actingAs($supplier)
            ->get(route('exports.download', $exportJob))
            ->assertForbidden();
    }

    public function test_import_supplier_sees_own_scorecard_without_export_and_other_roles_are_blocked(): void
    {
        $importSupplier = $this->createImportSupplier();
        $localSupplier = $this->createLocalOnlySupplier();
        $finance = User::factory()->create(['role' => 'finance']);
        $qc = User::factory()->create(['role' => 'qc']);

        // Import Supplier sees scorecard on dashboard & own Detail page — NO Export button!
        $this->actingAs($importSupplier)
            ->get(route('supplier.dashboard'))
            ->assertOk()
            ->assertSee('data-supplier-scorecard="import"', false)
            ->assertSee(route('supplier.scorecard.show', ['period' => 12]), false)
            ->assertDontSee(__('scorecard.export.button'));

        $this->actingAs($importSupplier)
            ->get(route('supplier.scorecard.show', ['period' => 3]))
            ->assertOk()
            ->assertSee('data-supplier-scorecard="import"', false)
            ->assertDontSee(__('scorecard.export.button'))
            ->assertDontSee('data-async-export', false);

        // Import Supplier cannot access Purchasing/Admin dashboards or export routes
        $this->actingAs($importSupplier)->get(route('purchasing.supplier-scorecards.index'))->assertForbidden();
        $this->actingAs($importSupplier)->post(route('purchasing.supplier-scorecards.export'))->assertForbidden();
        $this->actingAs($importSupplier)->get(route('admin.supplier-scorecards.index'))->assertForbidden();
        $this->actingAs($importSupplier)->post(route('admin.supplier-scorecards.export'))->assertForbidden();

        // Local-only Supplier, Finance, and QC are blocked from Import Scorecard endpoints
        foreach ([$localSupplier, $finance, $qc] as $unauthorized) {
            $this->actingAs($unauthorized)->get(route('purchasing.supplier-scorecards.index'))->assertForbidden();
            $this->actingAs($unauthorized)->post(route('purchasing.supplier-scorecards.export'))->assertForbidden();
            $this->actingAs($unauthorized)->get(route('supplier.scorecard.show'))->assertForbidden();
        }
    }

    public function test_dashboard_scores_are_reused_for_five_minutes_per_supplier_and_never_differ_from_the_live_result(): void
    {
        $alpha = $this->createImportSupplier();
        $beta = $this->createImportSupplier('PT Import Beta');
        $period = ScorecardPeriod::fromInput(null);
        $service = app(ImportSupplierScorecardService::class);

        $summary = $service->recentSummary($alpha, $period);
        $live = $service->evaluate($alpha, $period);
        $this->assertSame($live->totalScoreDisplay, $summary->totalScoreDisplay);
        $this->assertSame($live->grade, $summary->grade);
        foreach ($summary->kpis as $key => $kpi) {
            $this->assertSame([], $kpi->breakdown);
            $this->assertEquals($live->kpi($key)->withoutBreakdown(), $kpi);
        }
        // Real cache stores serialize; the array store used by the tests does not.
        $this->assertEquals($summary, unserialize(serialize($summary)));

        DB::enableQueryLog();
        $service->recentSummary($alpha, $period);
        $this->assertSame([], DB::getQueryLog());

        $this->assertSame((int) $beta->id, $service->recentSummary($beta, $period)->supplierId);
        $this->travel(6)->minutes();
        DB::flushQueryLog();
        $service->recentSummary($alpha, $period);
        $this->assertNotSame([], DB::getQueryLog());
    }

    public function test_local_supplier_scorecard_is_removed_from_local_views(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $finance = User::factory()->create(['role' => 'finance']);
        $localSupplier = $this->createLocalOnlySupplier();

        $this->actingAs($localSupplier)
            ->get(route('local-supplier.dashboard'))
            ->assertOk()
            ->assertDontSee('data-supplier-scorecard', false);

        $this->actingAs($finance)
            ->get(route('finance.vendor-master.show', $localSupplier))
            ->assertOk()
            ->assertDontSee('data-supplier-scorecard', false);

        $this->actingAs($purchasing)
            ->get(route('purchasing.local-vendors.show', $localSupplier))
            ->assertOk()
            ->assertDontSee('data-supplier-scorecard', false);
    }
}

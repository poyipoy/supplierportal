<?php

namespace Tests\Feature\Ga;

use App\Exports\AdvanceMonitoringExport;
use App\Http\Controllers\Finance\AdvanceMonitoringController;
use App\Models\ExportJob;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Support\Export\ExportDefinitions;
use App\Support\Export\ExportOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GaAdvanceFixtures;
use Tests\TestCase;

/** Tier 1 export of the Advance Payment monitoring list (ADVANCED-EXPORT-DEVELOPMENT.md gates). */
class AdvanceMonitoringExportTest extends TestCase
{
    use GaAdvanceFixtures;
    use RefreshDatabase;

    private const ROUTE = 'finance.ga-claims.advances.export';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        $this->bootAdvanceFixtures();
    }

    public function test_finance_queues_the_export_with_the_page_queue_and_default_columns(): void
    {
        Queue::fake();
        $this->actingAs($this->advanceFinance);

        $this->getJson(route('exports.definitions.show', AdvanceMonitoringController::EXPORT_KEY))
            ->assertOk()
            ->assertJsonPath('supports_columns', true)
            ->assertJsonFragment(['key' => 'advance_number', 'required' => true]);

        $this->postJson(route(self::ROUTE), ['queue' => 'settled', 'category' => 'PERSONAL'])->assertAccepted();

        $record = ExportJob::sole();
        $this->assertSame(AdvanceMonitoringExport::class, $record->export_class);
        $this->assertSame($this->advanceFinance->id, $record->export_args[0]);
        $this->assertSame(['queue' => 'settled', 'category' => 'PERSONAL'], $record->export_args[1]);
        $this->assertSame(ExportDefinitions::defaultKeys(ExportDefinitions::get(AdvanceMonitoringController::EXPORT_KEY)), $record->export_options['columns']);
        $this->assertNotContains('purpose', $record->export_options['columns'], 'Optional columns stay opt-in.');
    }

    public function test_other_roles_cannot_export_and_invalid_input_is_rejected(): void
    {
        Queue::fake();
        foreach (['purchasing', 'ga', 'employee'] as $role) {
            $this->actingAs($this->advanceUser($role))->postJson(route(self::ROUTE))->assertForbidden();
        }

        $this->actingAs($this->advanceFinance);
        $this->postJson(route(self::ROUTE), ['options' => ['columns' => ['advance_number', 'bank_account']]])->assertUnprocessable();
        $this->postJson(route(self::ROUTE), ['queue' => 'bogus'])->assertUnprocessable();
        $this->postJson(route(self::ROUTE), ['department' => '1'])->assertNotFound();
        $this->assertSame(0, ExportJob::count());
    }

    public function test_export_rows_follow_the_page_filters_and_neutralize_formula_text(): void
    {
        [$openUser] = $this->advanceEmployee('=HYPERLINK("http://example.test")');
        $open = $this->disbursedAdvance($openUser, transferDate: '2026-11-28');
        [$settledUser] = $this->advanceEmployee('Gita Settled');
        $settled = $this->disbursedAdvance($settledUser);
        $this->submitSettlement($settledUser, $settled, '1000000.00');
        app(GaAdvanceSettlementService::class)->verify($this->advanceFinance, $settled, true);

        $export = new AdvanceMonitoringExport($this->advanceFinance->id, ['queue' => 'needs_settlement']);
        $export->applyOptions(new ExportOptions(['advance_number', 'voucher_number', 'employee', 'disbursed_on', 'status'], 'xlsx', 'finance'));

        $rows = $export->query()->get();
        $this->assertSame([$open->id], $rows->pluck('id')->all());
        $this->assertSame(1, $export->progressTotalRows());
        $this->assertCount(5, $export->headings());

        $mapped = array_values($export->map($rows->first()));
        $this->assertSame($open->claim_number, $mapped[0]);
        $this->assertSame($open->paymentVoucher->voucher_number, $mapped[1]);
        $this->assertStringStartsWith("'", (string) $mapped[2], 'Formula-like text is neutralized.');
        $this->assertSame('2026-11-28', $mapped[3]);
        $this->assertSame(__('ga.advance.state.open'), $mapped[4]);
    }

    public function test_advance_monitoring_supports_ssr_catalog_preview_count_search_suggestions_and_presets(): void
    {
        [$openUser] = $this->advanceEmployee('Rina Suryani');
        $open = $this->disbursedAdvance($openUser, transferDate: '2026-11-28');
        [$settledUser] = $this->advanceEmployee('Gita Settled');
        $settled = $this->disbursedAdvance($settledUser);
        $this->submitSettlement($settledUser, $settled, '1000000.00');
        app(GaAdvanceSettlementService::class)->verify($this->advanceFinance, $settled, true);

        // Index embeds static catalog so the modal opens without an extra definition round-trip
        $this->actingAs($this->advanceFinance)
            ->get(route('finance.ga-claims.advances.index'))
            ->assertOk()
            ->assertSee('data-initial-definition=', false)
            ->assertSee('finance.ga-advances', false);

        // Preview count supports finance.ga-advances across queues, filters, and fails closed for other roles/bad department
        $this->actingAs($this->advanceFinance)
            ->postJson(route('exports.preview-count'), [
                'export_key' => AdvanceMonitoringController::EXPORT_KEY,
                'queue' => 'needs_settlement',
            ])
            ->assertOk()
            ->assertJsonPath('total_rows', 1)
            ->assertJsonPath('is_empty', false);

        $this->actingAs($this->advanceFinance)
            ->postJson(route('exports.preview-count'), [
                'export_key' => AdvanceMonitoringController::EXPORT_KEY,
                'queue' => 'all',
            ])
            ->assertOk()
            ->assertJsonPath('total_rows', 2);

        $this->actingAs($this->advanceFinance)
            ->postJson(route('exports.preview-count'), [
                'export_key' => AdvanceMonitoringController::EXPORT_KEY,
                'department' => '1',
            ])
            ->assertNotFound();

        $this->actingAs($this->advanceUser('purchasing'))
            ->postJson(route('exports.preview-count'), [
                'export_key' => AdvanceMonitoringController::EXPORT_KEY,
            ])
            ->assertForbidden();

        // Search suggestions return matching advance claims + distinct employees and report exhaustive meta
        $suggestions = $this->actingAs($this->advanceFinance)
            ->getJson(route('exports.search-suggestions', [
                'export_key' => AdvanceMonitoringController::EXPORT_KEY,
                'queue' => 'needs_settlement',
            ]))
            ->assertOk()
            ->assertJsonPath('meta.exhaustive', true)
            ->json('data');

        $values = array_column($suggestions, 'value');
        $this->assertContains($open->claim_number, $values);
        $this->assertContains('Rina Suryani', $values);
        $this->assertNotContains($settled->claim_number, $values);

        // The zoom behind Search follows the same queue and opens for Finance only
        $zoom = $this->actingAs($this->advanceFinance)
            ->getJson(route('exports.document-lookup', [
                'export_key' => AdvanceMonitoringController::EXPORT_KEY,
                'queue' => 'needs_settlement',
            ]))
            ->assertOk()
            ->json('rows');
        $this->assertContains($open->claim_number, array_column($zoom, 'value'));
        $this->assertNotContains($settled->claim_number, array_column($zoom, 'value'));
        $this->assertContains('Rina Suryani', array_column(array_column($zoom, 'cells'), 'employee'));
        $this->actingAs($this->advanceUser('purchasing'))
            ->getJson(route('exports.document-lookup', ['export_key' => AdvanceMonitoringController::EXPORT_KEY]))
            ->assertForbidden();

        // Invalid/forged department hash fails closed with empty suggestions rather than widening scope
        $this->actingAs($this->advanceFinance)
            ->getJson(route('exports.search-suggestions', [
                'export_key' => AdvanceMonitoringController::EXPORT_KEY,
                'department' => '1',
            ]))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->advanceUser('purchasing'))
            ->getJson(route('exports.search-suggestions', [
                'export_key' => AdvanceMonitoringController::EXPORT_KEY,
            ]))
            ->assertForbidden();

        // Saving and listing a preset on finance.ga-advances validates filters cleanly
        $this->actingAs($this->advanceFinance)
            ->postJson(route('export-presets.store'), [
                'export_key' => AdvanceMonitoringController::EXPORT_KEY,
                'name' => 'Open Personal Advances',
                'columns' => ['advance_number', 'voucher_number', 'employee'],
                'format' => 'xlsx',
                'filters' => ['queue' => 'needs_settlement', 'category' => 'PERSONAL'],
            ])
            ->assertCreated()
            ->assertJsonPath('filters.queue', 'needs_settlement')
            ->assertJsonPath('filters.category', 'PERSONAL');

        $this->actingAs($this->advanceFinance)
            ->getJson(route('export-presets.index', ['export_key' => AdvanceMonitoringController::EXPORT_KEY]))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
}

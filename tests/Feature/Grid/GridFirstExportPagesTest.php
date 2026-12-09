<?php

namespace Tests\Feature\Grid;

use App\Models\Period;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Grid-First Workspace Contract, PR-2: the export-only list pages (Purchasing Quotations, Purchasing
 * Shipments, Supplier PO, QC Inspection History) drop the filter bar and page header; the grid command
 * bar carries Find and Export, and deep links land in filter cells or scope chips.
 */
class GridFirstExportPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $supplier;

    private User $qc;

    protected function setUp(): void
    {
        parent::setUp();

        $active = ['is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE];
        $this->purchasing = User::factory()->create(['role' => 'purchasing', ...$active]);
        $this->qc = User::factory()->create(['role' => 'qc', ...$active]);
        // UserFactory grants the import scope to every supplier.
        $this->supplier = User::factory()->create(['role' => 'supplier', 'name' => 'Beta <i>Steel</i>', ...$active]);
    }

    /** @return array<string, mixed> */
    private function gridConfig(string $html, string $gridId): array
    {
        $start = strpos($html, 'id="'.$gridId.'"');
        $this->assertNotFalse($start, "grid #$gridId rendered");
        $this->assertSame(1, preg_match('/<script type="application\/json" data-adasi-grid-config>(.*?)<\/script>/s', $html, $match, 0, $start));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertGridFirst(string $html, string $gridId, string $exportKey): void
    {
        $this->assertStringNotContainsString('data-adasi-filter-bar', $html);
        $this->assertStringNotContainsString('AdasiFilterBar.bindLive', $html);
        $this->assertStringNotContainsString('ui-page-header', $html);
        $this->assertSame(1, substr_count($html, '<h1'), 'one h1 per page');
        $this->assertStringContainsString('data-grid-command-bar', $html);
        $this->assertStringContainsString('data-adasi-grid-find-toggle', $html);
        $this->assertMatchesRegularExpression('/data-export-quick(="data-export-quick")? data-export-for="'.preg_quote($exportKey, '/').'"/', $html);
        $this->assertStringNotContainsString('variant="primary"', $html);

        // The export designer lives outside the grid section and reads the grid's filters.
        $gridEnd = strpos($html, '</section>', strpos($html, 'id="'.$gridId.'"'));
        $modalAt = strpos($html, 'data-export-grid-source="#'.$gridId.'"');
        $this->assertNotFalse($modalAt);
        $this->assertGreaterThan($gridEnd, $modalAt);
        $this->assertNull($this->gridConfig($html, $gridId)['filterBarSelector']);
    }

    public function test_quotations_list_is_grid_first_and_maps_deep_links(): void
    {
        $period = Period::create(['name' => 'Nov <2026>', 'month' => 11, 'year' => 2026, 'status' => 'open', 'created_by' => $this->purchasing->id]);

        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.quotations.index', [
                'status' => 'accepted',
                'currency' => 'USD',
                'pr_number' => 'REQ/11',
                'supplier_id' => $this->supplier->getRouteKey(),
                'period_id' => $period->id,
                'date_from' => '2026-10',
                'date_to' => '2026-11',
            ]))
            ->assertOk()
            ->getContent();

        $this->assertGridFirst($html, 'purchasingQuotationsGrid', 'purchasing.quotations');
        $this->assertStringNotContainsString('quotationCountBadge', $html);

        $config = $this->gridConfig($html, 'purchasingQuotationsGrid');
        $this->assertSame([
            'status' => ['op' => 'eq', 'val' => 'accepted'],
            'currency' => ['op' => 'eq', 'val' => 'USD'],
            'pr_number' => ['op' => 'contains', 'val' => 'REQ/11'],
        ], $config['initialFilters']);
        $this->assertSame([], $config['initialExtraParams']);

        foreach (['supplier_id' => $this->supplier->getRouteKey(), 'period_id' => (string) $period->id, 'date_from' => '2026-10', 'date_to' => '2026-11'] as $name => $value) {
            $this->assertStringContainsString('<input type="hidden" name="'.$name.'" value="'.$value.'" data-adasi-grid-scope-input>', $html);
        }
        $this->assertStringContainsString('Beta &lt;i&gt;Steel&lt;/i&gt;', $html);
        $this->assertStringContainsString('Nov &lt;2026&gt;', $html);
        $this->assertStringNotContainsString('Nov <2026>', $html);
    }

    public function test_quotations_invalid_month_range_and_raw_supplier_id_are_rejected(): void
    {
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.quotations.index', ['date_from' => '2026-11', 'date_to' => '2026-10']))
            ->assertSessionHasErrors('date_to');

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.quotations.index', ['supplier_id' => (string) $this->supplier->id]))
            ->assertNotFound();
    }

    public function test_shipments_list_is_grid_first_and_keeps_legacy_date_links(): void
    {
        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.shipments.index', [
                'status' => 'submitted',
                'search' => '<SHP/11>',
                'supplier_id' => $this->supplier->getRouteKey(),
                'date_from' => '2026-11-01',
                'date_to' => '2026-11-30',
            ]))
            ->assertOk()
            ->getContent();

        $this->assertGridFirst($html, 'purchasingShipmentsGrid', 'purchasing.shipments');
        $config = $this->gridConfig($html, 'purchasingShipmentsGrid');
        $this->assertSame(['status' => ['op' => 'eq', 'val' => 'submitted']], $config['initialFilters']);
        $this->assertSame('<SHP/11>', $config['initialSearch']);
        $this->assertStringContainsString('value="&lt;SHP/11&gt;"', $html);

        // Legacy date_from/date_to normalize to the start_date/end_date names the grid and export read.
        $this->assertStringContainsString('<input type="hidden" name="start_date" value="2026-11-01" data-adasi-grid-scope-input>', $html);
        $this->assertStringContainsString('<input type="hidden" name="end_date" value="2026-11-30" data-adasi-grid-scope-input>', $html);
        $this->assertStringContainsString('data-adasi-grid-scope-chip="supplier_id"', $html);
    }

    public function test_supplier_po_list_is_grid_first_and_maps_status_and_dates(): void
    {
        $html = $this->actingAs($this->supplier)
            ->get(route('supplier.purchase-orders.index', ['status' => 'overdue', 'start_date' => '2026-11-01']))
            ->assertOk()
            ->getContent();

        $this->assertGridFirst($html, 'supplierPoGrid', 'supplier.po');
        $config = $this->gridConfig($html, 'supplierPoGrid');
        $this->assertSame(['status' => ['op' => 'eq', 'val' => 'overdue']], $config['initialFilters']);
        $this->assertStringContainsString('<input type="hidden" name="start_date" value="2026-11-01" data-adasi-grid-scope-input>', $html);
        $this->assertStringNotContainsString('data-adasi-grid-scope-chip="supplier_id"', $html);
    }

    public function test_qc_status_link_opens_history_with_the_status_filter_cell(): void
    {
        $html = $this->actingAs($this->qc)
            ->get(route('qc.inspections.index', ['status' => 'ng']))
            ->assertOk()
            ->getContent();

        $this->assertGridFirst($html, 'historyTable', 'qc.inspections');
        $this->assertSame(2, substr_count($html, 'data-grid-command-bar'), 'each pane grid has its own command bar');
        $this->assertSame(['status' => ['op' => 'eq', 'val' => 'ng']], $this->gridConfig($html, 'historyTable')['initialFilters']);
        $this->assertSame([], $this->gridConfig($html, 'waitingTable')['initialFilters']);

        // The History tab is selected server-side; no inline tab-switch script.
        $this->assertMatchesRegularExpression('/id="history-tab"[^>]*aria-selected="true"/', $html);
        $this->assertMatchesRegularExpression('/id="waiting-tab"[^>]*aria-selected="false"/', $html);
        $this->assertMatchesRegularExpression('/id="waiting"[^>]*hidden/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="history"[^>]*hidden/', $html);
        $this->assertStringNotContainsString("@push('scripts')", file_get_contents(resource_path('views/qc/inspections/index.blade.php')));
    }

    public function test_qc_without_criteria_opens_the_waiting_queue_and_rejects_unknown_status(): void
    {
        $html = $this->actingAs($this->qc)->get(route('qc.inspections.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="waiting-tab"[^>]*aria-selected="true"/', $html);
        $this->assertMatchesRegularExpression('/id="history"[^>]*hidden/', $html);

        $this->actingAs($this->qc)
            ->get(route('qc.inspections.index', ['status' => 'bogus']))
            ->assertSessionHasErrors('status');
    }
}

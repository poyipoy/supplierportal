<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Services\PrItemAwardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Flush Inter-Supplier workbench: top view tabs drop the redundant command strip, Show Chart sits
 * directly beside the chart title, the Comparison Matrix renders as an Infor LN side-by-side table
 * with its own toolbar (Find, Views, References, Actions, Save, Confirm & Generate PO, Collapse
 * Overview), bounded viewport + 6-button vertical rail, and live status bar with Next Unselected.
 * The card surface keeps its original matrix/indicator tables (see ComparisonDimensionsTest).
 */
class InterSupplierFlushWorkbenchTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
    }

    public function test_flush_page_renders_side_by_side_matrix_relocated_toolbar_and_chart_trigger(): void
    {
        $pr = $this->createRequisition([[], []]);
        $this->createQuotation($pr);

        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.inter-supplier', ['pr_id' => $pr]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-comparison-toolbar="inter-supplier"', $html);
        // The page name survives only as the toolbar's sr-only heading, and the top bar has no redundant commands strip.
        $this->assertMatchesRegularExpression('/data-comparison-toolbar="inter-supplier">\s*<h1 class="tw:sr-only">/', $html);
        $this->assertStringNotContainsString('ui-comparison-toolbar__bar', $html);
        $this->assertMatchesRegularExpression('/class="ui-comparison-zoom ui-comparison-pr-picker">[\s\S]*?data-ui-browse-trigger/', $html);
        // Material zoom sits inside the field and lists the selected PR's items.
        $this->assertMatchesRegularExpression('/class="ui-comparison-zoom ui-workbench360__control--md">\s*[\s\S]*?id="comparisonMaterialFilter"[\s\S]*?data-lookup-entity="comparison_pr_materials"[\s\S]*?data-lookup-proxy-for="#comparisonMaterialFilter"/', $html);

        // Show Chart sits directly beside Price comparison per material inside the chart heading.
        $this->assertMatchesRegularExpression('/class="ui-comparison-chart__title-group">[\s\S]*?id="comparisonChartTitle"[\s\S]*?data-ui-modal-open="#interSupplierChartDialog"/', $html);

        // Side-by-side Flush matrix + 6-button rail replace the flat offer AG Grid while Benchmark AG Grid stays.
        $this->assertStringContainsString('id="interSupplierComparisonMatrix"', $html);
        $this->assertStringContainsString('data-inter-comparison-matrix', $html);
        $this->assertStringContainsString('data-matrix-scroll-rail', $html);
        $this->assertStringContainsString('id="interSupplierBenchmarkGrid"', $html);
        $this->assertStringContainsString('id="interSupplierPoDialog"', $html);
        $this->assertStringNotContainsString('id="interSupplierOfferGrid"', $html);
        $this->assertStringNotContainsString('data-price-indicators', $html);

        // Matrix toolbar carries Find, Views, Actions, Save Selected Offers, and Confirm & Generate PO (no Collapse Overview).
        $this->assertMatchesRegularExpression('/data-matrix-toolbar[\s\S]*?data-matrix-find-toggle[\s\S]*?id="interMatrixViewsMenu"[\s\S]*?id="interMatrixActionsMenu"[\s\S]*?data-inter-award-save[\s\S]*?data-inter-po-open/', $html);
        $this->assertStringNotContainsString('data-matrix-toggle-overview', $html);
        $this->assertMatchesRegularExpression('/form="itemAwardForm"[\s\S]*?name="action"[\s\S]*?value="save"/', $html);
        $this->assertStringContainsString('data-matrix-next-unselected', $html);
    }

    public function test_flush_matrix_has_one_row_per_pr_item_with_side_by_side_suppliers_and_spec_diff(): void
    {
        $pr = $this->createRequisition([[]]);
        $pr->items[0]->forceFill(['shape' => 'Flat', 'thickness' => 30, 'width' => 300, 'length' => 2000, 'd_outer' => null, 'd_inner' => null])->save();
        $pr->load('items');
        $quoteA = $this->createQuotation($pr);
        $quoteA->items[0]->forceFill(['available_thickness' => 28, 'available_width' => 290, 'available_length' => 1800, 'offered_weight_source' => 'estimated'])->save();
        $quoteB = $this->createQuotation($pr, supplier: User::factory()->create(['role' => 'supplier', 'is_active' => true]));
        $quoteB->items[0]->forceFill(['available_thickness' => 30, 'available_width' => 300, 'available_length' => 2000])->save();

        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.inter-supplier', ['pr_id' => $pr]))
            ->assertOk()
            ->getContent();

        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        $xpath = new \DOMXPath($document);

        $rows = $xpath->query('//table[@id="interSupplierComparisonMatrix"]//tr[@data-comparison-row]');
        $this->assertSame(1, $rows->length, 'Side-by-side matrix renders one row per PR item.');

        $offerCells = $xpath->query('.//td[@data-offer-cell]', $rows->item(0));
        $this->assertSame(2, $offerCells->length, 'One compact decision cell per supplier side-by-side.');

        $this->assertStringContainsString('30 × 300 × 2000 mm', $html);
        $this->assertStringContainsString('28 × 290 × 1800 mm', $html);
        $this->assertStringContainsString(__('purchasing.comparison_analytics.matrix_spec_diff'), $html);
        // Only the differing offer shows offered dimensions inline; identical offer keeps the 2-line compact cell.
        $offeredDimNodes = $xpath->query('//table[@id="interSupplierComparisonMatrix"]//*[@data-offered-dimensions]');
        $this->assertSame(1, $offeredDimNodes->length);
    }

    public function test_save_and_po_commands_are_disabled_until_an_offer_is_selected(): void
    {
        $pr = $this->createRequisition([[]]);
        $quote = $this->createQuotation($pr);
        $url = route('purchasing.comparison.inter-supplier', ['pr_id' => $pr]);

        $html = $this->actingAs($this->purchasing)->get($url)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-inter-award-save[^>]*aria-disabled="true"/', $html);
        $this->assertMatchesRegularExpression('/data-inter-po-open[^>]*aria-disabled="true"/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="awards\['.$pr->items[0]->id.'\]"[^>]*\bchecked\b/', $html);

        app(PrItemAwardService::class)->awardItem($pr->items[0], $quote->items[0], $this->purchasing);

        $html = $this->actingAs($this->purchasing)->get($url)->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/data-inter-award-save[^>]*aria-disabled="true"/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-inter-po-open[^>]*aria-disabled="true"/', $html);
        $this->assertMatchesRegularExpression('/name="awards\['.$pr->items[0]->id.'\]"[^>]*\bchecked\b/', $html);
    }
}

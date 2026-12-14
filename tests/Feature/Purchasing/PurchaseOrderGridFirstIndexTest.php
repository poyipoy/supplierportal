<?php

namespace Tests\Feature\Purchasing;

use App\Models\SupplierScope;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Grid-First Workspace Contract, PR-1 pilot: the Purchase Orders list has no filter bar or page header;
 * the grid command bar carries search, export and Consolidate, and deep links land in the grid.
 */
class PurchaseOrderGridFirstIndexTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE, 'name' => 'Alpha <b>Metals</b>']);
        SupplierScope::query()->updateOrCreate(['supplier_id' => $this->supplier->id, 'scope' => 'import']);
    }

    /** @return array<string, mixed> */
    private function gridConfig(string $html): array
    {
        $this->assertSame(1, preg_match('/<script type="application\/json" data-adasi-grid-config>(.*?)<\/script>/s', $html, $match));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_list_is_grid_first_with_commands_in_the_grid_and_no_filter_bar(): void
    {
        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('data-adasi-filter-bar', $html);
        $this->assertStringNotContainsString('id="filter_status"', $html);
        $this->assertStringNotContainsString('AdasiFilterBar.bindLive', $html);
        $this->assertStringNotContainsString('ui-page-header', $html);
        $this->assertMatchesRegularExpression('/<h1 class="[^"]*">Purchase Orders<\/h1>/', $html);
        $this->assertSame(1, substr_count($html, '<h1'));

        $this->assertStringContainsString('data-grid-command-bar', $html);
        $this->assertStringContainsString('data-adasi-grid-find-toggle', $html);
        $this->assertMatchesRegularExpression('/data-export-quick(="data-export-quick")? data-export-for="purchasing.po"/', $html);
        $this->assertStringContainsString('href="'.route('purchasing.purchase-orders.consolidate-awards').'" role="menuitem"', $html);
        $this->assertStringNotContainsString('variant="primary"', $html);

        // The export designer lives outside the grid section and reads the grid's filters.
        $gridEnd = strpos($html, '</section>', strpos($html, 'id="poGrid"'));
        $modalAt = strpos($html, 'data-export-triggers="external"');
        $this->assertNotFalse($modalAt);
        $this->assertGreaterThan($gridEnd, $modalAt);
        $this->assertStringContainsString('data-export-grid-source="#poGrid"', $html);

        $config = $this->gridConfig($html);
        $this->assertSame([], $config['initialFilters']);
        $this->assertNull($config['filterBarSelector']);
    }

    public function test_status_deep_link_lands_in_the_status_filter_cell(): void
    {
        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.index', ['status' => 'waiting_qc']))
            ->assertOk()
            ->getContent();

        $config = $this->gridConfig($html);
        $this->assertSame(['status' => ['op' => 'eq', 'val' => 'waiting_qc']], $config['initialFilters']);
        $this->assertArrayNotHasKey('status', $config['initialExtraParams']);
        $this->assertStringNotContainsString('data-adasi-grid-scope-chip="status"', $html);
    }

    public function test_invalid_status_is_rejected_as_before(): void
    {
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.index', ['status' => 'bogus']))
            ->assertSessionHasErrors('status');
    }

    public function test_supplier_and_created_date_links_become_escaped_scope_chips(): void
    {
        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.index', [
                'supplier_id' => $this->supplier->getRouteKey(),
                'start_date' => '2026-11-01',
                'end_date' => '2026-11-30',
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('<input type="hidden" name="supplier_id" value="'.$this->supplier->getRouteKey().'" data-adasi-grid-scope-input>', $html);
        $this->assertStringContainsString('data-adasi-grid-scope-chip="supplier_id"', $html);
        $this->assertStringContainsString('Alpha &lt;b&gt;Metals&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('Alpha <b>Metals</b>', $html);
        $this->assertStringContainsString('<input type="hidden" name="start_date" value="2026-11-01" data-adasi-grid-scope-input>', $html);
        $this->assertStringContainsString('<input type="hidden" name="end_date" value="2026-11-30" data-adasi-grid-scope-input>', $html);
    }

    public function test_raw_supplier_id_is_not_found(): void
    {
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.index', ['supplier_id' => (string) $this->supplier->id]))
            ->assertNotFound();
    }

    public function test_search_link_marks_find_active_with_the_escaped_value(): void
    {
        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.index', ['search' => '<PO/05>']))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/aria-haspopup="dialog"\s+aria-controls="poGrid-search"\s+aria-pressed="true"/', $html);
        $this->assertStringContainsString('value="&lt;PO/05&gt;"', $html);
        $this->assertSame('<PO/05>', $this->gridConfig($html)['initialSearch']);
    }
}

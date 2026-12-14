<?php

namespace Tests\Feature\Architecture;

use App\Http\Controllers\LocalGoodsReceiptTableController;
use Illuminate\Support\Facades\Blade;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class InforTableNameStripingContractTest extends TestCase
{
    public function test_css_defines_hybrid_index_row_striping_and_detail_column_band_tokens(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));
        $this->assertNotFalse($css);

        $utilitiesPos = strpos($css, '@import "tailwindcss/utilities.css"');
        $colRulePos = strpos($css, '.ui-col-data-name');
        $this->assertNotFalse($utilitiesPos);
        $this->assertNotFalse($colRulePos);
        $this->assertLessThan($utilitiesPos, $colRulePos, '.ui-col-data-name rules must precede Tailwind utilities');

        foreach (['--ui-table-row-stripe-bg', '--ui-table-col-name-bg', '--ui-table-row-hover-bg'] as $token) {
            $this->assertStringContainsString($token.':', $css);
        }

        $this->assertStringContainsString(':where(.ui-data-table table, .ui-table):where(:not(.ui-quotation-readonly):not(.ui-table--striped):not(:has(.ui-col-data-name))) > tbody > tr:where(:not(:has(> td[colspan]:only-child))):nth-of-type(even) > :is(td, th)', $css);
        $this->assertStringContainsString(':where(.ui-data-table table, .ui-table) > tbody > tr:where(:not(:has(> td[colspan]:only-child))) > :is(td, th).ui-col-data-name', $css);
        $this->assertStringNotContainsString('td.dt-empty', $css);
        $this->assertStringContainsString('background-color: var(--ui-table-cell-bg, var(--md-surface));', $css);
        $this->assertMatchesRegularExpression('/@media print\s*\{[^}]*--ui-table-row-stripe-bg:\s*var\(--md-surface\);[^}]*--ui-table-col-name-bg:\s*var\(--md-surface\);/s', $css);
    }

    public function test_index_queue_and_dashboard_views_use_pure_full_row_striping_without_col_data_name(): void
    {
        $indexFiles = [
            'resources/views/purchasing/po/index.blade.php',
            'resources/views/purchasing/pr/index.blade.php',
            'resources/views/purchasing/shipments/index.blade.php',
            'resources/views/purchasing/claims/index.blade.php',
            'resources/views/purchasing/periods/index.blade.php',
            'resources/views/supplier/po/index.blade.php',
            'resources/views/supplier/price-history/index.blade.php',
            'resources/views/qc/inspections/index.blade.php',
            'resources/views/admin/users/index.blade.php',
            'resources/views/admin/auth-audit-logs/index.blade.php',
            'resources/views/admin/material-hs-code/_script.blade.php',
            'resources/views/purchasing/quotations/index.blade.php',
            'resources/views/purchasing/reference-prices/_content.blade.php',
            'resources/views/purchasing/conversations/index.blade.php',
            'resources/views/purchasing/dashboard.blade.php',
            'resources/views/purchasing/local-vendors/index.blade.php',
            'resources/views/purchasing/import-suppliers/_queue_content.blade.php',
            'resources/views/purchasing/supplier-audits/_queue_content.blade.php',
            'resources/views/purchasing/drp/supplier.blade.php',
            'resources/views/purchasing/drp/ga.blade.php',
            'resources/views/purchasing/drp/_paid_table_content.blade.php',
            'resources/views/local-invoices/table.blade.php',
            'resources/views/accounting/invoices/index.blade.php',
            'resources/views/finance/invoices/index.blade.php',
            'resources/views/finance/master-invoices/_content.blade.php',
            'resources/views/local-supplier/invoices/index.blade.php',
            'resources/views/payment-vouchers/index.blade.php',
            'resources/views/payment-vouchers/_content.blade.php',
            'resources/views/finance/local-procurement/index.blade.php',
            'resources/views/finance/vendors/index.blade.php',
            'resources/views/finance/overpayments/index.blade.php',
            'resources/views/finance/ga-claims/index.blade.php',
            'resources/views/finance/ga-claims/advances/_content.blade.php',
            'resources/views/dept-head/approvals/_content.blade.php',
            'resources/views/ga/approvals/_content.blade.php',
            'resources/views/finance/drp/ga.blade.php',
            'resources/views/finance/drp/supplier.blade.php',
            'resources/views/finance/drp/_paid_table_content.blade.php',
            'resources/views/purchasing/po/consolidate-awards.blade.php',
            'resources/views/finance/dashboard.blade.php',
            'resources/views/employee/claims/index.blade.php',
            'resources/views/ga/dashboard.blade.php',
            'resources/views/ga/employees/index.blade.php',
            'resources/views/local-supplier/supplier-audits/index.blade.php',
            'resources/views/supplier/quotations/index.blade.php',
            'resources/views/supplier/requests/index.blade.php',
            'resources/views/supplier/conversations/index.blade.php',
            'resources/views/supplier/goods-locations/index.blade.php',
            'resources/views/supplier/dashboard.blade.php',
            'resources/views/shared/outstanding-materials/_table.blade.php',
            'resources/views/admin/announcements/index.blade.php',
            'resources/views/admin/maintenance/index.blade.php',
            'resources/views/qc/dashboard.blade.php',
            'resources/views/supplier-registrations/_attempts_content.blade.php',
            'resources/views/exports/index.blade.php',
            'resources/views/local-supplier/purchase-orders/index.blade.php',
        ];

        foreach ($indexFiles as $relativePath) {
            $contents = file_get_contents(base_path($relativePath));
            $this->assertNotFalse($contents, "Missing file [$relativePath]");
            $this->assertStringNotContainsString('ui-col-data-name', $contents, "Index/Queue/Dashboard table [$relativePath] must use pure full-row alternating striping without .ui-col-data-name");
        }
    }

    public function test_detail_satellite_and_comparison_tables_mark_per_column_data_names_while_excluded_matrices_stay_flat(): void
    {
        $requiredDetailFiles = [
            'resources/views/purchasing/po/show.blade.php',
            'resources/views/supplier/po/show.blade.php',
            'resources/views/supplier/requests/show.blade.php',
            'resources/views/quotations/_items_readonly_table.blade.php',
            'resources/views/purchasing/quotations/show.blade.php',
            'resources/views/purchasing/comparison/_inter_supplier_content.blade.php',
            'resources/views/purchasing/comparison/_historical_pr_mode.blade.php',
            'resources/views/purchasing/comparison/_price_indicators.blade.php',
            'resources/views/local-supplier/purchase-orders/show.blade.php',
            'resources/views/qc/inspections/show.blade.php',
            'resources/views/purchasing/import-suppliers/show.blade.php',
            'resources/views/admin/maintenance/show.blade.php',
            'resources/views/partials/vendor-change-request-details.blade.php',
            'resources/views/supplier-audits/_answers-readonly.blade.php',
            'resources/views/procurement/_reference_snapshot_panel.blade.php',
            'resources/views/shipments/_mtc_section.blade.php',
            'resources/views/finance/local-procurement/_gr_table.blade.php',
            'resources/js/local-po-gr-table.js',
        ];

        foreach ($requiredDetailFiles as $relativePath) {
            $contents = file_get_contents(base_path($relativePath));
            $this->assertNotFalse($contents, "Missing file [$relativePath]");
            $this->assertStringContainsString('ui-col-data-name', $contents, "Expected .ui-col-data-name in Detail/Satellite/Comparison file [$relativePath]");
        }

        $localDetailGridFiles = [
            'resources/views/purchasing/po/show.blade.php',
            'resources/views/purchasing/pr/show.blade.php',
            'resources/views/admin/requisitions/show.blade.php',
            'resources/views/purchasing/shipments/show.blade.php',
            'resources/views/supplier/shipments/show.blade.php',
            'resources/views/purchasing/drp/show.blade.php',
            'resources/views/finance/drp/show.blade.php',
            'resources/views/finance/invoices/show.blade.php',
            'resources/views/local-invoices/detail.blade.php',
            'resources/views/finance/vendors/show.blade.php',
            'resources/views/purchasing/local-vendors/show.blade.php',
            'resources/views/local-supplier/vendor-profile/show.blade.php',
            'resources/views/supplier-contact/_history.blade.php',
            'resources/views/purchasing/comparison/_historical_content.blade.php',
            'resources/views/purchasing/comparison/_inter_supplier_content.blade.php',
        ];

        foreach ($localDetailGridFiles as $relativePath) {
            $contents = file_get_contents(base_path($relativePath));
            $this->assertNotFalse($contents, "Missing file [$relativePath]");
            $this->assertStringContainsString('variant="detail"', $contents, "Local detail grid [$relativePath] must use detail variant striping");
            $this->assertStringContainsString('mode="local"', $contents, "Local detail grid [$relativePath] must use mode=\"local\"");
        }

        // Price comparison grids mark their data-name column through the column definition; the detail variant
        // turns `nameColumn` into `.ui-col-data-name` (resources/js/grid/adasi-ag-columns.js).
        $comparisonGridBuilder = file_get_contents(base_path('app/Support/Grid/PriceComparisonLocalGrids.php'));
        $this->assertNotFalse($comparisonGridBuilder);
        $this->assertStringContainsString("'nameColumn' => true", $comparisonGridBuilder);

        foreach (['resources/views/purchasing/po/show.blade.php', 'resources/views/supplier/po/show.blade.php'] as $multiPrFile) {
            $contents = file_get_contents(base_path($multiPrFile));
            $this->assertNotFalse($contents);
            $this->assertStringContainsString('<tbody class="ui-po-group-banner">', $contents, "Multi-PR banner row in [$multiPrFile] must live in its own tbody");
        }

        $excludedFiles = [
            'resources/views/purchasing/pr/create.blade.php',
            'resources/views/purchasing/pr/edit.blade.php',
            'resources/views/supplier/quotations/create.blade.php',
            'resources/views/admin/exchange-rates/_annual_matrix.blade.php',
            'resources/views/finance/local-procurement/_import_gr_modal.blade.php',
            'resources/views/finance/local-procurement/_import_po_modal.blade.php',
            'resources/views/purchasing/pr/_import.blade.php',
            'resources/views/layouts/app.blade.php',
            'resources/views/profile/partials/density-preview.blade.php',
        ];

        foreach ($excludedFiles as $relativePath) {
            $contents = file_get_contents(base_path($relativePath));
            $this->assertNotFalse($contents);
            $this->assertStringNotContainsString('ui-col-data-name', $contents, "Excluded form/layout/preview table [$relativePath] must not carry .ui-col-data-name");
        }
    }

    public function test_blade_templates_never_use_col_data_name_with_legacy_tailwind_palettes(): void
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views')));
        $offenders = [];

        foreach ($iterator as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            if ($contents === false || ! str_contains($contents, 'ui-col-data-name')) {
                continue;
            }
            foreach (explode("\n", $contents) as $lineNo => $line) {
                if (! str_contains($line, 'ui-col-data-name')) {
                    continue;
                }
                if (preg_match('/tw:(?:bg|border)-(?:white|slate-\d+)/', $line)) {
                    $offenders[] = $file->getFilename().':'.($lineNo + 1).' '.$line;
                }
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_ag_grid_shell_and_css_enforce_hybrid_striping_variant_contract(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));
        $this->assertNotFalse($css);

        $utilitiesPos = strpos($css, '@import "tailwindcss/utilities.css"');
        $agGridPos = strpos($css, '.ui-ag-grid[data-grid-variant="index"]');
        $this->assertNotFalse($utilitiesPos);
        $this->assertNotFalse($agGridPos);
        $this->assertLessThan($utilitiesPos, $agGridPos, '.ui-ag-grid striping rules must precede Tailwind utilities');

        $this->assertStringContainsString('.ui-ag-grid[data-grid-variant="index"]', $css);
        $this->assertStringContainsString('--ag-odd-row-background-color: var(--ui-table-row-stripe-bg);', $css);
        $this->assertStringContainsString('.ui-ag-grid[data-grid-variant="detail"]', $css);
        $this->assertStringContainsString('.ui-ag-grid[data-grid-variant="detail"] .ag-row:not(.ag-row-hover):not(.ag-row-selected):not(.ui-ag-row--mmt-active):not(.ui-ag-row--totals) .ag-cell.ui-col-data-name', $css);
        $this->assertStringContainsString('background-color: var(--ui-table-col-name-bg);', $css);

        $themeJs = file_get_contents(resource_path('js/grid/adasi-ag-theme.js'));
        $this->assertNotFalse($themeJs);
        $this->assertStringContainsString("oddRowBackgroundColor: resolvedVariant === 'index'", $themeJs);
        $this->assertStringContainsString('var(--ui-table-row-stripe-bg)', $themeJs);
        $this->assertStringContainsString('var(--md-surface)', $themeJs);

        $indexHtml = Blade::render('<x-ui.ag-grid id="poIndexGrid" variant="index" data-url="/grid/po" :columns="[]" />');
        $this->assertStringContainsString('data-adasi-ag-grid', $indexHtml);
        $this->assertStringContainsString('data-grid-variant="index"', $indexHtml);

        $detailHtml = Blade::render('<x-ui.ag-grid id="poDetailGrid" variant="detail" data-url="/grid/po-items" :columns="[]" />');
        $this->assertStringContainsString('data-adasi-ag-grid', $detailHtml);
        $this->assertStringContainsString('data-grid-variant="detail"', $detailHtml);

        $vsBestBlade = file_get_contents(resource_path('views/purchasing/comparison/_vs_best_content.blade.php')) ?: '';
        $this->assertStringContainsString('variant="detail"', $vsBestBlade);
        $grBlade = file_get_contents(resource_path('views/finance/local-procurement/_gr_table.blade.php')) ?: '';
        $this->assertStringContainsString('variant="detail"', $grBlade);
        $grColumns = LocalGoodsReceiptTableController::gridColumnDefinitions(readOnly: false);
        $descCol = collect($grColumns)->firstWhere('field', 'description');
        $this->assertTrue((bool) ($descCol['nameColumn'] ?? false), 'Local GR description column must enable nameColumn for detail Hybrid Striping');

        foreach ([
            'resources/views/purchasing/po/_mmt_satellite_content.blade.php',
            'resources/views/finance/local-procurement/_mmt_satellite_content.blade.php',
        ] as $satelliteView) {
            $blade = file_get_contents(base_path($satelliteView)) ?: '';
            $this->assertStringContainsString('variant="detail"', $blade);
            $this->assertStringContainsString('mode="local"', $blade);
        }

        foreach ([
            'resources/views/local-invoices/table.blade.php',
            'resources/views/finance/local-procurement/index.blade.php',
            'resources/views/local-supplier/purchase-orders/index.blade.php',
            'resources/views/finance/drp/supplier.blade.php',
            'resources/views/finance/drp/ga.blade.php',
            'resources/views/finance/drp/_paid_table_content.blade.php',
            'resources/views/purchasing/po/consolidate-awards.blade.php',
            'resources/views/purchasing/quotations/index.blade.php',
            'resources/views/purchasing/reference-prices/_content.blade.php',
            'resources/views/shared/outstanding-materials/_table.blade.php',
            'resources/views/payment-vouchers/_content.blade.php',
            'resources/views/purchasing/local-vendors/index.blade.php',
            'resources/views/purchasing/supplier-audits/_queue_content.blade.php',
            'resources/views/purchasing/drp/supplier.blade.php',
            'resources/views/purchasing/drp/ga.blade.php',
            'resources/views/purchasing/drp/_paid_table_content.blade.php',
            'resources/views/finance/ga-claims/index.blade.php',
            'resources/views/finance/ga-claims/advances/_content.blade.php',
            'resources/views/dept-head/approvals/_content.blade.php',
            'resources/views/ga/approvals/_content.blade.php',
            'resources/views/employee/claims/index.blade.php',
            'resources/views/ga/employees/index.blade.php',
            'resources/views/finance/overpayments/index.blade.php',
            'resources/views/finance/vendors/index.blade.php',
            'resources/views/supplier-registrations/_attempts_content.blade.php',
        ] as $pr09IndexGridView) {
            $blade = file_get_contents(base_path($pr09IndexGridView)) ?: '';
            $this->assertStringContainsString('<x-ui.ag-grid', $blade, "Expected <x-ui.ag-grid> in [$pr09IndexGridView]");
            $this->assertStringContainsString('variant="index"', $blade, "Index grid [$pr09IndexGridView] must enforce variant=\"index\"");
        }
    }
}

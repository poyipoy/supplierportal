<?php

namespace Tests\Feature\Architecture;

use Tests\TestCase;

class TableCoreUiContractTest extends TestCase
{
    public function test_all_custom_layout_datatables_pages_restore_page_length_in_bottom_start(): void
    {
        $migratedPages = [
            'resources/views/admin/auth-audit-logs/index.blade.php' => ['admin.auth_audit_logs'],
            'resources/views/admin/material-hs-code/index.blade.php' => ['admin.material_masters', 'admin.hs_code_rules'],
            'resources/views/admin/users/index.blade.php' => ['admin.users'],
            'resources/views/purchasing/comparison/_vs_best_content.blade.php' => ['purchasing.comparison.vs_best'],
            'resources/views/purchasing/po/index.blade.php' => ['purchasing.purchase_orders'],
            'resources/views/purchasing/pr/index.blade.php' => ['purchasing.purchase_requisitions'],
            'resources/views/purchasing/shipments/index.blade.php' => ['purchasing.shipments'],
            'resources/views/supplier/quotations/period.blade.php' => ['supplier.quotations.period'],
            'resources/views/supplier/shipments/index.blade.php' => ['supplier.shipments'],
        ];

        $totalChecked = 0;

        foreach ($migratedPages as $relativePath => $tableKeys) {
            $content = file_get_contents(base_path($relativePath));
            $this->assertNotFalse($content, "Missing file [{$relativePath}]");
            $this->assertStringNotContainsString('new DataTable(', $content);

            foreach ($tableKeys as $key) {
                $this->assertStringContainsString('table-key="'.$key.'"', $content, "Expected AG Grid table-key [{$key}] in [{$relativePath}]");
                $totalChecked++;
            }
        }

        $this->assertSame(10, $totalChecked);
    }

    public function test_datatables_defaults_standardize_search_delay_error_handling_and_scroll_promotion(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertNotFalse($layout);

        $this->assertStringContainsString('searchDelay: 300', $layout);
        $this->assertStringContainsString('lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]]', $layout);
        $this->assertStringContainsString("errorMessage: @js(__('common.states.load_failed'))", $layout);
        $this->assertStringContainsString('window.AdasiDataTables?.promoteScrollRegion?.(wrapper)', $layout);
        $this->assertStringContainsString('window.AdasiDataTables?.restoreScrollRegion?.(wrapper, tableNode)', $layout);

        $grTableJs = file_get_contents(resource_path('js/local-po-gr-table.js'));
        $this->assertNotFalse($grTableJs);
        $this->assertStringContainsString('adasi:ag-grid:action', $grTableJs);
        $this->assertStringNotContainsString('new window.DataTable(', $grTableJs);

        $comparisonScripts = file_get_contents(resource_path('views/purchasing/comparison/_scripts.blade.php'));
        $this->assertNotFalse($comparisonScripts);
        $this->assertStringContainsString('adasi:ag-grid:loaded', $comparisonScripts);
        $this->assertStringNotContainsString('new DataTable(', $comparisonScripts);
        $this->assertStringNotContainsString('Gagal memuat data tabel perbandingan harga.', $comparisonScripts);
    }

    public function test_purchasing_pr_show_pins_leading_no_and_material_columns_without_overlapping_hs_columns(): void
    {
        $blade = file_get_contents(resource_path('views/purchasing/pr/show.blade.php'));
        $this->assertNotFalse($blade);

        $this->assertMatchesRegularExpression(
            '/<th scope="col" class="ui-sticky-col" style="--ui-sticky-col-left:\s*0;[^"]*">\{\{\s*__\(\'purchasing\.copy\.no\'\)\s*\}\}<\/th>\s*'
            .'<th scope="col" class="tw:text-start ui-sticky-col" style="--ui-sticky-col-left:\s*2\.5rem;[^"]*">\{\{\s*__\(\'purchasing\.copy\.material\'\)\s*\}\}<\/th>\s*'
            .'<th scope="col">HS Code<\/th>\s*'
            .'<th scope="col">\{\{\s*__\(\'purchasing\.copy\.hs_status\'\)\s*\}\}<\/th>/s',
            $blade
        );

        $this->assertMatchesRegularExpression(
            '/<td class="[^"]*\bui-sticky-col\b[^"]*" style="--ui-sticky-col-left:\s*0;[^"]*">\{\{\s*\$index \+ 1\s*\}\}<\/td>\s*'
            .'<td class="[^"]*\bui-sticky-col\b[^"]*\bui-col-data-name\b[^"]*" style="--ui-sticky-col-left:\s*2\.5rem;">\{\{\s*\$item->material_name\s*\}\}<\/td>/s',
            $blade
        );
    }

    public function test_auth_audit_logs_has_no_duplicate_nested_scroll_wrapper_inside_data_table(): void
    {
        $blade = file_get_contents(resource_path('views/admin/auth-audit-logs/index.blade.php'));
        $this->assertNotFalse($blade);

        $this->assertStringNotContainsString('ui-data-table__scroll', $blade);
        $this->assertStringContainsString('<x-ui.ag-grid', $blade);
        $this->assertStringContainsString('mode="infinite"', $blade);
        $this->assertStringContainsString('id="authAuditTable"', $blade);
    }

    public function test_design_md_documents_datatables_3_layout_instead_of_legacy_dom_rtip(): void
    {
        $design = file_get_contents(base_path('DESIGN.md'));
        $this->assertNotFalse($design);

        $this->assertStringNotContainsString("dom: 'rtip'", $design);
        $this->assertStringContainsString("layout: { topStart: null, topEnd: null, bottomStart: ['pageLength', 'info'], bottomEnd: 'paging' }", $design);
    }
}

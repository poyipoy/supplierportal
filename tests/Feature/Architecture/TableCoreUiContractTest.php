<?php

namespace Tests\Feature\Architecture;

use Tests\TestCase;

class TableCoreUiContractTest extends TestCase
{
    public function test_all_custom_layout_datatables_pages_restore_page_length_in_bottom_start(): void
    {
        $expectedTables = [
            'resources/views/admin/auth-audit-logs/index.blade.php' => 1,
            'resources/views/admin/material-hs-code/_script.blade.php' => 2,
            'resources/views/admin/users/index.blade.php' => 1,
            'resources/views/purchasing/comparison/_scripts.blade.php' => 1,
            'resources/views/purchasing/po/index.blade.php' => 1,
            'resources/views/purchasing/pr/index.blade.php' => 1,
            'resources/views/purchasing/shipments/index.blade.php' => 1,
            'resources/views/supplier/quotations/period.blade.php' => 1,
            'resources/views/supplier/shipments/index.blade.php' => 1,
        ];

        $totalChecked = 0;

        foreach ($expectedTables as $relativePath => $expectedCount) {
            $content = file_get_contents(base_path($relativePath));
            $this->assertNotFalse($content, "Missing file [{$relativePath}]");

            $matches = preg_match_all(
                '/layout:\s*\{\s*topStart:\s*null,\s*topEnd:\s*null,\s*bottomStart:\s*\[\s*[\'"]pageLength[\'"]\s*,\s*[\'"]info[\'"]\s*\],\s*bottomEnd:\s*[\'"]paging[\'"]\s*,?\s*\}/s',
                $content
            );

            $this->assertSame(
                $expectedCount,
                $matches,
                "Expected {$expectedCount} DataTables layout(s) with bottomStart: ['pageLength', 'info'] in [{$relativePath}]"
            );
            $totalChecked += $matches;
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
        $this->assertStringContainsString('searchDelay: 400', $grTableJs);

        $comparisonScripts = file_get_contents(resource_path('views/purchasing/comparison/_scripts.blade.php'));
        $this->assertNotFalse($comparisonScripts);
        $this->assertStringContainsString("window.AdasiDataTables.handleAjaxError(xhr, error, thrown, 'vsBestTable')", $comparisonScripts);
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
        $this->assertStringContainsString('<x-ui.data-table', $blade);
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

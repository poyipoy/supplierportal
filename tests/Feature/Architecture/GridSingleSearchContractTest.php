<?php

namespace Tests\Feature\Architecture;

use App\Support\JsTranslations;
use Illuminate\Support\Facades\Blade;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class GridSingleSearchContractTest extends TestCase
{
    public function test_ag_grid_component_renders_semantic_shell_without_duplicate_quick_filter_or_compiler_leakage(): void
    {
        $html = Blade::render(<<<'BLADE'
<x-ui.ag-grid
    id="pilotPoGrid"
    title="Purchase Orders"
    description="Active import purchase orders"
    variant="index"
    mode="paginated"
    data-url="/purchasing/purchase-orders/grid"
    filter-bar-selector="#poFilterBar"
    :selectable="true"
    :columns="[
        ['field' => 'po_number', 'headerName' => 'PO Number', 'type' => 'link', 'pinned' => 'left', 'filter' => 'text'],
        ['field' => 'total_idr', 'headerName' => 'Total (IDR)', 'type' => 'money', 'filter' => 'number'],
        ['field' => 'status', 'headerName' => 'Status', 'type' => 'status', 'filter' => 'select'],
        ['field' => 'actions', 'headerName' => 'Action', 'type' => 'actions'],
    ]"
/>
BLADE);

        $this->assertStringContainsString('id="pilotPoGrid"', $html);
        $this->assertStringContainsString('data-adasi-ag-grid', $html);
        $this->assertStringContainsString('data-grid-variant="index"', $html);
        $this->assertStringContainsString('data-grid-mode="paginated"', $html);
        $this->assertStringContainsString('data-adasi-ag-grid-viewport', $html);
        $this->assertStringContainsString('data-adasi-grid-config', $html);
        $this->assertStringContainsString('data-adasi-grid-i18n', $html);
        $this->assertStringContainsString('data-adasi-grid-live', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('role="progressbar"', $html);
        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString('data-adasi-grid-footer', $html);
        $this->assertStringContainsString('data-adasi-grid-bulk-bar', $html);
        $this->assertStringContainsString('tw:bg-surface', $html);
        $this->assertStringContainsString('tw:border-outline', $html);
        $this->assertStringContainsString('tw:shadow-ui-surface', $html);

        // Must never render a duplicate built-in quick-filter search input inside the grid shell.
        $this->assertDoesNotMatchRegularExpression('/<input\b[^>]*type=["\']search["\']/i', $html);
        $this->assertStringNotContainsString('quickFilter', $html);
        $this->assertStringNotContainsString('@slot', $html);
        $this->assertStringNotContainsString('<x-slot', $html);
        $this->assertStringNotContainsString('tw:shadow-ui-1', $html);
        // Strict CSP readiness: viewport must not emit inline style="..." attributes.
        $this->assertDoesNotMatchRegularExpression('/data-adasi-ag-grid-viewport[^>]*\sstyle=/i', $html);
        // Toggle button must use stable visible text + aria-pressed (never contradictory Show/Hide aria-label).
        $this->assertDoesNotMatchRegularExpression('/data-adasi-grid-qbe-toggle[^>]*aria-label=/i', $html);
        // Bulk actions region landmark must disambiguate with grid title for multi-grid pages.
        $this->assertStringContainsString('aria-label="Purchase Orders — Bulk actions"', $html);
    }

    public function test_ag_grid_views_paired_with_filter_bar_never_enable_duplicate_quick_filter(): void
    {
        $viewsRoot = resource_path('views');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($viewsRoot));
        $violations = [];

        foreach ($iterator as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $content = file_get_contents($file->getPathname()) ?: '';
            if (! str_contains($content, '<x-ui.ag-grid') || ! str_contains($content, '<x-ui.filter-bar')) {
                continue;
            }
            if (preg_match('/\bquickFilterText\b|\bsetQuickFilter\b|data-adasi-grid-quick-search/', $content)) {
                $violations[] = $file->getFilename();
            }
        }

        $this->assertSame([], $violations, 'Views using both <x-ui.filter-bar> and <x-ui.ag-grid> must keep a single global search input');

        foreach ([
            'resources/views/local-invoices/table.blade.php' => '#invoiceFilterForm',
            'resources/views/finance/local-procurement/index.blade.php' => '#localPoFilterForm',
            'resources/views/local-supplier/purchase-orders/index.blade.php' => '#supplierPoFilterForm',
            'resources/views/finance/drp/supplier.blade.php' => '#drpSupplierCandidateFilterForm',
            'resources/views/finance/drp/ga.blade.php' => '#drpGaCandidateFilterForm',
            'resources/views/finance/drp/_paid_table_content.blade.php' => '#drpPaidFilterForm',
            'resources/views/purchasing/po/consolidate-awards.blade.php' => '#consolidateAwardsFilterForm',
            'resources/views/purchasing/quotations/index.blade.php' => '#quotationFilterForm',
            'resources/views/purchasing/reference-prices/_content.blade.php' => '#benchmarkRefFilterForm',
            'resources/views/payment-vouchers/_content.blade.php' => '#pvFilterForm',
            'resources/views/purchasing/local-vendors/index.blade.php' => '#localVendorFilterForm',
            'resources/views/purchasing/supplier-audits/_queue_content.blade.php' => '#supplierAuditFilterForm',
            'resources/views/purchasing/drp/_paid_table_content.blade.php' => '#drpPaidFilterForm',
            'resources/views/finance/ga-claims/index.blade.php' => '#gaClaimsFilterForm',
            'resources/views/finance/ga-claims/advances/_content.blade.php' => '#advanceMonitoringFilterForm',
            'resources/views/dept-head/approvals/_content.blade.php' => '#deptHeadApprovalsFilterForm',
            'resources/views/ga/approvals/_content.blade.php' => '#gaApprovalsFilterForm',
            'resources/views/employee/claims/index.blade.php' => '#selfServiceClaimsFilter',
            'resources/views/ga/employees/index.blade.php' => '#gaEmployeesFilterForm',
            'resources/views/finance/overpayments/index.blade.php' => '#overpaymentFilterForm',
            'resources/views/finance/vendors/index.blade.php' => '#financeVendorFilterForm',
            'resources/views/supplier-registrations/_attempts_content.blade.php' => '#registrationAttemptsFilterForm',
        ] as $viewPath => $expectedFilterBar) {
            $source = file_get_contents(base_path($viewPath)) ?: '';
            $this->assertStringContainsString('filter-bar-selector="'.$expectedFilterBar.'"', $source, "Expected [$viewPath] to bind to external filter bar [$expectedFilterBar]");
            $this->assertDoesNotMatchRegularExpression('/\bquickFilterText\b|\bsetQuickFilter\b|data-adasi-grid-quick-search/', $source);
        }
    }

    public function test_grid_js_modules_contain_zero_dangerous_dom_sinks_or_raw_hex_colors(): void
    {
        $gridDir = resource_path('js/grid');
        $this->assertDirectoryExists($gridDir);

        $files = glob($gridDir.'/*.js') ?: [];
        $this->assertNotEmpty($files, 'Expected modular JS files under resources/js/grid/');

        $forbiddenPatterns = [
            '/\.\s*innerHTML\s*=/',
            '/\.\s*outerHTML\s*=/',
            '/\binsertAdjacentHTML\s*\(/',
            '/\bdocument\s*\.\s*write\s*\(/',
            '/\beval\s*\(/',
            '/\bnew\s+Function\s*\(/',
            '/\bAllCommunityModule\b/',
            '/[\'"]#[0-9a-fA-F]{3,8}[\'"]/',
        ];

        $violations = [];
        foreach ($files as $filePath) {
            $source = file_get_contents($filePath) ?: '';
            $lineCount = substr_count($source, "\n") + 1;
            $this->assertLessThan(800, $lineCount, basename($filePath).' must stay below the 800-line maintainability ceiling');

            foreach ($forbiddenPatterns as $pattern) {
                if (preg_match($pattern, $source, $match)) {
                    $violations[] = basename($filePath).' matched forbidden pattern '.$pattern.' ('.$match[0].')';
                }
            }
        }

        $this->assertSame([], $violations);
    }

    public function test_ag_grid_i18n_stays_isolated_per_page_and_outside_global_js_translations(): void
    {
        $allowedPrefixes = ['js.', 'purchasing.js.', 'supplier.js.', 'shipments.js.'];

        foreach (['en', 'id'] as $locale) {
            app()->setLocale($locale);
            JsTranslations::resetCache();
            $globalPayload = JsTranslations::payload();

            foreach (array_keys($globalPayload['messages']) as $key) {
                $this->assertFalse(
                    str_starts_with($key, 'table.'),
                    "Global JsTranslations payload must not include per-page table.* key [{$key}]"
                );
                $matchesAllowed = false;
                foreach ($allowedPrefixes as $prefix) {
                    if (str_starts_with($key, $prefix)) {
                        $matchesAllowed = true;
                        break;
                    }
                }
                $this->assertTrue($matchesAllowed, "Unexpected domain key [{$key}] leaked into global JsTranslations");
            }
        }

        app()->setLocale('en');
        $renderedEn = Blade::render('<x-ui.ag-grid id="i18nGridEn" data-url="/grid/demo" :columns="[]" />');
        $this->assertStringContainsString('data-adasi-grid-i18n', $renderedEn);
        $this->assertStringContainsString('Column Filters', $renderedEn);
        $this->assertStringContainsString('Showing :first to :last of :total results', $renderedEn);

        app()->setLocale('id');
        $renderedId = Blade::render('<x-ui.ag-grid id="i18nGridId" data-url="/grid/demo" :columns="[]" />');
        $this->assertStringContainsString('data-adasi-grid-i18n', $renderedId);
        $this->assertStringContainsString('Filter Kolom', $renderedId);
        $this->assertStringContainsString('Menampilkan :first sampai :last dari :total hasil', $renderedId);
    }
}

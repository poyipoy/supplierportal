<?php

namespace Tests\Feature\Architecture;

use App\Models\LocalGoodsReceipt;
use App\Models\LocalInvoice;
use App\Models\PaymentBatch;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\RegionalDisplayFormatter;
use App\Support\Grid\FinanceDetailLocalGrids;
use App\Support\Grid\MmtSatelliteLocalGrids;
use App\Support\Grid\ProcurementDetailLocalGrids;
use App\Support\Grid\VendorChangeRequestGridBuilder;
use Illuminate\Support\Facades\Gate;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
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
            'resources/views/supplier/requests/index.blade.php' => ['supplier.requests'],
            'resources/views/purchasing/conversations/index.blade.php' => ['purchasing.conversations'],
            'resources/views/supplier/conversations/index.blade.php' => ['supplier.conversations'],
            'resources/views/exports/index.blade.php' => ['exports.history'],
            'resources/views/departments/index.blade.php' => ['departments.index'],
            'resources/views/departments/show.blade.php' => ['departments.members'],
            'resources/views/admin/maintenance/index.blade.php' => ['admin.maintenance'],
            'resources/views/admin/announcements/index.blade.php' => ['admin.announcements'],
            'resources/views/supplier/announcements/index.blade.php' => ['supplier.announcements'],
            'resources/views/local-supplier/information.blade.php' => ['local_supplier.information'],
            'resources/views/supplier/goods-locations/index.blade.php' => ['supplier.goods_locations'],
            'resources/views/supplier/quotations/index.blade.php' => ['supplier.quotations'],
            'resources/views/purchasing/import-suppliers/_queue_content.blade.php' => ['purchasing.import_suppliers'],
            'resources/views/local-supplier/supplier-audits/index.blade.php' => ['local_supplier.supplier_audits'],
            'resources/views/admin/exchange-rates/_content.blade.php' => ['admin.exchange_rates'],
            'resources/views/finance/vendors/index.blade.php' => ['finance.vendors', 'finance.vendor_change_requests'],
            'resources/views/purchasing/local-vendors/index.blade.php' => ['purchasing.local_vendors', 'purchasing.local_vendor_change_requests'],
            'resources/views/finance/approval-settings/index.blade.php' => ['finance.approval_settings.pending_claims'],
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

        $this->assertSame(30, $totalChecked);
    }

    public function test_ag_grid_defaults_replace_legacy_datatables_globals_and_helpers(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertNotFalse($layout);

        $this->assertStringNotContainsString('window.AdasiDataTable', $layout);
        $this->assertStringNotContainsString('cdn.datatables.net', $layout);
        $this->assertStringNotContainsString('AdasiDataTables?.promoteScrollRegion', $layout);
        $this->assertStringNotContainsString('AdasiDataTables?.restoreScrollRegion', $layout);
        $this->assertStringNotContainsString("dom: 'rtip'", $layout);

        $agGridComponent = file_get_contents(resource_path('views/components/ui/ag-grid.blade.php'));
        $this->assertNotFalse($agGridComponent);
        $this->assertStringContainsString('[10, 25, 50, 100]', $agGridComponent);
        $this->assertStringContainsString("__('table.states.error_title')", $agGridComponent);
        $this->assertStringContainsString("__('table.states.error_message')", $agGridComponent);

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
        $this->assertStringContainsString('id="prItemsGrid"', $blade);
        $this->assertStringContainsString('mode="local"', $blade);

        $built = ProcurementDetailLocalGrids::prItems([], app(RegionalDisplayFormatter::class));
        $columns = $built['columns'];
        $this->assertSame('line_no', $columns[0]['field']);
        $this->assertSame('left', $columns[0]['pinned'] ?? null);
        $this->assertTrue($columns[0]['lockPinned'] ?? false);
        $this->assertSame('material_name', $columns[1]['field']);
        $this->assertSame('left', $columns[1]['pinned'] ?? null);
        $this->assertTrue($columns[1]['lockPinned'] ?? false);
        $this->assertTrue($columns[1]['nameColumn'] ?? false);
        $this->assertSame('hs_code', $columns[2]['field']);
        $this->assertArrayNotHasKey('pinned', $columns[2]);
        $this->assertSame('hs_status', $columns[3]['field']);
        $this->assertArrayNotHasKey('pinned', $columns[3]);
    }

    public function test_all_local_and_p3_grid_column_definitions_use_canonical_field_and_filter_contract(): void
    {
        $formatter = app(RegionalDisplayFormatter::class);
        $po = new PurchaseOrder(['currency' => 'USD']);
        $pr = new PurchaseRequisition;
        $batch = new PaymentBatch(['batch_type' => PaymentBatch::TYPE_SUPPLIER]);

        $columnSets = [
            'poMaterialProgress' => ProcurementDetailLocalGrids::poMaterialProgress($po, [], $formatter)['columns'],
            'prItems' => ProcurementDetailLocalGrids::prItems([], $formatter)['columns'],
            'prQuotations' => ProcurementDetailLocalGrids::prQuotations($pr, [], null, 0, $formatter)['columns'],
            'purchasingShipmentItems' => ProcurementDetailLocalGrids::purchasingShipmentItems([], $formatter)['columns'],
            'supplierShipmentItems' => ProcurementDetailLocalGrids::supplierShipmentItems([], $formatter)['columns'],
            'supplierContactHistory' => ProcurementDetailLocalGrids::supplierContactHistory([], $formatter)['columns'],
            'purchasingDrpGroupItems' => FinanceDetailLocalGrids::purchasingDrpGroupItems($batch, [], $formatter)['columns'],
            'financeDrpGroupItems' => FinanceDetailLocalGrids::financeDrpGroupItems($batch, [], $formatter)['columns'],
            'invoiceGrHistories' => FinanceDetailLocalGrids::invoiceGrHistories([], $formatter, true)['columns'],
            'invoicePaymentTransfers' => FinanceDetailLocalGrids::invoicePaymentTransfers([], $formatter)['columns'],
            'vendorBankAccounts' => FinanceDetailLocalGrids::vendorBankAccounts([], $formatter, true)['columns'],
            'mmtLocalGoodsReceipts' => MmtSatelliteLocalGrids::localGoodsReceipts([], 'finance.invoices.show', $formatter)['columns'],
            'mmtLocalInvoices' => MmtSatelliteLocalGrids::localInvoices([], 'finance.invoices.show', $formatter)['columns'],
            'mmtLocalDocuments' => MmtSatelliteLocalGrids::localDocuments([], $formatter)['columns'],
            'mmtPoItems' => MmtSatelliteLocalGrids::poItems($po, [], $formatter)['columns'],
            'mmtPoShipments' => MmtSatelliteLocalGrids::poShipments([], $formatter)['columns'],
            'mmtPoClaims' => MmtSatelliteLocalGrids::poClaims([], $formatter)['columns'],
            'vendorChangeRequests' => (new \ReflectionMethod(VendorChangeRequestGridBuilder::class, 'columnDefinitions'))
                ->invoke(app(VendorChangeRequestGridBuilder::class)),
        ];

        $validFilters = [false, true, 'text', 'number', 'date', 'select'];

        foreach ($columnSets as $name => $columns) {
            $this->assertNotEmpty($columns, "Column set [{$name}] must not be empty");
            foreach ($columns as $idx => $col) {
                $this->assertArrayHasKey('field', $col, "{$name}[{$idx}] must use canonical 'field'");
                $this->assertIsString($col['field']);
                $this->assertNotSame('', trim($col['field']));
                $this->assertArrayNotHasKey('key', $col, "{$name}[{$idx}] must not use legacy 'key'");
                $this->assertArrayNotHasKey('filterable', $col, "{$name}[{$idx}] must not use legacy 'filterable'");
                $this->assertArrayNotHasKey('filterType', $col, "{$name}[{$idx}] must not use legacy 'filterType'");
                if (array_key_exists('filter', $col)) {
                    $this->assertContains($col['filter'], $validFilters, "{$name}[{$idx}] has unsupported filter value");
                }
            }
        }

        // Static guard across all controllers and grid builders: zero legacy column keys remain.
        foreach ([app_path('Support/Grid'), app_path('Http/Controllers')] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            foreach ($it as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $src = file_get_contents($file->getPathname());
                $this->assertNotFalse($src);
                $rel = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
                $this->assertDoesNotMatchRegularExpression("/'filterType'\s*=>/", $src, "{$rel} must use canonical 'filter' instead of 'filterType'");
                $this->assertDoesNotMatchRegularExpression("/'filterable'\s*=>/", $src, "{$rel} must use canonical 'filter' instead of 'filterable'");
                $this->assertDoesNotMatchRegularExpression("/'key'\s*=>[^\n]*'headerName'\s*=>/", $src, "{$rel} must use canonical 'field' instead of 'key'");
            }
        }
    }

    public function test_mmt_local_goods_receipts_guards_invoice_link_by_policy_and_po_progress_history_uses_post_action(): void
    {
        $formatter = app(RegionalDisplayFormatter::class);
        $invoice = new LocalInvoice(['invoice_number' => 'INV-AUTHZ-001', 'supplier_id' => 999]);
        $invoice->id = 42;
        $gr = new LocalGoodsReceipt([
            'gr_number' => 'GR-AUTHZ-001',
            'description' => 'Steel bar',
            'qty' => 10,
            'uom' => 'pcs',
            'status' => 'AVAILABLE',
        ]);
        $gr->id = 7;
        $gr->setRelation('currentInvoice', $invoice);
        $gr->setRelation('latestGrAttachment', null);

        // Unauthorized user (no authenticated actor -> Gate::allows('view', $invoice) is false) must receive plain text, never a link href.
        $guestBuilt = MmtSatelliteLocalGrids::localGoodsReceipts([$gr], 'finance.invoices.show', $formatter);
        $this->assertSame('text', $guestBuilt['rows'][0]['cells']['gr_invoice']['type'] ?? null);
        $this->assertArrayNotHasKey('href', $guestBuilt['rows'][0]['cells']['gr_invoice']);

        // Authorized Finance actor receives the invoice link.
        $finance = (new User)->forceFill(['id' => 1, 'role' => 'finance', 'is_active' => true]);
        $this->actingAs($finance);
        $this->assertTrue(Gate::allows('view', $invoice));
        $financeBuilt = MmtSatelliteLocalGrids::localGoodsReceipts([$gr], 'finance.invoices.show', $formatter);
        $this->assertSame('link', $financeBuilt['rows'][0]['cells']['gr_invoice']['type'] ?? null);
        $this->assertNotEmpty($financeBuilt['rows'][0]['cells']['gr_invoice']['href'] ?? '');

        // PO Material Progress history action must use method POST so adasi-ag-actions dispatches cancelable adasi:ag-grid:action.
        $po = new PurchaseOrder(['currency' => 'USD']);
        $po->id = 11;
        $progressBuilt = ProcurementDetailLocalGrids::poMaterialProgress($po, [[
            'award_id' => 55,
            'award' => 55,
            'material_name' => 'S45C Plate',
            'ordered_qty' => 10,
            'accepted_qty' => 4,
            'in_transit_qty' => 2,
            'arrived_pending_qc_qty' => 1,
            'unresolved_ng_qty' => 0,
            'supplier_controlled_qty' => 3,
            'progress_label' => 'In Progress',
            'progress_tone' => 'info',
        ]], $formatter);
        $this->assertSame('POST', $progressBuilt['rows'][0]['actions'][0]['method'] ?? null);
    }

    public function test_auth_audit_logs_has_no_duplicate_nested_scroll_wrapper_inside_data_table(): void
    {
        $blade = file_get_contents(resource_path('views/admin/auth-audit-logs/index.blade.php'));
        $this->assertNotFalse($blade);

        $this->assertStringNotContainsString('ui-data-table__scroll', $blade);
        $this->assertStringContainsString('<x-ui.ag-grid', $blade);
        $this->assertStringContainsString('mode="records"', $blade); // Infor LN server record window
        $this->assertStringContainsString('id="authAuditTable"', $blade);
    }

    public function test_design_md_documents_ag_grid_architecture_without_legacy_datatables_instructions(): void
    {
        $design = file_get_contents(base_path('DESIGN.md'));
        $this->assertNotFalse($design);

        $this->assertStringNotContainsString("dom: 'rtip'", $design);
        $this->assertStringNotContainsString('cdn.datatables.net', $design);
        $this->assertStringContainsString('<x-ui.ag-grid>', $design);
        $this->assertStringContainsString('App\\Support\\Grid', $design);
    }
}

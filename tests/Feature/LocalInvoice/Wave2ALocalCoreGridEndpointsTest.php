<?php

namespace Tests\Feature\LocalInvoice;

use App\Models\Attachment;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalInvoice;
use App\Models\LocalInvoicePayment;
use App\Models\LocalInvoiceVoucher;
use App\Models\LocalPurchaseOrder;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use App\Models\Supplier;
use App\Models\SupplierOverpaymentRefund;
use App\Models\SupplierScope;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Grid\TableViewRegistry;
use App\Support\ServerTabsResponse;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Wave2ALocalCoreGridEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $accounting;

    private User $finance;

    private User $purchasing;

    private User $admin;

    private User $localSupplierA;

    private User $localSupplierB;

    private User $importSupplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->accounting = User::factory()->create(['role' => 'accounting', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => 'ACTIVE']);

        $this->localSupplierA = $this->createSupplier(['local'], 'PT Alpha Nusantara', 30);
        $this->localSupplierB = $this->createSupplier(['local'], 'PT Beta Logistik', 45);
        $this->importSupplier = $this->createSupplier(['import'], 'Global Import Steel Ltd', 60);
    }

    private function createSupplier(array $scopes, string $companyName, int $paymentTermDays): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => 'ACTIVE']);
        SupplierScope::query()->where('supplier_id', $user->id)->delete();
        foreach ($scopes as $scope) {
            SupplierScope::create(['supplier_id' => $user->id, 'scope' => $scope]);
        }
        Supplier::create([
            'user_id' => $user->id,
            'company_name' => $companyName,
            'address' => 'Jakarta',
            'phone' => '021-5550000',
            'npwp' => '01.234.567.8-901.000',
            'category' => 'Parts',
            'vendor_category' => 'Barang',
            'is_pkp' => true,
            'payment_term_days' => $paymentTermDays,
        ]);

        return $user;
    }

    private function createInvoice(User $supplier, array $overrides = []): LocalInvoice
    {
        $seq = uniqid();

        return LocalInvoice::create(array_merge([
            'supplier_id' => $supplier->id,
            'submission_number' => 'SUB/12/2026/'.$seq,
            'invoice_number' => 'INV-'.$seq,
            'invoice_date' => '2026-10-14',
            'po_source' => 'MANUAL',
            'po_number' => 'PO-'.$seq,
            'currency' => 'IDR',
            'invoice_amount' => '1000000.00',
            'tax_amount' => '110000.00',
            'payment_term_days_snapshot' => 30,
            'status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT,
            'submitted_at' => Carbon::parse('2026-10-14 02:00:00', 'UTC'),
            'due_date' => '2026-11-13',
            'scheduled_payment_date' => null,
            'revision_number' => 1,
        ], $overrides));
    }

    private function createPo(User $supplier, array $overrides = []): LocalPurchaseOrder
    {
        $seq = uniqid();

        return LocalPurchaseOrder::create(array_merge([
            'po_number' => 'LPO-'.$seq,
            'pr_number' => 'PR-'.$seq,
            'supplier_id' => $supplier->id,
            'total_amount' => '15000000.00',
            'currency' => 'IDR',
            'status' => LocalPurchaseOrder::STATUS_OPEN,
            'po_date' => '2026-10-10',
            'source' => LocalPurchaseOrder::SOURCE_MANUAL,
            'created_by' => $this->finance->id,
        ], $overrides));
    }

    private function assertNoRawHtmlInGridData(array $rows): void
    {
        foreach ($rows as $row) {
            foreach ($row['cells'] ?? [] as $colKey => $cell) {
                $this->assertArrayNotHasKey('html', $cell, "Cell [$colKey] must never emit raw HTML key");
                foreach (['formatted', 'label', 'subtitle'] as $textKey) {
                    if (isset($cell[$textKey]) && is_string($cell[$textKey])) {
                        $this->assertDoesNotMatchRegularExpression(
                            '/<(?:span|div|a|button|svg|table|tr|td)\b/i',
                            $cell[$textKey],
                            "Cell [$colKey.$textKey] must not contain rendered HTML tags"
                        );
                    }
                }
            }
        }
    }

    public function test_all_nine_grid_endpoints_enforce_auth_rbac_scope_and_no_store_headers(): void
    {
        $matrix = [
            'accounting.invoices.grid-data' => [
                'allow' => [$this->accounting, $this->finance, $this->admin],
                'deny' => [$this->purchasing, $this->localSupplierA, $this->importSupplier],
            ],
            'accounting.physical-verification.grid-data' => [
                'allow' => [$this->accounting, $this->finance, $this->admin],
                'deny' => [$this->purchasing, $this->localSupplierA, $this->importSupplier],
            ],
            'accounting.payment-schedule.grid-data' => [
                'allow' => [$this->accounting, $this->finance, $this->admin],
                'deny' => [$this->purchasing, $this->localSupplierA, $this->importSupplier],
            ],
            'finance.invoices.grid-data' => [
                'allow' => [$this->finance, $this->admin],
                'deny' => [$this->accounting, $this->purchasing, $this->localSupplierA, $this->importSupplier],
            ],
            'finance.master-invoices.grid-data' => [
                'allow' => [$this->finance, $this->admin],
                'deny' => [$this->accounting, $this->purchasing, $this->localSupplierA, $this->importSupplier],
            ],
            'local-supplier.invoices.grid-data' => [
                'allow' => [$this->localSupplierA],
                'deny' => [$this->importSupplier, $this->accounting, $this->finance, $this->purchasing],
            ],
            'finance.local-procurement.grid-data' => [
                'allow' => [$this->finance, $this->admin],
                'deny' => [$this->accounting, $this->purchasing, $this->localSupplierA, $this->importSupplier],
            ],
            'purchasing.local-procurement.grid-data' => [
                'allow' => [$this->purchasing],
                'deny' => [$this->accounting, $this->finance, $this->localSupplierA, $this->importSupplier],
            ],
            'local-supplier.purchase-orders.grid-data' => [
                'allow' => [$this->localSupplierA],
                'deny' => [$this->importSupplier, $this->accounting, $this->finance, $this->purchasing],
            ],
        ];

        // Unauthenticated -> 401 on JSON for all 9 endpoints BEFORE any actingAs() call
        foreach (array_keys($matrix) as $routeName) {
            $this->getJson(route($routeName))->assertUnauthorized();
        }

        foreach ($matrix as $routeName => $rules) {
            foreach ($rules['allow'] as $actor) {
                $res = $this->actingAs($actor)->getJson(route($routeName))->assertOk();
                $cacheControl = strtolower((string) $res->headers->get('Cache-Control'));
                $this->assertStringContainsString('no-store', $cacheControl, "Route [$routeName] must send Cache-Control: no-store");
                $res->assertJsonPath('meta.version', 1);
            }

            foreach ($rules['deny'] as $actor) {
                $this->actingAs($actor)->getJson(route($routeName))->assertForbidden();
            }
        }
    }

    public function test_accounting_invoice_queues_lock_physical_and_payment_schedule_and_resolve_smart_panel_url(): void
    {
        $waiting = $this->createInvoice($this->localSupplierA, [
            'submission_number' => 'SUB/10/2026/W01',
            'invoice_number' => 'INV_100%_WAIT',
            'invoice_amount' => '1500000.25',
            'tax_amount' => '165000.03',
            'status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT,
        ]);
        $waiting->receipt()->create(['receipt_number' => 'REC-W01', 'issued_at' => now()]);

        $ready = $this->createInvoice($this->localSupplierB, [
            'submission_number' => 'SUB/10/2026/R01',
            'invoice_number' => 'INV-READY-001',
            'invoice_amount' => '2500000.75',
            'tax_amount' => '275000.08',
            'status' => LocalInvoice::STATUS_READY_TO_PAY,
            'scheduled_payment_date' => '2026-10-25',
        ]);

        $paid = $this->createInvoice($this->localSupplierA, [
            'submission_number' => 'SUB/10/2026/P01',
            'invoice_number' => 'INV-PAID-001',
            'invoice_amount' => '500000.00',
            'tax_amount' => '55000.00',
            'status' => LocalInvoice::STATUS_PAID,
            'scheduled_payment_date' => '2026-10-20',
        ]);

        // 1. Accounting main register: BCMath totals + ESCAPE '!' wildcard search + zero raw HTML
        $allRes = $this->actingAs($this->accounting)
            ->getJson(route('accounting.invoices.grid-data'))
            ->assertOk()
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('totals.invoice_amount.raw', '4500001.00');
        $this->assertNoRawHtmlInGridData($allRes->json('data'));

        // Literal % and _ search matches ONLY INV_100%_WAIT (not INV-READY-001)
        $wildcardRes = $this->actingAs($this->accounting)
            ->getJson(route('accounting.invoices.grid-data', ['search' => '100%_']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);
        $this->assertSame($waiting->getRouteKey(), $wildcardRes->json('data.0.id'));
        $this->assertSame('REC-W01', $wildcardRes->json('data.0.cells.submission_number.subtitle'));
        $this->assertSame(
            route('context-panel.show', ['entityType' => 'local-invoice', 'hash' => $waiting->getRouteKey()], false),
            $wildcardRes->json('data.0.meta.smart_panel_url')
        );

        // Raw numeric supplier filter -> 404 (Hashids enforced)
        $this->actingAs($this->accounting)
            ->getJson(route('accounting.invoices.grid-data', ['supplier' => (string) $this->localSupplierA->id]))
            ->assertNotFound();

        // 2. Physical verification lock cannot be bypassed via query param or QBE status filter
        $pvRes = $this->actingAs($this->accounting)
            ->getJson(route('accounting.physical-verification.grid-data', [
                'status' => LocalInvoice::STATUS_PAID,
                'filters' => ['status' => ['op' => 'eq', 'val' => LocalInvoice::STATUS_PAID]],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);
        $this->assertSame($waiting->getRouteKey(), $pvRes->json('data.0.id'));
        $this->assertSame(LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, $pvRes->json('data.0.cells.status.raw'));

        // 3. Payment schedule server-locks payments=true and includes scheduled_payment_date
        $schedRes = $this->actingAs($this->accounting)
            ->getJson(route('accounting.payment-schedule.grid-data'))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);
        $this->assertSame($ready->getRouteKey(), $schedRes->json('data.0.id'));
        $this->assertSame('2026-10-25', $schedRes->json('data.0.cells.scheduled_payment_date.raw'));

        // With history=1, PAID is included alongside READY_TO_PAY
        $this->actingAs($this->accounting)
            ->getJson(route('accounting.payment-schedule.grid-data', ['history' => 1]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2);

        // 4. DocumentChainResolverService emits accounting.invoices.show (never finance.invoices.show) for accounting actors
        $smartPanelRes = $this->actingAs($this->accounting)
            ->getJson(route('context-panel.show', ['entityType' => 'local-invoice', 'hash' => $waiting->getRouteKey()]))
            ->assertOk();
        $invoiceNode = collect($smartPanelRes->json('nodes'))->firstWhere('type', 'INVOICE');
        $this->assertNotNull($invoiceNode);
        $this->assertSame(route('accounting.invoices.show', $waiting, false), $invoiceNode['url']);

        // 5. QBE WIB business-day filter on submitted_at + exact due_date calendar filter + multi-sort max:3 clamping
        $wibBoundaryInv = $this->createInvoice($this->localSupplierA, [
            'invoice_number' => 'INV-WIB-EDGE',
            'submitted_at' => Carbon::parse('2026-10-13 18:30:00', 'UTC'), // 2026-10-14 01:30 WIB
            'due_date' => '2026-12-01',
        ]);
        $this->actingAs($this->accounting)
            ->getJson(route('accounting.invoices.grid-data', [
                'filters' => [
                    'submitted_at' => ['op' => 'eq', 'val' => '2026-10-14'],
                    'due_date' => ['op' => 'eq', 'val' => '2026-12-01'],
                ],
                'sort' => [
                    ['col' => 'due_date', 'dir' => 'asc'],
                    ['col' => 'invoice_amount', 'dir' => 'desc'],
                    ['col' => 'submission_number', 'dir' => 'asc'],
                    ['col' => 'invoice_number', 'dir' => 'desc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $wibBoundaryInv->getRouteKey());
        $this->actingAs($this->accounting)
            ->getJson(route('accounting.invoices.grid-data', [
                'filters' => [
                    'submitted_at' => ['op' => 'eq', 'val' => '2026-10-13'],
                    'due_date' => ['op' => 'eq', 'val' => '2026-12-01'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);
    }

    public function test_finance_invoices_and_master_invoices_grid_and_server_tabs_preserve_contracts(): void
    {
        $unpaid = $this->createInvoice($this->localSupplierA, [
            'invoice_number' => 'INV-FIN-UNPAID',
            'invoice_amount' => '3000000.00',
            'tax_amount' => '330000.00',
            'status' => LocalInvoice::STATUS_UNDER_VERIFICATION,
            'scheduled_payment_date' => '2026-10-28',
        ]);
        $unpaid->receipt()->create(['receipt_number' => 'REC-FIN-01', 'issued_at' => now()]);

        $paid = $this->createInvoice($this->localSupplierB, [
            'invoice_number' => 'INV-FIN-PAID',
            'invoice_amount' => '7000000.00',
            'tax_amount' => '770000.00',
            'status' => LocalInvoice::STATUS_PAID,
            'scheduled_payment_date' => '2026-10-18',
        ]);
        $batch = PaymentBatch::create([
            'batch_number' => 'DRP-W2A-001',
            'batch_type' => 'SUPPLIER',
            'status' => 'FINALIZED',
            'created_by' => $this->finance->id,
        ]);
        $group = PaymentGroup::create([
            'payment_batch_id' => $batch->id,
            'payee_type' => 'supplier',
            'payee_id' => $this->localSupplierB->id,
            'payee_name' => 'PT Beta Logistik',
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'PT Beta Logistik',
            'subtotal_amount' => '7770000.00',
            'net_payment_amount' => '7770000.00',
        ]);
        $payItem = PaymentItem::create([
            'payment_group_id' => $group->id,
            'payable_type' => LocalInvoice::class,
            'payable_id' => $paid->id,
            'amount' => '7770000.00',
        ]);
        $voucher = LocalInvoiceVoucher::create([
            'local_invoice_id' => $paid->id,
            'payment_batch_id' => $batch->id,
            'payment_group_id' => $group->id,
            'payment_item_id' => $payItem->id,
            'voucher_number' => 'VB-W2A-001',
            'voucher_date' => '2026-10-18',
            'payment_method' => 'BANK',
            'supplier_name_snapshot' => 'PT Beta Logistik',
            'bank_name_snapshot' => 'BCA',
            'bank_account_snapshot' => '1234567890',
            'bank_account_holder_snapshot' => 'PT Beta Logistik',
            'invoice_number_snapshot' => $paid->invoice_number,
            'po_number_snapshot' => $paid->po_number,
            'gr_references_snapshot' => 'GR-W2A-001',
            'dpp_snapshot' => '7000000.00',
            'ppn_snapshot' => '770000.00',
            'pph_snapshot' => '0.00',
            'net_payable_snapshot' => '7770000.00',
            'amount' => '7770000.00',
            'terbilang_snapshot' => 'Tujuh juta tujuh ratus tujuh puluh ribu',
            'finalized_by' => $this->finance->id,
            'finalized_at' => '2026-10-18 10:00:00',
        ]);
        $payment = LocalInvoicePayment::create([
            'local_invoice_id' => $paid->id,
            'local_invoice_voucher_id' => $voucher->id,
            'payment_item_id' => $payItem->id,
            'expected_amount' => '7770000.00',
            'actual_paid_total' => '8020000.00',
            'status' => LocalInvoicePayment::STATUS_CORRECTION_REQUIRED,
            'created_by' => $this->finance->id,
            'updated_by' => $this->finance->id,
        ]);
        SupplierOverpaymentRefund::create([
            'local_invoice_payment_id' => $payment->id,
            'local_invoice_id' => $paid->id,
            'supplier_id' => $this->localSupplierB->id,
            'overpayment_amount' => '250000.00',
            'status' => SupplierOverpaymentRefund::STATUS_OPEN,
            'created_by' => $this->finance->id,
        ]);

        // Finance AP Invoices grid-data
        $finRes = $this->actingAs($this->finance)
            ->getJson(route('finance.invoices.grid-data'))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('totals.invoice_amount.raw', '10000000.00');
        $this->assertNoRawHtmlInGridData($finRes->json('data'));

        $paidRow = collect($finRes->json('data'))->firstWhere('id', $paid->getRouteKey());
        $this->assertNotNull($paidRow);
        $this->assertArrayNotHasKey('scheduled_payment_date', $paidRow['cells']);
        $this->assertNotEmpty($paidRow['cells']['status']['badges'] ?? []);

        // Finance Master Invoices grid-data includes scheduled_payment_date & filters payment_status tabs
        $masterAll = $this->actingAs($this->finance)
            ->getJson(route('finance.master-invoices.grid-data'))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2);
        $masterPaidRow = collect($masterAll->json('data'))->firstWhere('id', $paid->getRouteKey());
        $this->assertSame('2026-10-18', $masterPaidRow['cells']['scheduled_payment_date']['raw'] ?? null);

        $masterPaidOnly = $this->actingAs($this->finance)
            ->getJson(route('finance.master-invoices.grid-data', ['payment_status' => 'PAID']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);
        $this->assertSame($paid->getRouteKey(), $masterPaidOnly->json('data.0.id'));

        $masterUnpaidOnly = $this->actingAs($this->finance)
            ->getJson(route('finance.master-invoices.grid-data', ['payment_status' => 'UNPAID']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);
        $this->assertSame($unpaid->getRouteKey(), $masterUnpaidOnly->json('data.0.id'));

        // AdasiServerTabs fragment on finance.master-invoices preserves counts, AG Grid, and export filter IDs
        $tabRes = $this->actingAs($this->finance)
            ->withHeaders([ServerTabsResponse::HEADER => '1', 'Accept' => 'application/json'])
            ->getJson(route('finance.master-invoices', ['payment_status' => 'PAID']))
            ->assertOk()
            ->assertJsonPath('tab', 'PAID')
            ->assertJsonPath('counts.ALL', 2)
            ->assertJsonPath('counts.UNPAID', 1)
            ->assertJsonPath('counts.PAID', 1);

        $tabHtml = (string) $tabRes->json('html');
        $this->assertStringContainsString('data-adasi-ag-grid', $tabHtml);
        $this->assertStringContainsString('data-grid-table-key="finance.master_invoices"', $tabHtml);
        foreach (['invoice-search', 'invoice-status', 'invoice-payment-status', 'invoice-supplier', 'invoice-overpayment-status', 'overdue', 'from', 'to', 'due_from', 'due_to'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $tabHtml, "Master Invoices must preserve filter element #$id for advanced export modal");
        }
    }

    public function test_local_supplier_invoices_grid_enforces_strict_isolation_and_hides_internal_columns(): void
    {
        $ownInvoice = $this->createInvoice($this->localSupplierA, [
            'invoice_number' => 'INV-OWN-001',
            'invoice_amount' => '1250000.00',
            'tax_amount' => '137500.00',
        ]);
        $otherInvoice = $this->createInvoice($this->localSupplierB, [
            'invoice_number' => 'INV-OTHER-999',
            'invoice_amount' => '9999999.00',
            'tax_amount' => '1099999.00',
        ]);

        // Even if supplier attempts to probe another supplier's hash or raw ID, strictly returns own rows only
        $res = $this->actingAs($this->localSupplierA)
            ->getJson(route('local-supplier.invoices.grid-data', ['supplier' => $this->localSupplierB->hash]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('totals.invoice_amount.raw', '1250000.00');

        $row = $res->json('data.0');
        $this->assertSame($ownInvoice->getRouteKey(), $row['id']);
        $this->assertNotSame($otherInvoice->getRouteKey(), $row['id']);
        $this->assertArrayNotHasKey('supplier_name', $row['cells']);
        $this->assertArrayNotHasKey('due_date', $row['cells']);
        $this->assertArrayNotHasKey('scheduled_payment_date', $row['cells']);
        $this->assertNoRawHtmlInGridData($res->json('data'));
    }

    public function test_local_procurement_and_local_supplier_po_grids_support_qbe_sort_totals_and_isolation(): void
    {
        $poA = $this->createPo($this->localSupplierA, [
            'po_number' => 'LPO-ALPHA-001',
            'pr_number' => 'PR_50%_ALPHA',
            'total_amount' => '12000000.50',
            'po_date' => '2026-10-12',
            'status' => LocalPurchaseOrder::STATUS_OPEN,
            'source' => LocalPurchaseOrder::SOURCE_MANUAL,
        ]);
        LocalGoodsReceipt::create([
            'local_purchase_order_id' => $poA->id,
            'gr_number' => 'GR-ALPHA-01',
            'gr_date' => '2026-10-13',
            'qty' => '5.00',
            'uom' => 'pcs',
            'status' => LocalGoodsReceipt::STATUS_AVAILABLE,
            'source' => LocalPurchaseOrder::SOURCE_MANUAL,
            'created_by' => $this->finance->id,
        ]);
        Attachment::create([
            'attachable_type' => LocalPurchaseOrder::class,
            'attachable_id' => $poA->id,
            'file_path' => 'local-po/lpo-alpha-001.pdf',
            'file_name' => 'LPO-ALPHA-001.pdf',
            'file_type' => 'PO_DOCUMENT',
            'uploaded_by' => $this->finance->id,
        ]);

        $poB = $this->createPo($this->localSupplierB, [
            'po_number' => 'LPO-BETA-002',
            'pr_number' => 'PR-BETA-002',
            'total_amount' => '8000000.25',
            'po_date' => '2026-10-15',
            'status' => LocalPurchaseOrder::STATUS_CLOSED,
            'source' => LocalPurchaseOrder::SOURCE_IMPORT,
        ]);

        // 1. Finance & Purchasing index pages remove the 4-card KPI wall while preserving all 4 modals & header actions
        foreach (['finance' => $this->finance, 'purchasing' => $this->purchasing] as $role => $actor) {
            $this->actingAs($actor)
                ->get(route($role.'.local-procurement.index'))
                ->assertOk()
                ->assertSee('id="localPoGrid"', false)
                ->assertSee('data-mmt-resizable="true"', false)
                ->assertSee('id="uploadPoDocumentModal"', false)
                ->assertSee('id="uploadGrBulkModal"', false)
                ->assertSee('id="localPoImportModal"', false)
                ->assertSee('id="localGrImportModal"', false)
                ->assertSee(route($role.'.local-procurement.create'), false)
                ->assertDontSee('ui-metric-card', false);
        }

        // 2. Finance & Purchasing grid-data: BCMath totals, multi-sort, QBE filtering, Hashid 404
        $finGrid = $this->actingAs($this->finance)
            ->getJson(route('finance.local-procurement.grid-data', [
                'sort' => [
                    ['col' => 'total_amount', 'dir' => 'asc'],
                    ['col' => 'po_number', 'dir' => 'desc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('totals.total_amount.raw', '20000000.75')
            ->assertJsonPath('data.0.id', $poB->getRouteKey())
            ->assertJsonPath('data.1.id', $poA->getRouteKey());
        $this->assertNoRawHtmlInGridData($finGrid->json('data'));

        // Wildcard search ESCAPE '!' matches literal PR_50%_ALPHA only
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.local-procurement.grid-data', ['search' => '50%_']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poA->getRouteKey());

        // QBE active_gr_count >= 1 + supplier_name contains Alpha
        $this->actingAs($this->finance)
            ->getJson(route('finance.local-procurement.grid-data', [
                'filters' => [
                    'active_gr_count' => ['op' => 'gte', 'val' => '1'],
                    'supplier_name' => ['op' => 'contains', 'val' => 'Alpha'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poA->getRouteKey());

        // Raw numeric supplier_id returns 404
        $this->actingAs($this->finance)
            ->getJson(route('finance.local-procurement.grid-data', ['supplier_id' => (string) $this->localSupplierA->id]))
            ->assertNotFound();

        // 3. Local Supplier PO grid-data enforces strict owner isolation & totals
        $supGrid = $this->actingAs($this->localSupplierA)
            ->getJson(route('local-supplier.purchase-orders.grid-data'))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('totals.total_amount.raw', '12000000.50')
            ->assertJsonPath('data.0.id', $poA->getRouteKey());
        $this->assertArrayNotHasKey('supplier_name', $supGrid->json('data.0.cells'));
        $this->assertArrayNotHasKey('source', $supGrid->json('data.0.cells'));
        $this->assertSame('PDF', $supGrid->json('data.0.cells.po_document.formatted'));
        $this->assertNoRawHtmlInGridData($supGrid->json('data'));
    }

    public function test_dashboards_keep_lightweight_ssr_preview_without_loading_ag_grid(): void
    {
        $this->createInvoice($this->localSupplierA, [
            'invoice_number' => 'INV-DASH-001',
            'submitted_at' => BusinessTime::now(),
        ]);

        foreach ([
            [$this->accounting, 'accounting.dashboard'],
            [$this->finance, 'finance.dashboard'],
            [$this->localSupplierA, 'local-supplier.dashboard'],
        ] as [$actor, $routeName]) {
            $this->actingAs($actor)
                ->get(route($routeName))
                ->assertOk()
                ->assertSee('INV-DASH-001')
                ->assertDontSee('data-adasi-ag-grid', false);
        }
    }

    public function test_table_view_registry_enforces_supplier_team_eligibility_and_role_isolation(): void
    {
        // Supplier tables MUST NEVER be team-eligible and MUST require local scope
        foreach (['local_supplier.invoices', 'local_supplier.purchase_orders'] as $supplierKey) {
            $this->assertTrue(TableViewRegistry::canAccess($this->localSupplierA, $supplierKey));
            $this->assertFalse(TableViewRegistry::canAccess($this->importSupplier, $supplierKey));
            $this->assertFalse(TableViewRegistry::canAccess($this->finance, $supplierKey));
            $this->assertFalse(TableViewRegistry::canShareTeam($this->localSupplierA, $supplierKey));

            // HTTP boundary: attempting to save a team-scoped view for a supplier table is rejected (403)
            $this->actingAs($this->localSupplierA)
                ->postJson(route('table-views.store', ['tableKey' => $supplierKey]), [
                    'name' => 'Forbidden Team View',
                    'scope' => 'team',
                    'state' => ['page_length' => 25],
                ])
                ->assertForbidden();
        }

        // Local Supplier Invoices registry MUST NOT expose internal columns
        $supInvDef = TableViewRegistry::definition('local_supplier.invoices');
        $this->assertNotNull($supInvDef);
        $this->assertNotContains('supplier_name', $supInvDef['columns']);
        $this->assertNotContains('due_date', $supInvDef['columns']);
        $this->assertNotContains('scheduled_payment_date', $supInvDef['columns']);

        // Internal tables allow team sharing for authorized roles only
        $this->assertTrue(TableViewRegistry::canShareTeam($this->accounting, 'accounting.local_invoices'));
        $this->assertTrue(TableViewRegistry::canShareTeam($this->finance, 'finance.local_invoices'));
        $this->assertTrue(TableViewRegistry::canShareTeam($this->finance, 'finance.master_invoices'));
        $this->assertTrue(TableViewRegistry::canShareTeam($this->finance, 'local_procurement.purchase_orders'));
        $this->assertTrue(TableViewRegistry::canShareTeam($this->purchasing, 'local_procurement.purchase_orders'));
        $this->assertFalse(TableViewRegistry::canAccess($this->accounting, 'finance.local_invoices'));
        $this->assertFalse(TableViewRegistry::canAccess($this->purchasing, 'finance.master_invoices'));
        $this->assertFalse(TableViewRegistry::canAccess($this->localSupplierA, 'local_procurement.purchase_orders'));
    }
}

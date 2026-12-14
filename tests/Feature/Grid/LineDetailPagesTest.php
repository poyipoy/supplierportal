<?php

namespace Tests\Feature\Grid;

use App\Models\Department;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\GaClaim;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalInvoice;
use App\Models\LocalInvoiceGoodsReceipt;
use App\Models\LocalInvoicePayment;
use App\Models\LocalInvoicePaymentTransfer;
use App\Models\LocalInvoiceVoucher;
use App\Models\LocalPurchaseOrder;
use App\Models\MaterialClaim;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\Supplier;
use App\Models\SupplierBankAccount;
use App\Models\SupplierChangeRequest;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\Payment\PaymentBatchService;
use App\Support\PortalContextCodec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class LineDetailPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $finance;

    private User $accounting;

    private User $purchasing;

    private User $ga;

    private User $qc;

    private User $localSupplierA;

    private User $localSupplierB;

    private User $importSupplierA;

    private User $importSupplierB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->accounting = User::factory()->create(['role' => 'accounting', 'is_active' => true]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $this->qc = User::factory()->create(['role' => 'qc', 'is_active' => true]);

        $this->localSupplierA = $this->createScopedSupplier('local', 'PT Local Alpha', 'BCA', '1111111111');
        $this->localSupplierB = $this->createScopedSupplier('local', 'PT Local Beta', 'Mandiri', '2222222222');
        $this->importSupplierA = $this->createScopedSupplier('import', 'Tokyo Metals Co', 'MUFG', '3333333333');
        $this->importSupplierB = $this->createScopedSupplier('import', 'Osaka Alloys Co', 'SMBC', '4444444444');
    }

    private function createScopedSupplier(string $scope, string $companyName, string $bankName, string $accountNo): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $user->supplierScopes()->delete();
        SupplierScope::create(['supplier_id' => $user->id, 'scope' => $scope]);

        Supplier::create([
            'user_id' => $user->id,
            'company_name' => $companyName,
            'category' => 'Barang',
            'vendor_category' => 'Barang',
            'is_pkp' => true,
            'payment_term_days' => 30,
        ]);

        SupplierBankAccount::create([
            'supplier_id' => $user->id,
            'bank_name' => $bankName,
            'account_number' => $accountNo,
            'account_holder_name' => $companyName,
            'status' => SupplierBankAccount::STATUS_VERIFIED,
            'activated_at' => now(),
        ]);

        return $user;
    }

    private function createReadyToPayInvoice(User $supplier, string $invNumber, float $amount = 2500000): LocalInvoice
    {
        return LocalInvoice::create([
            'submission_number' => 'SUB-LINE-'.uniqid(),
            'supplier_id' => $supplier->id,
            'invoice_number' => $invNumber,
            'invoice_date' => '2026-10-10',
            'po_number' => 'LPO-2026-100',
            'currency' => 'IDR',
            'invoice_amount' => $amount,
            'tax_amount' => 0,
            'status' => LocalInvoice::STATUS_READY_TO_PAY,
            'submitted_at' => now(),
            'ready_to_pay_at' => now(),
        ]);
    }

    public function test_drp_batch_renders_clean_split_grids_and_line_detail_pages_enforce_parent_and_role_boundaries(): void
    {
        $batchService = app(PaymentBatchService::class);
        $invA = $this->createReadyToPayInvoice($this->localSupplierA, 'INV-DRP-001', 1500000);
        $invB = $this->createReadyToPayInvoice($this->localSupplierB, 'INV-DRP-002', 2750000);
        $invOther = $this->createReadyToPayInvoice($this->localSupplierA, 'INV-DRP-OTHER', 900000);

        $batch = $batchService->createSupplierBatch($this->finance, [$invA->id, $invB->id]);
        $otherBatch = $batchService->createSupplierBatch($this->finance, [$invOther->id]);

        $batch->load(['groups.items']);
        $otherBatch->load(['groups.items']);

        $firstItem = $batch->groups->flatMap->items->first();
        $otherItem = $otherBatch->groups->flatMap->items->first();
        $this->assertNotNull($firstItem);
        $this->assertNotNull($otherItem);

        // Panel 2 of batch show uses clean Payment Lines & Payee Groups grids without stacked _payee_summary cards.
        foreach ([
            [$this->finance, 'finance.drp.show', 'financeDrpLinesGrid', 'financeDrpGroupsGrid'],
            [$this->purchasing, 'purchasing.drp.show', 'purchasingDrpLinesGrid', 'purchasingDrpGroupsGrid'],
        ] as [$actor, $routeName, $linesGridId, $groupsGridId]) {
            $html = $this->actingAs($actor)->get(route($routeName, $batch))->assertOk()->getContent();
            $this->assertStringContainsString('data-record-variant="split"', $html);
            $this->assertStringContainsString($linesGridId, $html);
            $this->assertStringContainsString($groupsGridId, $html);
            $this->assertMatchesRegularExpression('/"drillAction"\s*:\s*"detail"/', $html);
            $this->assertStringNotContainsString('ui-payee-summary-card', $html);
        }

        // Dedicated DRP Line Detail page renders sibling recordNav + Finance modals ONLY for Finance.
        $finLineHtml = $this->actingAs($this->finance)
            ->get(route('finance.drp.items.show', ['batch' => $batch, 'paymentItem' => $firstItem]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('1/2', $finLineHtml);
        $this->assertStringContainsString(route('finance.drp.show', $batch), $finLineHtml);

        $purchLineHtml = $this->actingAs($this->purchasing)
            ->get(route('purchasing.drp.items.show', ['batch' => $batch, 'paymentItem' => $firstItem]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('1/2', $purchLineHtml);
        $this->assertStringContainsString(route('purchasing.drp.show', $batch), $purchLineHtml);
        $this->assertStringNotContainsString('overrideFeeModal', $purchLineHtml);
        $this->assertStringNotContainsString('assignVoucherModal', $purchLineHtml);

        // Cross-batch paymentItem mismatch returns 404.
        $this->actingAs($this->finance)
            ->get(route('finance.drp.items.show', ['batch' => $batch, 'paymentItem' => $otherItem]))
            ->assertNotFound();
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.drp.items.show', ['batch' => $batch, 'paymentItem' => $otherItem]))
            ->assertNotFound();
    }

    public function test_category1_procurement_and_import_supplier_line_detail_pages_work_and_isolate_mismatches(): void
    {
        $period = Period::create([
            'name' => 'Line Detail Period',
            'month' => 11,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->admin->id,
        ]);
        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => now(),
            'created_by' => $this->admin->id,
        ]);

        $pr1 = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'PR/LINE/001',
            'status' => 'completed',
        ]);
        $pr2 = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'PR/LINE/002',
            'status' => 'completed',
        ]);

        $prItem1 = PrItem::create([
            'pr_id' => $pr1->id,
            'hs_code' => '7209.16.00',
            'material_name' => 'Steel Coil SPCC',
            'shape' => 'Flat',
            'thickness' => 1.5,
            'width' => 1219,
            'length' => 2438,
            'weight_needed' => 2000,
        ]);
        $prItem2 = PrItem::create([
            'pr_id' => $pr1->id,
            'hs_code' => '7209.17.00',
            'material_name' => 'Steel Sheet SECC',
            'shape' => 'Flat',
            'thickness' => 1.2,
            'width' => 1000,
            'length' => 2000,
            'weight_needed' => 1500,
        ]);
        $pr2Item = PrItem::create([
            'pr_id' => $pr2->id,
            'hs_code' => '7209.18.00',
            'material_name' => 'Other PR Coil',
            'shape' => 'Flat',
            'thickness' => 2.0,
            'width' => 1219,
            'length' => 2438,
            'weight_needed' => 1000,
        ]);

        $quoteA = Quotation::create([
            'pr_id' => $pr1->id,
            'supplier_id' => $this->importSupplierA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'status' => 'accepted',
            'submitted_at' => now(),
            'estimated_delivery' => now()->addDays(20),
            'payment_terms' => 'Net 30',
            'validity_period' => now()->addDays(14),
        ]);
        $qItemA = $quoteA->items()->create([
            'pr_item_id' => $prItem1->id,
            'price_per_kg' => 1.95,
            'amount' => 3900,
        ]);

        $poA = PurchaseOrder::create([
            'supplier_id' => $this->importSupplierA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/LINE/001',
            'status' => 'active',
            'created_by' => $this->purchasing->id,
        ]);
        $poB = PurchaseOrder::create([
            'supplier_id' => $this->importSupplierB->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/LINE/002',
            'status' => 'active',
            'created_by' => $this->purchasing->id,
        ]);

        $award = PrItemAward::create([
            'pr_id' => $pr1->id,
            'pr_item_id' => $prItem1->id,
            'quotation_id' => $quoteA->id,
            'quotation_item_id' => $qItemA->id,
            'supplier_id' => $this->importSupplierA->id,
            'purchase_order_id' => $poA->id,
            'awarded_by' => $this->purchasing->id,
            'awarded_at' => now(),
        ]);

        $shipmentA = Shipment::create([
            'shipment_number' => 'SHP/LINE/001',
            'supplier_id' => $this->importSupplierA->id,
            'status' => Shipment::STATUS_SUBMITTED,
            'shipment_date' => '2026-11-10',
            'created_by' => $this->importSupplierA->id,
        ]);
        $shipmentB = Shipment::create([
            'shipment_number' => 'SHP/LINE/002',
            'supplier_id' => $this->importSupplierB->id,
            'status' => Shipment::STATUS_SUBMITTED,
            'shipment_date' => '2026-11-11',
            'created_by' => $this->importSupplierB->id,
        ]);
        $shipItemA = ShipmentItem::create([
            'shipment_id' => $shipmentA->id,
            'purchase_order_id' => $poA->id,
            'quotation_item_id' => $qItemA->id,
            'pr_item_award_id' => $award->id,
            'shipped_qty' => 2,
            'actual_weight_kg' => '150.0000',
        ]);
        $shipItemB = ShipmentItem::create([
            'shipment_id' => $shipmentB->id,
            'purchase_order_id' => $poB->id,
            'quotation_item_id' => $qItemA->id,
            'shipped_qty' => 1,
            'actual_weight_kg' => '80.0000',
        ]);

        $contactCrA = SupplierChangeRequest::create([
            'supplier_id' => $this->importSupplierA->id,
            'change_type' => SupplierChangeRequest::TYPE_CONTACT,
            'current_data_snapshot' => ['pic_name' => 'Kenji Old'],
            'proposed_data' => ['pic_name' => 'Kenji New'],
            'status' => SupplierChangeRequest::STATUS_APPROVED,
            'requested_by' => $this->purchasing->id,
            'requested_at' => now(),
        ]);
        $contactCrB = SupplierChangeRequest::create([
            'supplier_id' => $this->importSupplierB->id,
            'change_type' => SupplierChangeRequest::TYPE_CONTACT,
            'current_data_snapshot' => ['pic_name' => 'Sato Old'],
            'proposed_data' => ['pic_name' => 'Sato New'],
            'status' => SupplierChangeRequest::STATUS_APPROVED,
            'requested_by' => $this->purchasing->id,
            'requested_at' => now(),
        ]);

        // 1. PR Line Detail
        $prLineHtml = $this->actingAs($this->purchasing)
            ->get(route('purchasing.requisitions.lines.show', ['requisition' => $pr1, 'prItem' => $prItem1]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('1/2', $prLineHtml);
        $this->assertStringContainsString('Steel Coil SPCC', $prLineHtml);
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.requisitions.lines.show', ['requisition' => $pr1, 'prItem' => $pr2Item]))
            ->assertNotFound();

        // 2. PO Material Progress Line Detail (uses HasHashids keys on $po_id & $award_id)
        $poLineHtml = $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.lines.show', ['po_id' => $poA->getRouteKey(), 'award_id' => $award->getRouteKey()]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('1/1', $poLineHtml);
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.lines.show', ['po_id' => $poB->getRouteKey(), 'award_id' => $award->getRouteKey()]))
            ->assertNotFound();

        // 3. Shipment Line Detail (Purchasing & Supplier + cross-supplier isolation)
        $purchShipHtml = $this->actingAs($this->purchasing)
            ->get(route('purchasing.shipments.lines.show', ['shipment' => $shipmentA, 'shipmentItem' => $shipItemA]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('1/1', $purchShipHtml);
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.shipments.lines.show', ['shipment' => $shipmentA, 'shipmentItem' => $shipItemB]))
            ->assertNotFound();

        $supShipHtml = $this->actingAs($this->importSupplierA)
            ->get(route('supplier.shipments.lines.show', ['shipment' => $shipmentA, 'shipmentItem' => $shipItemA]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('1/1', $supShipHtml);
        $otherSupShipStatus = $this->actingAs($this->importSupplierB)
            ->get(route('supplier.shipments.lines.show', ['shipment' => $shipmentA, 'shipmentItem' => $shipItemA]))
            ->getStatusCode();
        $this->assertContains($otherSupShipStatus, [403, 404]);

        // 4. Import Supplier Contact History Detail
        $histHtml = $this->actingAs($this->purchasing)
            ->get(route('purchasing.import-suppliers.history.show', ['vendor' => $this->importSupplierA, 'changeRequest' => $contactCrA]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('1/1', $histHtml);
        $this->assertStringContainsString('Kenji New', $histHtml);
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.import-suppliers.history.show', ['vendor' => $this->importSupplierA, 'changeRequest' => $contactCrB]))
            ->assertNotFound();

        $wrongTypeSameVendor = SupplierChangeRequest::create([
            'supplier_id' => $this->importSupplierA->id,
            'change_type' => SupplierChangeRequest::TYPE_BANK_ACCOUNT,
            'current_data_snapshot' => ['bank_name' => 'MUFG'],
            'proposed_data' => ['bank_name' => 'SMBC'],
            'status' => SupplierChangeRequest::STATUS_APPROVED,
            'requested_by' => $this->purchasing->id,
            'requested_at' => now(),
        ]);

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.import-suppliers.history.show', ['vendor' => $this->importSupplierA, 'changeRequest' => $wrongTypeSameVendor]))
            ->assertNotFound();
    }

    public function test_category1_local_procurement_invoice_and_vendor_bank_detail_pages_work_and_isolate(): void
    {
        $lpoA = LocalPurchaseOrder::create([
            'supplier_id' => $this->localSupplierA->id,
            'po_number' => 'LPO/DETAIL/001',
            'po_date' => '2026-10-01',
            'total_amount' => '1500000.00',
            'currency' => 'IDR',
            'status' => 'OPEN',
            'source' => 'MANUAL',
        ]);
        $lpoB = LocalPurchaseOrder::create([
            'supplier_id' => $this->localSupplierB->id,
            'po_number' => 'LPO/DETAIL/002',
            'po_date' => '2026-10-02',
            'total_amount' => '900000.00',
            'currency' => 'IDR',
            'status' => 'OPEN',
            'source' => 'MANUAL',
        ]);

        $grA = LocalGoodsReceipt::create([
            'local_purchase_order_id' => $lpoA->id,
            'gr_number' => 'GR-DET-001',
            'gr_date' => '2026-10-03',
            'qty' => '5.0000',
            'status' => LocalGoodsReceipt::STATUS_INVOICED,
        ]);
        $grB = LocalGoodsReceipt::create([
            'local_purchase_order_id' => $lpoB->id,
            'gr_number' => 'GR-DET-002',
            'gr_date' => '2026-10-04',
            'qty' => '2.0000',
            'status' => LocalGoodsReceipt::STATUS_AVAILABLE,
        ]);

        $invoiceA = LocalInvoice::create([
            'submission_number' => 'SUB-DET-001',
            'supplier_id' => $this->localSupplierA->id,
            'local_purchase_order_id' => $lpoA->id,
            'invoice_number' => 'INV-DET-001',
            'invoice_date' => '2026-10-05',
            'po_number' => $lpoA->po_number,
            'currency' => 'IDR',
            'invoice_amount' => '1500000.00',
            'tax_amount' => '165000.00',
            'status' => LocalInvoice::STATUS_PAID,
            'submitted_at' => now(),
            'ready_to_pay_at' => now(),
        ]);
        $invoiceAOwnSecond = $this->createReadyToPayInvoice($this->localSupplierA, 'INV-DET-OWN2', 500000);
        $invoiceB = $this->createReadyToPayInvoice($this->localSupplierB, 'INV-DET-002', 900000);

        $grA->forceFill(['current_invoice_id' => $invoiceA->id])->save();

        $grHistA = LocalInvoiceGoodsReceipt::create([
            'local_invoice_id' => $invoiceA->id,
            'revision_number' => 1,
            'local_purchase_order_id' => $lpoA->id,
            'local_goods_receipt_id' => $grA->id,
            'gr_number_snapshot' => $grA->gr_number,
            'gr_qty_snapshot' => '5.0000',
            'state' => LocalInvoiceGoodsReceipt::STATE_CONSUMED,
        ]);
        $grHistB = LocalInvoiceGoodsReceipt::create([
            'local_invoice_id' => $invoiceB->id,
            'revision_number' => 1,
            'local_purchase_order_id' => $lpoB->id,
            'local_goods_receipt_id' => $grB->id,
            'gr_number_snapshot' => $grB->gr_number,
            'gr_qty_snapshot' => '2.0000',
            'state' => LocalInvoiceGoodsReceipt::STATE_CONSUMED,
        ]);

        $batch = PaymentBatch::create([
            'batch_number' => 'DRP-DET-001',
            'batch_type' => 'SUPPLIER',
            'status' => 'FINALIZED',
            'created_by' => $this->finance->id,
        ]);
        $group = PaymentGroup::create([
            'payment_batch_id' => $batch->id,
            'payee_type' => 'supplier',
            'payee_id' => $this->localSupplierA->id,
            'payee_name' => 'PT Local Alpha',
            'bank_name' => 'BCA',
            'account_number' => '1111111111',
            'account_holder_name' => 'PT Local Alpha',
            'subtotal_amount' => '1665000.00',
            'net_payment_amount' => '1665000.00',
        ]);
        $payItem = PaymentItem::create([
            'payment_group_id' => $group->id,
            'payable_type' => LocalInvoice::class,
            'payable_id' => $invoiceA->id,
            'amount' => '1665000.00',
        ]);
        $voucher = LocalInvoiceVoucher::create([
            'local_invoice_id' => $invoiceA->id,
            'payment_batch_id' => $batch->id,
            'payment_group_id' => $group->id,
            'payment_item_id' => $payItem->id,
            'voucher_number' => 'VB-DET-001',
            'voucher_date' => '2026-10-06',
            'payment_method' => 'BANK',
            'supplier_name_snapshot' => 'PT Local Alpha',
            'bank_name_snapshot' => 'BCA',
            'bank_account_snapshot' => '1111111111',
            'bank_account_holder_snapshot' => 'PT Local Alpha',
            'invoice_number_snapshot' => $invoiceA->invoice_number,
            'po_number_snapshot' => $lpoA->po_number,
            'gr_references_snapshot' => $grA->gr_number,
            'dpp_snapshot' => '1500000.00',
            'ppn_snapshot' => '165000.00',
            'pph_snapshot' => '0.00',
            'net_payable_snapshot' => '1665000.00',
            'amount' => '1665000.00',
            'terbilang_snapshot' => 'Satu Juta Enam Ratus Enam Puluh Lima Ribu Rupiah',
            'finalized_by' => $this->finance->id,
            'finalized_at' => now(),
        ]);
        $paymentA = LocalInvoicePayment::create([
            'local_invoice_id' => $invoiceA->id,
            'local_invoice_voucher_id' => $voucher->id,
            'payment_item_id' => $payItem->id,
            'expected_amount' => '1665000.00',
            'actual_paid_total' => '1665000.00',
            'status' => 'FINALIZED',
            'created_by' => $this->finance->id,
            'updated_by' => $this->finance->id,
        ]);
        $transferA = LocalInvoicePaymentTransfer::create([
            'local_invoice_payment_id' => $paymentA->id,
            'sequence_no' => 1,
            'transfer_type' => 'PRIMARY',
            'primary_guard' => $paymentA->id,
            'amount' => '1665000.00',
            'transfer_reference' => 'TRF-DET-001',
            'transfer_date' => '2026-10-07',
            'entered_by' => $this->finance->id,
        ]);

        // 1. Whole-PO Goods Receipt Detail
        foreach ([
            [$this->finance, 'finance.local-procurement.gr.show'],
            [$this->purchasing, 'purchasing.local-procurement.gr.show'],
            [$this->localSupplierA, 'local-supplier.purchase-orders.gr.show'],
        ] as [$actor, $routeName]) {
            $html = $this->actingAs($actor)
                ->get(route($routeName, ['purchaseOrder' => $lpoA, 'goodsReceipt' => $grA]))
                ->assertOk()
                ->getContent();
            $this->assertStringContainsString('GR-DET-001', $html);

            $this->actingAs($actor)
                ->get(route($routeName, ['purchaseOrder' => $lpoA, 'goodsReceipt' => $grB]))
                ->assertNotFound();
        }
        $this->assertContains(
            $this->actingAs($this->localSupplierB)
                ->get(route('local-supplier.purchase-orders.gr.show', ['purchaseOrder' => $lpoA, 'goodsReceipt' => $grA]))
                ->getStatusCode(),
            [403, 404],
        );

        // 2. Invoice GR History & Transfer Detail
        foreach ([
            [$this->finance, 'finance.invoices'],
            [$this->accounting, 'accounting.invoices'],
            [$this->localSupplierA, 'local-supplier.invoices'],
        ] as [$actor, $prefix]) {
            $grHtml = $this->actingAs($actor)
                ->get(route($prefix.'.gr-history.show', ['invoice' => $invoiceA, 'grHistory' => $grHistA]))
                ->assertOk()
                ->getContent();
            $this->assertStringContainsString('GR-DET-001', $grHtml);

            $this->actingAs($actor)
                ->get(route($prefix.'.gr-history.show', ['invoice' => $invoiceA, 'grHistory' => $grHistB]))
                ->assertNotFound();

            $trHtml = $this->actingAs($actor)
                ->get(route($prefix.'.transfers.show', ['invoice' => $invoiceA, 'transfer' => $transferA]))
                ->assertOk()
                ->getContent();
            $this->assertStringContainsString('TRF-DET-001', $trHtml);

            $this->actingAs($actor)
                ->get(route($prefix.'.transfers.show', ['invoice' => $invoiceAOwnSecond, 'transfer' => $transferA]))
                ->assertNotFound();
        }
        $this->assertContains(
            $this->actingAs($this->localSupplierB)
                ->get(route('local-supplier.invoices.gr-history.show', ['invoice' => $invoiceA, 'grHistory' => $grHistA]))
                ->getStatusCode(),
            [403, 404],
        );
        $this->assertContains(
            $this->actingAs($this->localSupplierB)
                ->get(route('local-supplier.invoices.transfers.show', ['invoice' => $invoiceA, 'transfer' => $transferA]))
                ->getStatusCode(),
            [403, 404],
        );

        // 3. Vendor Bank Account Detail across Finance, Purchasing, and Local Supplier own profile
        $bankA = SupplierBankAccount::where('supplier_id', $this->localSupplierA->id)->firstOrFail();
        $bankB = SupplierBankAccount::where('supplier_id', $this->localSupplierB->id)->firstOrFail();

        foreach ([
            [$this->finance, 'finance.vendor-master.bank-accounts.show'],
            [$this->purchasing, 'purchasing.local-vendors.bank-accounts.show'],
        ] as [$actor, $routeName]) {
            $bankHtml = $this->actingAs($actor)
                ->get(route($routeName, ['vendor' => $this->localSupplierA, 'vendorBankAccount' => $bankA]))
                ->assertOk()
                ->getContent();
            $this->assertStringContainsString('1111111111', $bankHtml);
            $this->actingAs($actor)
                ->get(route($routeName, ['vendor' => $this->localSupplierA, 'vendorBankAccount' => $bankB]))
                ->assertNotFound();
        }

        $ownBankHtml = $this->actingAs($this->localSupplierA)
            ->get(route('local-supplier.vendor-profile.bank-accounts.show', ['vendorBankAccount' => $bankA]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('1111111111', $ownBankHtml);

        $this->actingAs($this->localSupplierA)
            ->get(route('local-supplier.vendor-profile.bank-accounts.show', ['vendorBankAccount' => $bankB]))
            ->assertNotFound();
    }

    public function test_line_detail_urls_reject_raw_ids_and_project_to_canonical_context_urls(): void
    {
        $period = Period::create([
            'name' => 'Raw Id Period',
            'month' => 12,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->admin->id,
        ]);
        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'PR/RAW/001',
            'status' => 'submitted',
        ]);
        $item = PrItem::create([
            'pr_id' => $pr->id,
            'material_name' => 'Raw Id Steel',
            'quantity' => 1,
            'shape' => 'Flat',
            'thickness' => 1,
            'width' => 1,
            'length' => 1,
            'weight_needed' => 1,
        ]);

        $internalUrl = route('purchasing.requisitions.lines.show', ['requisition' => $pr, 'prItem' => $item]);
        $this->assertStringEndsWith('/lines/'.$item->getRouteKey(), $internalUrl);

        // The raw integer form of the address must not resolve.
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.requisitions.lines.show', ['requisition' => $pr, 'prItem' => (string) $item->id]))
            ->assertNotFound();

        // The page URL projects to the canonical context URL and resolves back to itself.
        $contextUrl = PortalContextCodec::project($internalUrl, $this->purchasing);
        $this->assertNotNull($contextUrl, 'Line detail page is not projectable to a context URL.');
        $this->assertStringContainsString('favoriteContext=', $contextUrl);
        $this->assertStringNotContainsString('/lines/', $contextUrl);

        $resolved = PortalContextCodec::resolve(Request::create($contextUrl), $this->purchasing);
        $this->assertSame('purchasing.requisitions.lines.show', $resolved['routeName']);
        $this->assertStringEndsWith('/lines/'.$item->getRouteKey(), $resolved['internalPath']);
    }

    public function test_universal_grid_record_detail_route_requires_auth_valid_token_and_no_store(): void
    {
        $this->get(route('grid-record-detail.show', ['recordJob' => 'abcdefghijklmnop']))
            ->assertRedirect();

        $res = $this->actingAs($this->purchasing)
            ->get(route('grid-record-detail.show', ['recordJob' => 'abcdefghijklmnop1234']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertStringContainsString('data-grid-record-detail', $res->getContent());

        foreach (['short', 'InvalidUppercase12', 'bad_char_123456789'] as $badToken) {
            $this->actingAs($this->purchasing)
                ->get('/grid/record-detail/'.$badToken)
                ->assertNotFound();
        }
    }

    public function test_category2_index_grids_emit_get_detail_actions_while_preserving_existing_actions(): void
    {
        $dept = Department::create(['name' => 'GA Line Dept', 'is_active' => true]);
        $empUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $employee = Employee::create([
            'user_id' => $empUser->id,
            'name' => 'Budi Line Emp',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BCA',
            'account_number' => '5555555555',
            'account_holder_name' => 'Budi Line Emp',
            'is_active' => true,
        ]);

        // 1. GA Employees grid keeps edit + emits GET detail
        $empRow = collect(
            $this->actingAs($this->ga)->getJson(route('ga.employees.grid-data'))->assertOk()->json('data')
        )->firstWhere('id', (string) $employee->getRouteKey());
        $this->assertNotNull($empRow);
        $empActions = collect($empRow['actions'])->keyBy('key');
        $this->assertTrue($empActions->has('edit'));
        $this->assertTrue($empActions->has('detail'));
        $this->assertSame('GET', $empActions->get('detail')['method']);
        $this->assertStringContainsString((string) $employee->getRouteKey(), $empActions->get('detail')['url']);

        // 2. Supplier Claims + Purchasing Claims Action Needed
        $period = Period::create(['name' => 'Claim Period', 'month' => 12, 'year' => 2026, 'status' => 'open', 'created_by' => $this->admin->id]);
        $rate = ExchangeRate::create(['currency' => 'USD', 'rate_to_idr' => 16000, 'valid_from' => now(), 'created_by' => $this->admin->id]);

        $poResponded = PurchaseOrder::create([
            'supplier_id' => $this->importSupplierA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/CLAIM/001',
            'status' => 'completed',
            'created_by' => $this->purchasing->id,
        ]);
        $insp1 = QcInspection::create(['po_id' => $poResponded->id, 'inspected_by' => $this->qc->id, 'status' => 'ng', 'inspected_at' => now()]);
        $claim = MaterialClaim::create([
            'inspection_id' => $insp1->id,
            'po_id' => $poResponded->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $this->importSupplierA->id,
            'status' => 'pending',
            'description' => 'Surface scratch',
            'deadline' => now()->addDays(7),
        ]);

        $supClaimRow = collect(
            $this->actingAs($this->importSupplierA)->getJson(route('supplier.claims.grid-data'))->assertOk()->json('data')
        )->firstWhere('id', (string) $claim->getRouteKey());
        $this->assertNotNull($supClaimRow);
        $this->assertSame('GET', collect($supClaimRow['actions'])->firstWhere('key', 'detail')['method'] ?? null);

        $poActionNeeded = PurchaseOrder::create([
            'supplier_id' => $this->importSupplierA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/CLAIM/NEED',
            'status' => 'claim_needed',
            'created_by' => $this->purchasing->id,
        ]);
        QcInspection::create(['po_id' => $poActionNeeded->id, 'inspected_by' => $this->qc->id, 'status' => 'ng', 'inspected_at' => now()]);

        $purchActionRow = collect(
            $this->actingAs($this->purchasing)->getJson(route('purchasing.claims.action-needed.grid-data'))->assertOk()->json('data')
        )->firstWhere('id', (string) $poActionNeeded->getRouteKey());
        $this->assertNotNull($purchActionRow);
        $purchActions = collect($purchActionRow['actions'])->keyBy('key');
        $this->assertTrue($purchActions->has('create_claim'));
        $this->assertTrue($purchActions->has('detail'));
        $this->assertSame('GET', $purchActions->get('detail')['method']);

        // 3. DRP Supplier Candidates & DRP GA Candidates
        $readyInv = $this->createReadyToPayInvoice($this->localSupplierA, 'INV-CAND-001', 1200000);
        $supCandRow = collect(
            $this->actingAs($this->finance)->getJson(route('finance.drp.supplier.candidates.grid-data'))->assertOk()->json('data')
        )->firstWhere('id', (string) $readyInv->getRouteKey());
        $this->assertNotNull($supCandRow);
        $supCandDetail = collect($supCandRow['actions'])->firstWhere('key', 'detail');
        $this->assertSame('GET', $supCandDetail['method'] ?? null);
        $this->assertStringContainsString((string) $readyInv->getRouteKey(), $supCandDetail['url'] ?? '');

        $readyClaim = GaClaim::create([
            'claim_number' => 'GA-CAND-001',
            'employee_id' => $employee->id,
            'department_id' => $dept->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '450000.00',
            'description' => 'Ready candidate',
            'status' => GaClaim::STATUS_READY_TO_PAY,
            'submitted_at' => now()->subDay(),
            'submitted_by' => $empUser->id,
            'ready_to_pay_at' => now(),
        ]);
        $gaCandRow = collect(
            $this->actingAs($this->finance)->getJson(route('finance.drp.ga.candidates.grid-data'))->assertOk()->json('data')
        )->firstWhere('id', (string) $readyClaim->getRouteKey());
        $this->assertNotNull($gaCandRow);
        $gaCandDetail = collect($gaCandRow['actions'])->firstWhere('key', 'detail');
        $this->assertSame('GET', $gaCandDetail['method'] ?? null);
        $this->assertStringContainsString((string) $readyClaim->getRouteKey(), $gaCandDetail['url'] ?? '');

        // 4. Vendor Change Requests preserves POST review_diff + adds GET detail
        $vendorCr = SupplierChangeRequest::create([
            'supplier_id' => $this->localSupplierA->id,
            'change_type' => SupplierChangeRequest::TYPE_PROFILE,
            'current_data_snapshot' => ['company_name' => 'PT Local Alpha'],
            'proposed_data' => ['company_name' => 'PT Local Alpha Revised'],
            'status' => SupplierChangeRequest::STATUS_PENDING,
            'requested_by' => $this->localSupplierA->id,
            'requested_at' => now(),
        ]);
        $crRow = collect(
            $this->actingAs($this->finance)->getJson(route('finance.vendor-change-requests.grid-data'))->assertOk()->json('data')
        )->firstWhere('id', (string) $vendorCr->getRouteKey());
        $this->assertNotNull($crRow);
        $crActions = collect($crRow['actions'])->keyBy('key');
        $this->assertSame('POST', $crActions->get('review_diff')['method'] ?? null);
        $this->assertSame('GET', $crActions->get('detail')['method'] ?? null);
        $this->assertStringContainsString((string) $this->localSupplierA->getRouteKey(), $crActions->get('detail')['url'] ?? '');
    }
}

<?php

namespace Tests\Feature\Scorecard;

use App\Data\Scorecard\ScorecardPeriod;
use App\Enums\PoSalesContractStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Models\Attachment;
use App\Models\ExchangeRate;
use App\Models\FileInspection;
use App\Models\MaterialClaim;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\QcItem;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Shipment;
use App\Models\ShipmentDocument;
use App\Models\ShipmentItem;
use App\Models\SupplierImportLegalDocument;
use App\Models\User;
use App\Services\Scorecard\ImportSupplierScorecardService;
use App\Services\Scorecard\ScorecardDatasetLoader;
use App\Services\ShipmentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ImportSupplierScorecardCalculationTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $qc;

    private Period $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purchasing = User::factory()->create(['role' => 'purchasing']);
        $this->qc = User::factory()->create(['role' => 'qc']);
        $this->period = Period::create([
            'name' => '2026',
            'month' => 12,
            'year' => 2026,
            'created_by' => $this->purchasing->id,
        ]);
    }

    private function createImportSupplier(string $name = 'PT Import Metal'): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'name' => $name]);
        $user->supplierScopes()->firstOrCreate(['scope' => 'import']);

        return $user->fresh();
    }

    private function attachValidatedFile(
        object $attachable,
        string $name,
        string $status = 'VALIDATED',
    ): Attachment {
        $path = 'attachments/2026/12/'.uniqid().'_'.$name;
        $inspection = FileInspection::create([
            'file_path' => $path,
            'profile' => 'vendor',
            'status' => $status,
            'policy_version' => 'test',
            'file_size' => 1024,
            'file_type' => 'application/pdf',
            'sha256' => hash('sha256', $path),
        ]);

        return $attachable->attachments()->create([
            'file_path' => $path,
            'file_name' => $name,
            'file_type' => 'application/pdf',
            'file_inspection_id' => $inspection->id,
            'uploaded_by' => $this->purchasing->id,
        ]);
    }

    private function seedLegalDocument(
        User $supplier,
        string $docType,
        string $status = SupplierImportLegalDocument::STATUS_VERIFIED,
        ?string $expiresAt = null,
        string $inspectionStatus = 'VALIDATED',
    ): SupplierImportLegalDocument {
        $doc = SupplierImportLegalDocument::create([
            'supplier_id' => $supplier->id,
            'doc_type' => $docType,
            'document_number' => strtoupper($docType).'-001',
            'expires_at' => $expiresAt,
            'status' => $status,
            'uploaded_by' => $this->purchasing->id,
            'uploaded_by_role' => 'purchasing',
            'reviewed_by' => $status === SupplierImportLegalDocument::STATUS_PENDING ? null : $this->purchasing->id,
            'reviewed_at' => $status === SupplierImportLegalDocument::STATUS_PENDING ? null : now(),
            'review_notes' => $status === SupplierImportLegalDocument::STATUS_REJECTED ? 'Invalid scan' : null,
        ]);

        $attachment = $this->attachValidatedFile($doc, $docType.'.pdf', $inspectionStatus);
        $doc->forceFill(['attachment_id' => $attachment->id])->save();

        return $doc;
    }

    /**
     * Build a complete PO + PR + Quotation + Shipment + QC chain with exact timestamps & parameters.
     *
     * @param  array<string, mixed>  $opts
     */
    private function seedOrderFlow(User $supplier, array $opts): PurchaseOrder
    {
        $poNumber = $opts['po_number'];
        $poCreatedAt = CarbonImmutable::parse($opts['po_created_at'], 'Asia/Jakarta')->setTimezone(config('app.timezone'));
        $prInvitedAt = CarbonImmutable::parse($opts['pr_invited_at'] ?? $opts['po_created_at'], 'Asia/Jakarta')->setTimezone(config('app.timezone'));
        $quoteSubmittedAt = isset($opts['quote_submitted_at'])
            ? CarbonImmutable::parse($opts['quote_submitted_at'], 'Asia/Jakarta')->setTimezone(config('app.timezone'))
            : null;
        $currency = $opts['currency'] ?? 'IDR';
        $exchangeRateId = $opts['exchange_rate_id'] ?? null;

        $pr = PurchaseRequisition::create([
            'pr_number' => 'PR-'.$poNumber,
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'open',
            'submitted_at' => $prInvitedAt,
            'scope' => 'specific',
        ]);
        DB::table('purchase_requisition_suppliers')->insert([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'invited_at' => $prInvitedAt,
            'created_at' => $prInvitedAt,
            'updated_at' => $prInvitedAt,
        ]);

        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'currency' => $currency,
            'exchange_rate_id' => $exchangeRateId,
            'status' => 'accepted',
            'submitted_at' => $quoteSubmittedAt,
            'first_submitted_at' => $quoteSubmittedAt,
        ]);

        $po = PurchaseOrder::create([
            'po_number' => $poNumber,
            'supplier_id' => $supplier->id,
            'currency' => $currency,
            'exchange_rate_id' => $exchangeRateId,
            'status' => $opts['po_status'] ?? 'completed',
            'sales_contract_status' => ($opts['has_sales_contract'] ?? true) ? PoSalesContractStatus::PURCHASING_SIGNED->value : PoSalesContractStatus::AWAITING_SUPPLIER_UPLOAD->value,
            'created_by' => $this->purchasing->id,
            'short_closed_at' => $opts['short_closed_at'] ?? null,
            'short_closed_by' => isset($opts['short_closed_at']) ? $this->purchasing->id : null,
            'short_close_reason' => isset($opts['short_closed_at']) ? 'Short shipment finalized' : null,
        ]);
        DB::table('purchase_orders')->where('id', $po->id)->update(['created_at' => $poCreatedAt, 'updated_at' => $poCreatedAt]);
        $po->refresh();

        if ($opts['has_sales_contract'] ?? true) {
            $scAttachment = $this->attachValidatedFile($po, 'sales-contract.pdf');
            $po->forceFill(['purchasing_sales_contract_attachment_id' => $scAttachment->id])->save();
        }
        $po->quotations()->attach($quotation->id);

        $lines = $opts['lines'] ?? [[
            'material_master_id' => $opts['material_master_id'] ?? null,
            'material_name' => $opts['material_name'] ?? 'SKD11',
            'shape' => $opts['shape'] ?? PrItem::SHAPE_ROUND,
            'pr_qty' => $opts['pr_qty'] ?? ($opts['ordered_qty'] ?? 10),
            'offered_qty' => $opts['offered_qty'] ?? ($opts['ordered_qty'] ?? 10),
            'ordered_qty' => $opts['ordered_qty'] ?? 10,
            'weight_per_unit' => $opts['weight_per_unit'] ?? 10.0,
            'price_per_kg' => $opts['price_per_kg'] ?? 16300,
        ]];

        $createdQItems = [];
        foreach ($lines as $line) {
            $prItem = PrItem::create([
                'pr_id' => $pr->id,
                'material_master_id' => $line['material_master_id'] ?? null,
                'material_name' => $line['material_name'] ?? 'SKD11',
                'shape' => $line['shape'] ?? PrItem::SHAPE_ROUND,
                'quantity' => $line['pr_qty'] ?? $line['ordered_qty'],
                'weight_needed' => $line['weight_per_unit'] ?? 10.0,
            ]);

            $isAvailable = ($line['offered_qty'] ?? 0) > 0;
            $orderedKg = ($line['ordered_qty'] ?? 0) * ($line['weight_per_unit'] ?? 10.0);
            $pricePerKg = $line['price_per_kg'] ?? null;
            $qItem = QuotationItem::create([
                'quotation_id' => $quotation->id,
                'pr_item_id' => $prItem->id,
                'is_available' => $isAvailable,
                'available_qty' => $isAvailable ? $line['offered_qty'] : null,
                'offered_weight_per_unit' => $line['weight_per_unit'] ?? 10.0,
                'price_per_kg' => $pricePerKg,
                'amount' => $pricePerKg !== null ? $orderedKg * $pricePerKg : 0,
            ]);

            if (($line['ordered_qty'] ?? 0) > 0) {
                $award = PrItemAward::create([
                    'pr_id' => $pr->id,
                    'pr_item_id' => $prItem->id,
                    'quotation_id' => $quotation->id,
                    'quotation_item_id' => $qItem->id,
                    'supplier_id' => $supplier->id,
                    'purchase_order_id' => $po->id,
                    'awarded_by' => $this->purchasing->id,
                    'awarded_at' => $poCreatedAt,
                ]);
                $award->forceFill([
                    'ordered_qty' => $line['ordered_qty'],
                    'ordered_weight_per_unit' => $line['weight_per_unit'] ?? 10.0,
                    'ordered_total_weight_kg' => $orderedKg,
                    'ordered_price_per_kg' => $pricePerKg,
                    'ordered_amount' => $pricePerKg !== null ? $orderedKg * $pricePerKg : 0,
                ])->save();
            }

            $createdQItems[] = ['pr_item' => $prItem, 'q_item' => $qItem, 'spec' => $line];
        }

        // Extra non-awarded PR items to test Ketersediaan across ALL PR items in quotation
        foreach ($opts['extra_pr_items'] ?? [] as $extra) {
            $prItem = PrItem::create([
                'pr_id' => $pr->id,
                'material_name' => $extra['material_name'] ?? 'EXTRA',
                'shape' => PrItem::SHAPE_FLAT,
                'quantity' => $extra['pr_qty'],
                'weight_needed' => 5.0,
            ]);
            QuotationItem::create([
                'quotation_id' => $quotation->id,
                'pr_item_id' => $prItem->id,
                'is_available' => ($extra['offered_qty'] ?? 0) > 0,
                'available_qty' => ($extra['offered_qty'] ?? 0) > 0 ? $extra['offered_qty'] : null,
                'price_per_kg' => ($extra['offered_qty'] ?? 0) > 0 ? 15000 : null,
                'amount' => 0,
            ]);
        }

        // Shipments & QC Inspections
        foreach ($opts['shipments'] ?? [] as $sIdx => $shipSpec) {
            $submittedAt = isset($shipSpec['submitted_at'])
                ? CarbonImmutable::parse($shipSpec['submitted_at'], 'Asia/Jakarta')->setTimezone(config('app.timezone'))
                : null;
            $shipment = Shipment::create([
                'shipment_number' => 'SHP-'.$poNumber.'-'.($sIdx + 1),
                'supplier_id' => $supplier->id,
                'status' => $shipSpec['status'] ?? Shipment::STATUS_ARRIVED,
                'is_replacement' => (bool) ($shipSpec['is_replacement'] ?? false),
                'shipment_date' => ($submittedAt ?? $poCreatedAt)->toDateString(),
                'estimated_arrival_date' => ($submittedAt ?? $poCreatedAt)->addDays(14)->toDateString(),
                'submitted_at' => $submittedAt,
                'created_by' => $supplier->id,
            ]);

            // Shipment docs: MTC + Invoice + Packing List + Form-E
            if ($shipSpec['has_mtc'] ?? true) {
                $this->attachValidatedFile($shipment, 'mtc.pdf', $shipSpec['mtc_inspection_status'] ?? 'VALIDATED');
            }
            $docMap = [
                ShipmentDocument::DOC_TYPE_INVOICE => $shipSpec['has_invoice'] ?? true,
                ShipmentDocument::DOC_TYPE_PACKING_LIST => $shipSpec['has_packing_list'] ?? true,
                ShipmentDocument::DOC_TYPE_FORM_E => $shipSpec['has_form_e'] ?? true,
            ];
            foreach ($docMap as $docType => $present) {
                $doc = ShipmentDocument::create([
                    'shipment_id' => $shipment->id,
                    'doc_type' => $docType,
                    'status' => $present ? ShipmentDocument::STATUS_VERIFIED : ShipmentDocument::STATUS_PENDING,
                ]);
                if ($present) {
                    $this->attachValidatedFile($doc, $docType.'.pdf');
                }
            }

            $shippedLines = [];
            foreach ($createdQItems as $lIdx => $itemPair) {
                if (($itemPair['spec']['ordered_qty'] ?? 0) <= 0) {
                    continue;
                }
                $qty = $shipSpec['shipped_qtys'][$lIdx] ?? ($shipSpec['shipped_qty'] ?? $itemPair['spec']['ordered_qty']);
                if ($qty <= 0) {
                    continue;
                }
                $shipItem = ShipmentItem::create([
                    'shipment_id' => $shipment->id,
                    'purchase_order_id' => $po->id,
                    'quotation_item_id' => $itemPair['q_item']->id,
                    'shipped_qty' => $qty,
                    'actual_weight_kg' => $qty * ($itemPair['spec']['weight_per_unit'] ?? 10.0),
                ]);
                $shippedLines[$lIdx] = ['ship_item' => $shipItem, 'pr_item' => $itemPair['pr_item'], 'qty' => $qty];
            }

            if (isset($shipSpec['qc_inspected_at'])) {
                $inspectedAt = CarbonImmutable::parse($shipSpec['qc_inspected_at'], 'Asia/Jakarta')->setTimezone(config('app.timezone'));
                $hasNg = (int) ($shipSpec['ng_qty'] ?? 0) > 0 || ($shipSpec['qc_status'] ?? 'ok') === 'ng';
                $inspection = QcInspection::create([
                    'po_id' => $po->id,
                    'shipment_id' => $shipment->id,
                    'inspected_by' => $this->qc->id,
                    'status' => $hasNg ? 'ng' : 'ok',
                    'inspected_at' => $inspectedAt,
                ]);

                foreach ($shippedLines as $lIdx => $sl) {
                    $isLegacyNull = (bool) ($shipSpec['legacy_null_qc'] ?? false);
                    $ngQty = $isLegacyNull ? null : (int) ($shipSpec['ng_qtys'][$lIdx] ?? ($lIdx === 0 ? ($shipSpec['ng_qty'] ?? 0) : 0));
                    $goodQty = $isLegacyNull ? null : (int) ($shipSpec['good_qtys'][$lIdx] ?? ($sl['qty'] - $ngQty));

                    QcItem::create([
                        'inspection_id' => $inspection->id,
                        'pr_item_id' => $sl['pr_item']->id,
                        'shipment_item_id' => $sl['ship_item']->id,
                        'status' => ($ngQty !== null && $ngQty > 0) || $hasNg ? 'ng' : 'ok',
                        'good_qty' => $goodQty,
                        'ng_qty' => $ngQty,
                    ]);
                }
            }
        }

        return $po;
    }

    public function test_golden_pdf_v2_scenario_a_and_scenario_b_match_exact_specification_totals(): void
    {
        $evalDate = CarbonImmutable::parse('2026-12-24 12:00:00', 'Asia/Jakarta');
        $period = ScorecardPeriod::rolling(12, $evalDate);
        $master = MaterialMaster::create([
            'material_code' => 'SKD11',
            'normalized_code' => 'SKD11',
            'is_active' => true,
        ]);

        // ── Scenario A: Short-Closed PO (14 arrived / 15 ordered = 93.33% -> 40) ──
        // Expected PDF v2: Quality=18.00, Quantity=10.50, Price=21.25, Delivery=19.00, AfterSales=14.325 (14.33), Legal=4.50 => Total=87.575 -> 87.58 (Grade A)
        $supplierA = $this->createImportSupplier('Golden Scenario A');
        $this->seedLegalDocument($supplierA, SupplierImportLegalDocument::TYPE_BUSINESS_LICENSE, expiresAt: '2027-12-31');
        $this->seedLegalDocument($supplierA, SupplierImportLegalDocument::TYPE_EXPORT_LICENSE, expiresAt: null);
        // ISO expired yesterday -> 0 pts
        $this->seedLegalDocument($supplierA, SupplierImportLegalDocument::TYPE_ISO_CERTIFICATE, expiresAt: '2026-12-23');

        // 4 POs matching exact PDF v2 examples:
        // PO1: Price=16300 (first->100), Delivery=90d (->100), AfterSales=90 (70+15+5 => >=90% avail, 10d quote, 3/5 docs), Quality=0/10=0% (wait: for exact Quality=90 avg across 2 POs, let's check!)
        // In PDF v2:
        //   Quality has 2 POs: PO/12/0125 (15 ord, 1 NG -> 80) + PO/10/0012 (4 ord, 0 NG -> 100) => Avg 90.00 -> 18.00
        //   Quantity Scenario A has 2 POs: PO/12/0125 (14/15 -> 40) + PO/10/0012 (4/4 -> 100) => Avg 70.00 -> 10.50
        //   Harga has 4 POs: 16300 (100), 16500 (+1.23% -> 80), 16500 (0% -> 100), 17000 (+3.03% -> 60) => Avg 85.00 -> 21.25
        //   Pengiriman has 4 POs: 90d (100), 100d (100), 120d (80), 80d (100) => Avg 95.00 -> 19.00
        //   After Sales has 4 POs: 90, 100, 97, 95 => Avg 95.50 -> 14.325 (14.33)
        // Let's seed 4 POs where PO1 & PO2 are legacy_null_qc (so Quality/Quantity evaluate ONLY PO3 & PO4 = exact 2 POs from PDF!),
        // while Price, Delivery, After Sales evaluate all 4 POs!
        $this->seedOrderFlow($supplierA, [
            'po_number' => 'PO/02/0001',
            'po_created_at' => '2026-02-01 10:00:00',
            'pr_invited_at' => '2026-01-15 09:00:00',
            'quote_submitted_at' => '2026-01-25 09:00:00', // 10 days -> 15 pts
            'material_master_id' => $master->id,
            'ordered_qty' => 10,
            'pr_qty' => 10,
            'offered_qty' => 10, // 100% -> 70 pts
            'price_per_kg' => 16300, // First -> 100
            'has_sales_contract' => true,
            'shipments' => [[
                'submitted_at' => '2026-02-10 09:00:00',
                'qc_inspected_at' => '2026-05-11 09:00:00', // 90 days -> 100
                'legacy_null_qc' => true,
                'has_mtc' => true,
                'has_invoice' => true,
                'has_packing_list' => false,
                'has_form_e' => false, // 3/5 docs -> 5 pts => After Sales = 70 + 15 + 5 = 90
            ]],
        ]);

        $this->seedOrderFlow($supplierA, [
            'po_number' => 'PO/05/0002',
            'po_created_at' => '2026-05-01 10:00:00',
            'pr_invited_at' => '2026-04-20 09:00:00',
            'quote_submitted_at' => '2026-04-25 09:00:00', // 5 days -> 20 pts
            'material_master_id' => $master->id,
            'ordered_qty' => 10,
            'pr_qty' => 10,
            'offered_qty' => 10, // 100% -> 70 pts
            'price_per_kg' => 16500, // +1.23% -> 80
            'has_sales_contract' => true,
            'shipments' => [[
                'submitted_at' => '2026-05-10 09:00:00',
                'qc_inspected_at' => '2026-08-18 09:00:00', // 100 days -> 100
                'legacy_null_qc' => true,
                'has_mtc' => true,
                'has_invoice' => true,
                'has_packing_list' => true,
                'has_form_e' => true, // 5/5 docs -> 10 pts => After Sales = 70 + 20 + 10 = 100
            ]],
        ]);

        $this->seedOrderFlow($supplierA, [
            'po_number' => 'PO/10/0012',
            'po_created_at' => '2026-07-01 10:00:00',
            'pr_invited_at' => '2026-06-20 09:00:00',
            'quote_submitted_at' => '2026-06-24 09:00:00', // 4 days -> 20 pts
            'material_master_id' => $master->id,
            'ordered_qty' => 4,
            'pr_qty' => 4,
            'offered_qty' => 4, // 100% -> 70 pts
            'price_per_kg' => 16500, // 0% -> 100
            'has_sales_contract' => true,
            'shipments' => [[
                'submitted_at' => '2026-07-05 09:00:00',
                'qc_inspected_at' => '2026-11-02 09:00:00', // 120 days -> 80
                'shipped_qty' => 4,
                'good_qty' => 4,
                'ng_qty' => 0, // Quality: 0/4=0% -> 100; Quantity: 4/4=100% -> 100
                'has_mtc' => true,
                'has_invoice' => true,
                'has_packing_list' => true,
                'has_form_e' => false, // 4/5 docs -> 7 pts => After Sales = 70 + 20 + 7 = 97
            ]],
        ]);

        $this->seedOrderFlow($supplierA, [
            'po_number' => 'PO/12/0125',
            'po_created_at' => '2026-09-10 10:00:00',
            'pr_invited_at' => '2026-09-01 09:00:00',
            'quote_submitted_at' => '2026-09-10 09:00:00', // 9 days -> 15 pts
            'material_master_id' => $master->id,
            'ordered_qty' => 15,
            'pr_qty' => 15,
            'offered_qty' => 15, // 100% -> 70 pts
            'price_per_kg' => 17000, // +3.03% -> 60
            'short_closed_at' => now(),
            'has_sales_contract' => true,
            'shipments' => [[
                'submitted_at' => '2026-09-20 09:00:00',
                'qc_inspected_at' => '2026-12-09 09:00:00', // 80 days -> 100
                'shipped_qty' => 14,
                'good_qtys' => [0 => 13],
                'ng_qtys' => [0 => 1], // Quality: 1/15=6.67% -> 80; Quantity Scenario A: 14/15=93.33% -> 40
                'has_mtc' => true,
                'has_invoice' => true,
                'has_packing_list' => true,
                'has_form_e' => true, // 5/5 docs -> 10 pts => After Sales = 70 + 15 + 10 = 95
            ]],
        ]);

        $service = app(ImportSupplierScorecardService::class);
        $scorecardA = $service->evaluate($supplierA, $period);

        $this->assertTrue($scorecardA->hasSufficientData);
        $this->assertFalse($scorecardA->isNormalized);
        $this->assertSame(100, $scorecardA->activeWeightSum);
        $this->assertSame('18.00', $scorecardA->kpi('quality')->weightedScoreDisplay);
        $this->assertSame('10.50', $scorecardA->kpi('quantity')->weightedScoreDisplay);
        $this->assertSame('21.25', $scorecardA->kpi('price')->weightedScoreDisplay);
        $this->assertSame('19.00', $scorecardA->kpi('delivery')->weightedScoreDisplay);
        $this->assertSame('14.33', $scorecardA->kpi('after_sales')->weightedScoreDisplay);
        $this->assertSame('4.50', $scorecardA->kpi('legality')->weightedScoreDisplay);
        $this->assertSame('87.58', $scorecardA->totalScoreDisplay);
        $this->assertSame('A', $scorecardA->grade);

        // ── Scenario B: Anti-double-penalty (14 Good + 1 NG = 15 physical arrived / 15 ordered = 100% -> 100) ──
        // Update PO/12/0125's QC item to good_qty=14, ng_qty=1 (15 arrived)
        $po12 = PurchaseOrder::where('po_number', 'PO/12/0125')->firstOrFail();
        QcItem::whereHas('inspection', fn ($q) => $q->where('po_id', $po12->id))
            ->update(['good_qty' => 14, 'ng_qty' => 1]);

        $scorecardB = $service->evaluate($supplierA, $period);
        $this->assertSame('18.00', $scorecardB->kpi('quality')->weightedScoreDisplay);
        $this->assertSame('15.00', $scorecardB->kpi('quantity')->weightedScoreDisplay);
        $this->assertSame('92.08', $scorecardB->totalScoreDisplay);
        $this->assertSame('A', $scorecardB->grade);
    }

    public function test_proportional_normalization_matches_pdf_v2_example_when_price_kpi_has_no_samples(): void
    {
        // POs created BEFORE the 12-month window (so Harga = N/A, active weight = 75),
        // but QC-inspected INSIDE the 12-month window!
        // With Scenario B active scores without Harga: 18 + 15 + 19 + 14.325 + 4.5 = 70.825
        // Normalized = (70.825 / 75) * 100 = 94.433333... -> 94.43 (Grade A)
        $evalDate = CarbonImmutable::parse('2026-12-24 12:00:00', 'Asia/Jakarta');
        $period = ScorecardPeriod::rolling(12, $evalDate);
        $supplier = $this->createImportSupplier('Normalized Supplier');
        $this->seedLegalDocument($supplier, SupplierImportLegalDocument::TYPE_BUSINESS_LICENSE);
        $this->seedLegalDocument($supplier, SupplierImportLegalDocument::TYPE_EXPORT_LICENSE);

        $configs = [
            ['PO/NORM/1', '2025-10-01 10:00:00', 10, 10, 10, 0, true, '2025-12-01 09:00:00', '2026-03-01 09:00:00', 10, false, false], // 90d, AS=90
            ['PO/NORM/2', '2025-10-05 10:00:00', 10, 10, 10, 0, true, '2025-12-05 09:00:00', '2026-03-15 09:00:00', 5, true, true],   // 100d, AS=100
            ['PO/NORM/3', '2025-10-10 10:00:00', 4, 4, 4, 0, false, '2025-12-10 09:00:00', '2026-04-09 09:00:00', 4, true, false],    // 120d, AS=97
            ['PO/NORM/4', '2025-10-15 10:00:00', 15, 14, 1, 1, false, '2026-01-10 09:00:00', '2026-03-31 09:00:00', 9, true, true],   // 80d, AS=95
        ];

        foreach ($configs as [$num, $created, $ord, $good, $ngOrShip, $ng, $legacyNull, $shipAt, $qcAt, $respDays, $hasPl, $hasFe]) {
            $prInv = CarbonImmutable::parse($created, 'Asia/Jakarta')->subDays(15);
            $this->seedOrderFlow($supplier, [
                'po_number' => $num,
                'po_created_at' => $created,
                'pr_invited_at' => $prInv->format('Y-m-d H:i:s'),
                'quote_submitted_at' => $prInv->addDays($respDays)->format('Y-m-d H:i:s'),
                'ordered_qty' => $ord,
                'pr_qty' => $ord,
                'offered_qty' => $ord,
                'price_per_kg' => 16000,
                'shipments' => [[
                    'submitted_at' => $shipAt,
                    'qc_inspected_at' => $qcAt,
                    'shipped_qty' => $ord,
                    'good_qtys' => [0 => $good],
                    'ng_qtys' => [0 => $ng],
                    'legacy_null_qc' => $legacyNull,
                    'has_packing_list' => $hasPl,
                    'has_form_e' => $hasFe,
                ]],
            ]);
        }

        $scorecard = app(ImportSupplierScorecardService::class)->evaluate($supplier, $period);
        $this->assertTrue($scorecard->hasSufficientData);
        $this->assertFalse($scorecard->kpi('price')->isAvailable);
        $this->assertTrue($scorecard->isNormalized);
        $this->assertSame(75, $scorecard->activeWeightSum);
        $this->assertSame('70.83', $scorecard->rawWeightedSumDisplay);
        $this->assertSame('94.43', $scorecard->totalScoreDisplay);
        $this->assertSame('A', $scorecard->grade);
    }

    public function test_new_supplier_without_qc_is_na_and_zero_legal_docs_remains_active_weight(): void
    {
        $period = ScorecardPeriod::rolling(12, CarbonImmutable::parse('2026-12-24 12:00:00', 'Asia/Jakarta'));
        $service = app(ImportSupplierScorecardService::class);

        // Supplier with verified legal docs but ZERO QC inspections in period -> Grade N/A
        $newSupplier = $this->createImportSupplier('New Supplier');
        $this->seedLegalDocument($newSupplier, SupplierImportLegalDocument::TYPE_BUSINESS_LICENSE);
        $this->seedLegalDocument($newSupplier, SupplierImportLegalDocument::TYPE_EXPORT_LICENSE);
        $this->seedLegalDocument($newSupplier, SupplierImportLegalDocument::TYPE_ISO_CERTIFICATE);

        $scNew = $service->evaluate($newSupplier, $period);
        $this->assertFalse($scNew->hasSufficientData);
        $this->assertSame('N/A', $scNew->grade);
        $this->assertNull($scNew->totalScoreDisplay);
        $this->assertTrue($scNew->kpi('legality')->isAvailable);
        $this->assertSame('5.00', $scNew->kpi('legality')->weightedScoreDisplay);

        // Supplier with 1 perfect QC PO and ZERO legal docs -> Legalitas = 0.00 (5% active, NOT normalized to 100!)
        $noLegalSupplier = $this->createImportSupplier('No Legal Supplier');
        $this->seedOrderFlow($noLegalSupplier, [
            'po_number' => 'PO/NOLEGAL/1',
            'po_created_at' => '2026-06-01 10:00:00',
            'pr_invited_at' => '2026-05-25 09:00:00',
            'quote_submitted_at' => '2026-05-27 09:00:00', // 2d -> 20
            'ordered_qty' => 10,
            'pr_qty' => 10,
            'offered_qty' => 10, // 100% -> 70
            'price_per_kg' => 15000, // first -> 100
            'shipments' => [[
                'submitted_at' => '2026-06-05 09:00:00',
                'qc_inspected_at' => '2026-07-05 09:00:00', // 30d -> 100
                'shipped_qty' => 10,
                'good_qtys' => [0 => 10],
                'ng_qtys' => [0 => 0],
            ]],
        ]);

        $scNoLegal = $service->evaluate($noLegalSupplier, $period);
        $this->assertTrue($scNoLegal->hasSufficientData);
        $this->assertFalse($scNoLegal->isNormalized);
        $this->assertSame(100, $scNoLegal->activeWeightSum);
        $this->assertTrue($scNoLegal->kpi('legality')->isAvailable);
        $this->assertSame('0.00', $scNoLegal->kpi('legality')->weightedScoreDisplay);
        $this->assertSame('95.00', $scNoLegal->totalScoreDisplay);
        $this->assertSame('A', $scNoLegal->grade);
    }

    public function test_multi_shipment_replacement_and_partial_in_transit_rules(): void
    {
        $period = ScorecardPeriod::rolling(12, CarbonImmutable::parse('2026-12-24 12:00:00', 'Asia/Jakarta'));
        $service = app(ImportSupplierScorecardService::class);
        $supplier = $this->createImportSupplier('Multi Ship Supplier');

        // PO ordered 20 pcs:
        // - Shipment 1 (arrived & QC'd): 10 pcs -> 9 Good, 1 NG (lead time 80d)
        // - Shipment 2 (still in transit, NOT QC'd) -> PO must be EXCLUDED from Quantity!
        $po = $this->seedOrderFlow($supplier, [
            'po_number' => 'PO/MULTI/1',
            'po_created_at' => '2026-06-01 10:00:00',
            'pr_invited_at' => '2026-05-25 09:00:00',
            'quote_submitted_at' => '2026-05-28 09:00:00',
            'po_status' => 'active',
            'ordered_qty' => 20,
            'pr_qty' => 20,
            'offered_qty' => 20,
            'price_per_kg' => 15000,
            'shipments' => [
                [
                    'status' => Shipment::STATUS_ARRIVED,
                    'submitted_at' => '2026-06-05 09:00:00',
                    'qc_inspected_at' => '2026-08-24 09:00:00', // 80 days -> 100
                    'shipped_qty' => 10,
                    'good_qtys' => [0 => 9],
                    'ng_qtys' => [0 => 1],
                ],
                [
                    'status' => Shipment::STATUS_SUBMITTED,
                    'submitted_at' => '2026-09-01 09:00:00',
                    'shipped_qty' => 10,
                ],
            ],
        ]);

        $partialScore = $service->evaluate($supplier, $period);
        $this->assertTrue($partialScore->kpi('quality')->isAvailable);
        $this->assertSame('100.00', $partialScore->kpi('quality')->rawAverageDisplay); // 1/20 = 5% -> 100
        $this->assertFalse($partialScore->kpi('quantity')->isAvailable); // Excluded while Shipment 2 in transit

        // Now Shipment 2 arrives & QC'd (10 Good, 0 NG, 110d) AND a replacement Shipment 3 arrives (1 pc, 1 NG again! 200d, 0 docs):
        $shipment2 = $po->shipments()->firstWhere('status', Shipment::STATUS_SUBMITTED);
        $shipment2->update(['status' => Shipment::STATUS_ARRIVED]);
        $shipItem2 = $shipment2->items()->first();
        $prItem = $shipItem2->quotationItem->prItem;
        $qc2 = QcInspection::create([
            'po_id' => $po->id,
            'shipment_id' => $shipment2->id,
            'inspected_by' => $this->qc->id,
            'status' => 'ok',
            'inspected_at' => CarbonImmutable::parse('2026-12-20 09:00:00', 'Asia/Jakarta')->setTimezone(config('app.timezone')), // 110d from Sep 1 -> avg (80+110)/2 = 95d -> 100
        ]);
        QcItem::create([
            'inspection_id' => $qc2->id,
            'pr_item_id' => $prItem->id,
            'shipment_item_id' => $shipItem2->id,
            'status' => 'ok',
            'good_qty' => 10,
            'ng_qty' => 0,
        ]);

        // Replacement shipment (is_replacement=true): 1 pc, 1 NG again, 200 days, 0 docs
        $replShip = Shipment::create([
            'shipment_number' => 'SHP-MULTI-REPL',
            'supplier_id' => $supplier->id,
            'status' => Shipment::STATUS_ARRIVED,
            'is_replacement' => true,
            'shipment_date' => '2026-06-01',
            'estimated_arrival_date' => '2026-06-15',
            'submitted_at' => CarbonImmutable::parse('2026-06-01 09:00:00', 'Asia/Jakarta')->setTimezone(config('app.timezone')),
            'created_by' => $supplier->id,
        ]);
        $replShipItem = ShipmentItem::create([
            'shipment_id' => $replShip->id,
            'purchase_order_id' => $po->id,
            'quotation_item_id' => $shipItem2->quotation_item_id,
            'shipped_qty' => 1,
            'actual_weight_kg' => 10.0,
        ]);
        $qcRepl = QcInspection::create([
            'po_id' => $po->id,
            'shipment_id' => $replShip->id,
            'inspected_by' => $this->qc->id,
            'status' => 'ng',
            'inspected_at' => CarbonImmutable::parse('2026-12-22 09:00:00', 'Asia/Jakarta')->setTimezone(config('app.timezone')),
        ]);
        QcItem::create([
            'inspection_id' => $qcRepl->id,
            'pr_item_id' => $prItem->id,
            'shipment_item_id' => $replShipItem->id,
            'status' => 'ng',
            'good_qty' => 0,
            'ng_qty' => 1,
        ]);

        $finalScore = $service->evaluate($supplier, $period);
        // Quality includes replacement NG: total NG = 1 + 0 + 1 = 2 / 20 = 10% -> 80!
        $this->assertSame('80.00', $finalScore->kpi('quality')->rawAverageDisplay);
        // Quantity excludes replacement: non-replacement arrived = (9+1) + (10+0) = 20 / 20 = 100% -> 100!
        $this->assertTrue($finalScore->kpi('quantity')->isAvailable);
        $this->assertSame('100.00', $finalScore->kpi('quantity')->rawAverageDisplay);
        // Delivery excludes replacement: avg(80, 110) = 95d <= 100 -> 100!
        $this->assertSame('100.00', $finalScore->kpi('delivery')->rawAverageDisplay);
    }

    public function test_price_weighted_multi_item_cross_period_lookback_and_cross_currency_conversion(): void
    {
        $period = ScorecardPeriod::rolling(12, CarbonImmutable::parse('2026-12-24 12:00:00', 'Asia/Jakarta'));
        $supplier = $this->createImportSupplier('Currency & Multi-Item Supplier');
        $masterA = MaterialMaster::create([
            'material_code' => 'SKD11',
            'normalized_code' => 'SKD11',
            'is_active' => true,
        ]);
        $masterB = MaterialMaster::create([
            'material_code' => 'NAK80',
            'normalized_code' => 'NAK80',
            'is_active' => true,
        ]);

        $rateOld = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 15000,
            'valid_from' => '2025-01-01',
            'created_by' => $this->purchasing->id,
        ]);

        // Historical PO BEFORE 12m window (2025-05-01) in USD @ 15,000:
        // - Material A: 2 lines -> 50 kg @ 1.00 USD (15,000 IDR) + 50 kg @ 1.20 USD (18,000 IDR) => weighted avg = 16,500 IDR/kg
        // - Material B: 100 kg @ 2.00 USD (30,000 IDR/kg)
        $this->seedOrderFlow($supplier, [
            'po_number' => 'PO/OLD/USD',
            'po_created_at' => '2025-05-01 10:00:00',
            'currency' => 'USD',
            'exchange_rate_id' => $rateOld->id,
            'lines' => [
                ['material_master_id' => $masterA->id, 'material_name' => 'SKD11', 'shape' => PrItem::SHAPE_ROUND, 'ordered_qty' => 5, 'weight_per_unit' => 10.0, 'price_per_kg' => 1.00],
                ['material_master_id' => $masterA->id, 'material_name' => 'SKD11', 'shape' => PrItem::SHAPE_ROUND, 'ordered_qty' => 5, 'weight_per_unit' => 10.0, 'price_per_kg' => 1.20],
                ['material_master_id' => $masterB->id, 'material_name' => 'NAK80', 'shape' => PrItem::SHAPE_FLAT, 'ordered_qty' => 10, 'weight_per_unit' => 10.0, 'price_per_kg' => 2.00],
            ],
        ]);

        // Active PO inside window in IDR:
        // - Material A: 80 kg @ 16,830 IDR (+2.00% vs 16,500 -> score 80)
        // - Material B: 20 kg @ 29,500 IDR (-1.67% vs 30,000 -> score 100)
        // Weighted PO Price Score = (80*80 + 20*100) / 100 = 84.00 -> weighted 84 * 25% = 21.00
        $this->seedOrderFlow($supplier, [
            'po_number' => 'PO/CUR/IDR',
            'po_created_at' => '2026-08-01 10:00:00',
            'currency' => 'IDR',
            'lines' => [
                ['material_master_id' => $masterA->id, 'material_name' => 'SKD11', 'shape' => PrItem::SHAPE_ROUND, 'ordered_qty' => 8, 'weight_per_unit' => 10.0, 'price_per_kg' => 16830],
                ['material_master_id' => $masterB->id, 'material_name' => 'NAK80', 'shape' => PrItem::SHAPE_FLAT, 'ordered_qty' => 2, 'weight_per_unit' => 10.0, 'price_per_kg' => 29500],
            ],
            'shipments' => [[
                'submitted_at' => '2026-08-05 09:00:00',
                'qc_inspected_at' => '2026-09-05 09:00:00',
            ]],
        ]);

        $scorecard = app(ImportSupplierScorecardService::class)->evaluate($supplier, $period);
        $this->assertSame('84.00', $scorecard->kpi('price')->rawAverageDisplay);
        $this->assertSame('21.00', $scorecard->kpi('price')->weightedScoreDisplay);
    }

    public function test_price_lookback_finds_the_newest_older_po_that_really_priced_the_material(): void
    {
        [$supplier, $period] = $this->seedPriceHistoryWithUnusableNewerPos();

        $breakdown = app(ImportSupplierScorecardService::class)->evaluate($supplier, $period)->kpi('price')->breakdown;

        $previousPo = [];
        foreach ($breakdown as $po) {
            foreach ($po['items'] as $item) {
                $previousPo[$po['po_number']][$item['material_name']] = [$item['prev_po_number'], $item['price_prev_display'], $item['score']];
            }
        }
        $this->assertSame([
            'PO/NOW/1' => [
                'SKD11' => ['PO/OLD/2', '12000.00', 80],
                'custom steel' => ['PO/OLD/2', '30000.00', 100],
                'DC53' => [null, null, 100],
            ],
            'PO/NOW/2' => ['SKD11' => ['PO/NOW/1', '12120.00', 60]],
        ], $previousPo);
    }

    public function test_older_pos_that_cannot_change_a_price_score_are_not_loaded(): void
    {
        [$supplier, $period] = $this->seedPriceHistoryWithUnusableNewerPos();

        $dataset = app(ScorecardDatasetLoader::class)->loadMany(collect([$supplier]), $period)[$supplier->id];

        $this->assertSame(['PO/OLD/2', 'PO/NOW/1', 'PO/NOW/2'], $dataset->allPriceHistoryPos->pluck('po_number')->all());
    }

    /**
     * Every PO after PO/OLD/2 looks like a newer price for SKD11 but is not one.
     *
     * @return array{User, ScorecardPeriod}
     */
    private function seedPriceHistoryWithUnusableNewerPos(): array
    {
        $supplier = $this->createImportSupplier('Long History Supplier');
        $competitor = $this->createImportSupplier('Competitor');
        $skd11 = MaterialMaster::create(['material_code' => 'SKD11', 'normalized_code' => 'SKD11', 'is_active' => true])->id;
        $dc53 = MaterialMaster::create(['material_code' => 'DC53', 'normalized_code' => 'DC53', 'is_active' => true])->id;
        $line = static fn (?int $master, string $name, ?int $price, int $orderedQty = 10): array => [
            'material_master_id' => $master, 'material_name' => $name, 'shape' => PrItem::SHAPE_ROUND,
            'pr_qty' => 10, 'offered_qty' => 10, 'ordered_qty' => $orderedQty, 'price_per_kg' => $price,
        ];
        $order = fn (string $number, string $date, array $lines, array $extra = [], ?User $for = null): PurchaseOrder => $this->seedOrderFlow(
            $for ?? $supplier,
            ['po_number' => $number, 'po_created_at' => $date.' 10:00:00', 'lines' => $lines] + $extra,
        );

        $order('PO/OLD/1', '2024-03-01', [$line($skd11, 'SKD11', 10000)]);
        $order('PO/OLD/2', '2025-02-01', [$line($skd11, 'SKD11', 12000), $line(null, ' Custom   Steel', 30000)]);
        $order('PO/OLD/NOT-AWARDED', '2025-03-01', [$line($skd11, 'SKD11', 1, orderedQty: 0), $line(null, 'Other', 500)]);
        $order('PO/OLD/NO-PRICE', '2025-04-01', [$line($skd11, 'SKD11', null)]);
        $order('PO/OLD/CANCELLED', '2025-05-01', [$line($skd11, 'SKD11', 2)], ['po_status' => 'cancelled']);
        $order('PO/OLD/COMPETITOR', '2025-06-01', [$line($skd11, 'SKD11', 3)], for: $competitor);
        // Offered at a price, but ordered at zero: only the PHP rule can see that this is no price.
        $free = $order('PO/OLD/FREE', '2025-07-01', [$line($skd11, 'SKD11', 4)]);
        PrItemAward::query()->where('purchase_order_id', $free->id)->update(['ordered_price_per_kg' => 0, 'ordered_amount' => 0]);

        $order('PO/NOW/1', '2026-03-01', [$line($skd11, 'SKD11', 12120), $line(null, 'custom steel', 29000), $line($dc53, 'DC53', 7000)]);
        $order('PO/NOW/2', '2026-06-01', [$line($skd11, 'SKD11', 12500)]);

        return [$supplier, ScorecardPeriod::rolling(12, CarbonImmutable::parse('2026-12-24 12:00:00', 'Asia/Jakarta'))];
    }

    public function test_quarantined_attachments_are_not_counted_and_batch_evaluation_is_constant_queries(): void
    {
        $period = ScorecardPeriod::rolling(12, CarbonImmutable::parse('2026-12-24 12:00:00', 'Asia/Jakarta'));
        $suppliers = collect();
        for ($i = 1; $i <= 5; $i++) {
            $s = $this->createImportSupplier("Batch Supplier {$i}");
            // Supplier 1 gets a QUARANTINED Business License -> must count as 0 pts!
            $this->seedLegalDocument(
                $s,
                SupplierImportLegalDocument::TYPE_BUSINESS_LICENSE,
                inspectionStatus: $i === 1 ? 'QUARANTINED' : 'VALIDATED',
            );
            $this->seedOrderFlow($s, [
                'po_number' => "PO/BATCH/{$i}",
                'po_created_at' => '2026-07-01 10:00:00',
                'pr_invited_at' => '2026-06-25 09:00:00',
                'quote_submitted_at' => '2026-06-27 09:00:00',
                'ordered_qty' => 10,
                'price_per_kg' => 15000,
                'shipments' => [[
                    'submitted_at' => '2026-07-05 09:00:00',
                    'qc_inspected_at' => '2026-08-05 09:00:00',
                    'mtc_inspection_status' => $i === 1 ? 'QUARANTINED' : 'VALIDATED',
                ]],
            ]);
            $suppliers->push($s);
        }

        $service = app(ImportSupplierScorecardService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $service->evaluateMany(collect([$suppliers[0]]), $period);
        $singleQueryCount = count(DB::getQueryLog());

        DB::flushQueryLog();
        $results = $service->evaluateMany($suppliers, $period);
        $batchQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(5, $results);
        $this->assertSame($singleQueryCount, $batchQueryCount, "Batch evaluation must be O(1) queries (1 supplier={$singleQueryCount}, 5 suppliers={$batchQueryCount}).");
        $this->assertLessThanOrEqual(30, $batchQueryCount, "Expected bounded O(1) batch queries, got {$batchQueryCount}.");

        // Supplier 1 had QUARANTINED Business License -> 0.00 legality, and QUARANTINED MTC -> 4/5 docs (7 pts instead of 10)
        $s1 = $results[$suppliers[0]->id];
        $s2 = $results[$suppliers[1]->id];
        $this->assertSame('0.00', $s1->kpi('legality')->weightedScoreDisplay);
        $this->assertSame('3.50', $s2->kpi('legality')->weightedScoreDisplay); // 70 * 5% = 3.50
        $this->assertSame('97.00', $s1->kpi('after_sales')->rawAverageDisplay); // 70 + 20 + 7
        $this->assertSame('100.00', $s2->kpi('after_sales')->rawAverageDisplay); // 70 + 20 + 10
    }

    public function test_in_transit_replacement_does_not_block_quantity_kpi_and_inverted_timestamps_are_excluded(): void
    {
        $period = ScorecardPeriod::rolling(12, CarbonImmutable::parse('2026-12-24 12:00:00', 'Asia/Jakarta'));
        $supplier = $this->createImportSupplier('Edge Case Regression Supplier');

        // PO 1: claim_needed, original shipment arrived & QC'd (14G + 1NG = 15/15 = 100%),
        // PLUS a replacement shipment currently IN TRANSIT (submitted, not yet arrived).
        // Quantity KPI MUST evaluate PO 1 at 100 (replacement in-transit must NOT block Quantity!).
        $po1 = $this->seedOrderFlow($supplier, [
            'po_number' => 'PO/REG/REPL',
            'po_status' => 'claim_needed',
            'po_created_at' => '2026-06-01 10:00:00',
            'pr_invited_at' => '2026-05-20 09:00:00',
            'quote_submitted_at' => '2026-05-25 09:00:00',
            'ordered_qty' => 15,
            'pr_qty' => 15,
            'offered_qty' => 15,
            'price_per_kg' => 15000,
            'shipments' => [
                [
                    'status' => Shipment::STATUS_ARRIVED,
                    'is_replacement' => false,
                    'submitted_at' => '2026-06-10 09:00:00',
                    'qc_inspected_at' => '2026-07-10 09:00:00',
                    'shipped_qty' => 15,
                    'good_qtys' => [0 => 14],
                    'ng_qtys' => [0 => 1],
                ],
                [
                    'status' => Shipment::STATUS_SUBMITTED, // In transit!
                    'is_replacement' => true,
                    'submitted_at' => '2026-08-01 09:00:00',
                    'qc_inspected_at' => null,
                    'shipped_qty' => 1,
                ],
            ],
        ]);

        // PO 2: Corrupted inverted timestamps (QC before shipment submit AND quotation submit before PR invite).
        // Delivery and After Sales MUST exclude PO 2 (never clamp to 0 days -> 100/20 pts!).
        $po2 = $this->seedOrderFlow($supplier, [
            'po_number' => 'PO/REG/INVERT',
            'po_status' => 'completed',
            'po_created_at' => '2026-07-01 10:00:00',
            'pr_invited_at' => '2026-06-20 09:00:00',
            'quote_submitted_at' => '2026-06-15 09:00:00', // 5 days BEFORE PR invite!
            'ordered_qty' => 10,
            'pr_qty' => 10,
            'offered_qty' => 10,
            'price_per_kg' => 15000,
            'shipments' => [[
                'status' => Shipment::STATUS_ARRIVED,
                'is_replacement' => false,
                'submitted_at' => '2026-07-20 09:00:00',
                'qc_inspected_at' => '2026-07-10 09:00:00', // 10 days BEFORE shipment submit!
                'shipped_qty' => 10,
                'good_qty' => 10,
                'ng_qty' => 0,
            ]],
        ]);

        $scorecard = app(ImportSupplierScorecardService::class)->evaluate($supplier, $period);

        // Quantity evaluated BOTH PO 1 (15/15=100) and PO 2 (10/10=100) -> 2 samples, 100.00 raw avg
        $this->assertSame(2, $scorecard->kpi('quantity')->sampleCount);
        $this->assertSame('100.00', $scorecard->kpi('quantity')->rawAverageDisplay);

        // Delivery evaluated ONLY PO 1 (30d -> 100); PO 2 excluded with invalid_timestamp_order
        $this->assertSame(1, $scorecard->kpi('delivery')->sampleCount);
        $this->assertSame(1, $scorecard->kpi('delivery')->excludedCount);
        $po2Delivery = collect($scorecard->kpi('delivery')->breakdown)->firstWhere('po_id', $po2->id);
        $this->assertTrue($po2Delivery['excluded']);
        $this->assertSame('invalid_timestamp_order', $po2Delivery['exclusion_reason']);

        // After Sales evaluated ONLY PO 1; PO 2 excluded due to invalid quotation_response
        $this->assertSame(1, $scorecard->kpi('after_sales')->sampleCount);
        $this->assertSame(1, $scorecard->kpi('after_sales')->excludedCount);
        $po2AfterSales = collect($scorecard->kpi('after_sales')->breakdown)->firstWhere('po_id', $po2->id);
        $this->assertTrue($po2AfterSales['excluded']);
        $this->assertSame('missing_sub_variables:quotation_response', $po2AfterSales['exclusion_reason']);

        // Security/integrity regression: metadata-only draft shipment update MUST still reject claim from a different PO
        $claimOnPo2 = MaterialClaim::create([
            'inspection_id' => $po2->qcInspections()->firstOrFail()->id,
            'po_id' => $po2->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $supplier->id,
            'status' => MaterialClaim::STATUS_PENDING,
            'description' => 'NG defect',
        ]);

        $draftOnPo1 = Shipment::create([
            'shipment_number' => 'SHP-DRAFT-REG-001',
            'supplier_id' => $supplier->id,
            'status' => Shipment::STATUS_DRAFT,
            'shipment_date' => '2026-08-10',
            'estimated_arrival_date' => '2026-08-25',
            'created_by' => $supplier->id,
        ]);
        $po1QItem = $po1->orderedLines()->first()->quotationItem;
        ShipmentItem::create([
            'shipment_id' => $draftOnPo1->id,
            'purchase_order_id' => $po1->id,
            'quotation_item_id' => $po1QItem->id,
            'shipped_qty' => 1,
            'actual_weight_kg' => '10.0000',
        ]);

        $this->expectException(BusinessRuleArgumentException::class);
        app(ShipmentService::class)->updateDraft($draftOnPo1, $supplier, [
            'shipment_date' => '2026-08-10',
            'estimated_arrival_date' => '2026-08-25',
            'is_replacement' => true,
            'replacement_claim_id' => $claimOnPo2->id,
        ]);
    }
}

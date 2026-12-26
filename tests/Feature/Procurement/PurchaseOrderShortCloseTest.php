<?php

namespace Tests\Feature\Procurement;

use App\Models\MaterialClaim;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\QcItem;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\ShipmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class PurchaseOrderShortCloseTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{purchasing: User, supplier: User, qc: User, po: PurchaseOrder, qItem: QuotationItem, prItem: PrItem, shipment: Shipment}
     */
    private function seedPartiallyDeliveredPo(): array
    {
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $qc = User::factory()->create(['role' => 'qc']);
        $supplier = User::factory()->create(['role' => 'supplier']);
        $supplier->supplierScopes()->firstOrCreate(['scope' => 'import']);

        $period = Period::create([
            'name' => '2026-12',
            'month' => 12,
            'year' => 2026,
            'created_by' => $purchasing->id,
        ]);
        $pr = PurchaseRequisition::create([
            'pr_number' => 'PR/2026/SC-001',
            'period_id' => $period->id,
            'created_by' => $purchasing->id,
            'status' => 'open',
            'scope' => 'all',
        ]);
        $prItem = PrItem::create([
            'pr_id' => $pr->id,
            'material_name' => 'SKD11',
            'shape' => 'round_bar',
            'quantity' => 15,
            'weight_needed' => 10.0,
        ]);
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'status' => 'accepted',
            'submitted_at' => now()->subDays(20),
            'first_submitted_at' => now()->subDays(20),
        ]);
        $qItem = QuotationItem::create([
            'quotation_id' => $quotation->id,
            'pr_item_id' => $prItem->id,
            'is_available' => true,
            'available_qty' => 15,
            'price_per_kg' => 10.0,
            'amount' => 1500.0,
        ]);
        $po = PurchaseOrder::create([
            'po_number' => 'PO/12/2026/001',
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'status' => 'active',
            'created_by' => $purchasing->id,
        ]);
        $po->quotations()->attach($quotation->id);

        $shipment = Shipment::create([
            'shipment_number' => 'SHP-SC-001',
            'supplier_id' => $supplier->id,
            'status' => Shipment::STATUS_ARRIVED,
            'shipment_date' => now()->subDays(10)->toDateString(),
            'estimated_arrival_date' => now()->subDays(2)->toDateString(),
            'submitted_at' => now()->subDays(10),
            'created_by' => $supplier->id,
        ]);
        $shipItem = ShipmentItem::create([
            'shipment_id' => $shipment->id,
            'purchase_order_id' => $po->id,
            'quotation_item_id' => $qItem->id,
            'shipped_qty' => 14,
            'actual_weight_kg' => 140.0,
        ]);

        $inspection = QcInspection::create([
            'po_id' => $po->id,
            'shipment_id' => $shipment->id,
            'inspected_by' => $qc->id,
            'status' => 'ok',
            'inspected_at' => now()->subDay(),
        ]);
        QcItem::create([
            'inspection_id' => $inspection->id,
            'pr_item_id' => $prItem->id,
            'shipment_item_id' => $shipItem->id,
            'status' => 'ok',
            'good_qty' => 14,
            'ng_qty' => 0,
        ]);

        return compact('purchasing', 'supplier', 'qc', 'po', 'qItem', 'prItem', 'shipment');
    }

    public function test_purchasing_can_short_close_eligible_partially_delivered_po(): void
    {
        $ctx = $this->seedPartiallyDeliveredPo();
        $po = $ctx['po'];

        $this->assertTrue($po->canBeShortClosed());

        $this->actingAs($ctx['purchasing'])
            ->post(route('purchasing.purchase-orders.short-close', $po), [
                'short_close_reason' => 'Supplier confirmed 1 pc shortage will not be backordered.',
            ])
            ->assertRedirect(route('purchasing.purchase-orders.show', $po));

        $po->refresh();
        $this->assertSame('completed', $po->status);
        $this->assertNotNull($po->short_closed_at);
        $this->assertSame($ctx['purchasing']->id, (int) $po->short_closed_by);
        $this->assertSame('Supplier confirmed 1 pc shortage will not be backordered.', $po->short_close_reason);
        $this->assertFalse($po->canBeShortClosed());
    }

    public function test_short_close_is_blocked_when_in_transit_or_open_claim_or_uninspected_or_non_purchasing(): void
    {
        $ctx = $this->seedPartiallyDeliveredPo();
        $po = $ctx['po'];

        // Supplier forbidden.
        $this->actingAs($ctx['supplier'])
            ->post(route('purchasing.purchase-orders.short-close', $po), [
                'short_close_reason' => 'Attempt by supplier',
            ])
            ->assertForbidden();

        // Missing reason fails validation.
        $this->actingAs($ctx['purchasing'])
            ->post(route('purchasing.purchase-orders.short-close', $po), [
                'short_close_reason' => '',
            ])
            ->assertSessionHasErrors('short_close_reason');

        // Open claim blocks short-close.
        $claim = MaterialClaim::create([
            'inspection_id' => $po->qcInspections()->first()->id,
            'po_id' => $po->id,
            'submitted_by' => $ctx['purchasing']->id,
            'supplier_id' => $ctx['supplier']->id,
            'status' => MaterialClaim::STATUS_PENDING,
            'description' => 'Open defect claim',
        ]);
        $this->assertFalse($po->fresh()->canBeShortClosed());

        $this->actingAs($ctx['purchasing'])
            ->post(route('purchasing.purchase-orders.short-close', $po), [
                'short_close_reason' => 'Trying to short-close with open claim',
            ])
            ->assertSessionHas('error');

        $claim->update(['status' => MaterialClaim::STATUS_RESOLVED]);

        // In-transit shipment blocks short-close.
        $inTransit = Shipment::create([
            'shipment_number' => 'SHP-SC-002',
            'supplier_id' => $ctx['supplier']->id,
            'status' => Shipment::STATUS_SUBMITTED,
            'shipment_date' => now()->toDateString(),
            'estimated_arrival_date' => now()->addDays(7)->toDateString(),
            'submitted_at' => now(),
            'created_by' => $ctx['supplier']->id,
        ]);
        ShipmentItem::create([
            'shipment_id' => $inTransit->id,
            'purchase_order_id' => $po->id,
            'quotation_item_id' => $ctx['qItem']->id,
            'shipped_qty' => 1,
            'actual_weight_kg' => 10.0,
        ]);

        $this->assertFalse($po->fresh()->canBeShortClosed());
        $this->actingAs($ctx['purchasing'])
            ->post(route('purchasing.purchase-orders.short-close', $po), [
                'short_close_reason' => 'Trying with in-transit shipment',
            ])
            ->assertSessionHas('error');
    }

    public function test_replacement_shipment_flag_and_claim_ownership_validation(): void
    {
        $ctx = $this->seedPartiallyDeliveredPo();
        $otherSupplier = User::factory()->create(['role' => 'supplier']);
        $otherSupplier->supplierScopes()->firstOrCreate(['scope' => 'import']);

        $ownClaim = MaterialClaim::create([
            'inspection_id' => $ctx['po']->qcInspections()->first()->id,
            'po_id' => $ctx['po']->id,
            'submitted_by' => $ctx['purchasing']->id,
            'supplier_id' => $ctx['supplier']->id,
            'status' => MaterialClaim::STATUS_RESOLVED,
            'description' => 'Resolved claim for replacement',
        ]);

        $service = app(ShipmentService::class);
        $replacement = $service->createDraft($ctx['supplier'], [
            'shipment_date' => now()->toDateString(),
            'estimated_arrival_date' => now()->addDays(10)->toDateString(),
            'invoice_number' => 'INV-REPL-001',
            'is_replacement' => true,
            'replacement_claim_id' => $ownClaim->id,
            'items' => [[
                'purchase_order_id' => $ctx['po']->id,
                'quotation_item_id' => $ctx['qItem']->id,
                'shipped_qty' => 1,
                'actual_weight_kg' => 10.0,
            ]],
        ]);

        $this->assertTrue($replacement->is_replacement);
        $this->assertSame($ownClaim->id, (int) $replacement->replacement_claim_id);

        // Cross-supplier claim ownership is rejected.
        $this->expectException(InvalidArgumentException::class);
        $service->createDraft($otherSupplier, [
            'shipment_date' => now()->toDateString(),
            'estimated_arrival_date' => now()->addDays(10)->toDateString(),
            'invoice_number' => 'INV-REPL-002',
            'is_replacement' => true,
            'replacement_claim_id' => $ownClaim->id,
        ]);
    }
}

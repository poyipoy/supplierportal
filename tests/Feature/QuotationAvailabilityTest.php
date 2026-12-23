<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\ExchangeRate;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\PrItemAwardService;
use App\Services\PurchaseOrderGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class QuotationAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $supplier;

    private User $otherSupplier;

    private int $requisitionSequence = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $this->otherSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
    }

    public function test_availability_columns_exist_and_supplier_availability_is_sanitized_by_shape(): void
    {
        $this->assertTrue(Schema::hasColumns('quotation_items', [
            'available_qty',
            'available_thickness',
            'available_d_inner',
            'available_d_outer',
            'available_width',
            'available_length',
            'is_available',
            'available_length_min',
            'available_length_max',
            'offered_weight_per_unit',
            'offered_weight_source',
        ]));

        $pr = $this->createRequisition([
            [
                'shape' => PrItem::SHAPE_FLAT,
                'quantity' => 2,
                'thickness' => 1.2,
                'width' => 120,
                'length' => 240,
                'weight_needed' => 10,
            ],
            [
                'shape' => PrItem::SHAPE_ROUND,
                'quantity' => 3,
                'd_outer' => 20,
                'length' => 300,
                'weight_needed' => 5,
            ],
            [
                'shape' => PrItem::SHAPE_HOLLOW,
                'quantity' => 4,
                'd_inner' => 10,
                'd_outer' => 20,
                'length' => 400,
                'weight_needed' => 2,
            ],
        ]);

        $payload = $this->quotationPayload($pr);
        $payload['items'][0] = array_merge($payload['items'][0], [
            'available_qty' => 2,
            'available_thickness' => 1.3,
            'available_width' => 125,
            'available_length' => 245,
            'available_d_inner' => 999,
            'available_d_outer' => 999,
        ]);
        $payload['items'][1] = array_merge($payload['items'][1], [
            'available_qty' => 3,
            'available_thickness' => 999,
            'available_d_inner' => 999,
            'available_d_outer' => 21,
            'available_width' => 999,
            'available_length' => 305,
        ]);
        $payload['items'][2] = array_merge($payload['items'][2], [
            'available_qty' => 3,
            'available_thickness' => 999,
            'available_d_inner' => 11,
            'available_d_outer' => 21,
            'available_width' => 999,
            'available_length' => 405,
        ]);

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect(route('supplier.quotations.period', $pr->period_id));

        $quotation = Quotation::where('pr_id', $pr->id)->where('supplier_id', $this->supplier->id)->firstOrFail();
        $items = $quotation->items()->with('prItem')->get()->keyBy('pr_item_id');

        $flat = $items->get($pr->items[0]->id);
        $this->assertSame(2, $flat->available_qty);
        $this->assertSame('1.3000', $flat->available_thickness);
        $this->assertSame('125.0000', $flat->available_width);
        $this->assertSame('245.0000', $flat->available_length);
        $this->assertNull($flat->available_d_inner);
        $this->assertNull($flat->available_d_outer);

        $round = $items->get($pr->items[1]->id);
        $this->assertSame('21.0000', $round->available_d_outer);
        $this->assertSame('305.0000', $round->available_length);
        $this->assertNull($round->available_thickness);
        $this->assertNull($round->available_d_inner);
        $this->assertNull($round->available_width);

        $hollow = $items->get($pr->items[2]->id);
        $this->assertSame('11.0000', $hollow->available_d_inner);
        $this->assertSame('21.0000', $hollow->available_d_outer);
        $this->assertSame('405.0000', $hollow->available_length);
        $this->assertNull($hollow->available_thickness);
        $this->assertNull($hollow->available_width);

        // Amount always uses the requested total weight: 2 × 10 kg × 2.5.
        $this->assertSame('50.0000', $flat->amount);
    }

    public function test_supplier_quotation_create_and_draft_edit_render_width_after_thickness(): void
    {
        $pr = $this->createRequisition();
        $dimensionHeaders = [
            '<th scope="col">Thickness</th>',
            '<th scope="col">Width</th>',
            '<th scope="col">Outer D.</th>',
            '<th scope="col">Inner D.</th>',
            '<th scope="col">Length</th>',
        ];

        $this->actingAs($this->supplier)
            ->get(route('supplier.quotations.create', $pr))
            ->assertOk()
            ->assertSeeInOrder($dimensionHeaders, false);

        $this->createDraftQuotation($pr, $this->supplier, 7.5);

        $this->actingAs($this->supplier)
            ->get(route('supplier.quotations.create', $pr))
            ->assertOk()
            ->assertSeeInOrder($dimensionHeaders, false);
    }

    public function test_supplier_hollow_availability_rejects_invalid_pair_without_replacing_draft_items(): void
    {
        $pr = $this->createRequisition([[
            'shape' => PrItem::SHAPE_HOLLOW,
            'quantity' => 1,
            'd_inner' => 10,
            'd_outer' => 20,
            'length' => 400,
            'weight_needed' => 2,
        ]]);
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 7.5);
        $existingItem = $quotation->items()->firstOrFail();
        $payload = $this->quotationPayload($pr);
        $payload['items'][0] = array_merge($payload['items'][0], [
            'is_available' => true,
            'available_qty' => 1,
            'available_d_inner' => 20,
            'available_d_outer' => 20,
            'available_length' => 400,
            'offered_weight_per_unit' => 2,
            'price_per_kg' => 9,
        ]);

        $this->actingAs($this->supplier)
            ->from(route('supplier.quotations.create', $pr))
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect(route('supplier.quotations.create', $pr))
            ->assertSessionHasErrors('items.0.available_d_inner');

        $this->assertSame('7.5000', $existingItem->fresh()->price_per_kg);
        $this->assertCount(1, $quotation->fresh()->items);
    }

    public function test_availability_is_optional_and_legacy_quotation_remains_viewable(): void
    {
        $pr = $this->createRequisition();

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $this->quotationPayload($pr))
            ->assertRedirect();

        $quotation = Quotation::where('pr_id', $pr->id)->where('supplier_id', $this->supplier->id)->firstOrFail();
        $item = $quotation->items()->with('prItem')->firstOrFail();

        $this->assertNull($item->available_qty);
        $this->assertSame('Not Specified', $item->availability_comparison['specification']['label']);

        $this->actingAs($this->supplier)
            ->get(route('supplier.quotations.create', $pr))
            ->assertOk()
            ->assertSee('Row Type')
            ->assertSee('Requested')
            ->assertSee('Offer')
            ->assertSee('Not Available')
            ->assertSee('Total Offer Amount')
            ->assertSee('quotation-sticky-number', false)
            ->assertSee('quotation-sticky-material', false)
            ->assertSee('quotation-sticky-row-type', false)
            ->assertSee('data-adasi-matrix', false)
            ->assertSee('data-matrix-sticky="start" data-matrix-col="row-type"', false)
            ->assertSee('data-quotation-entry-config', false)
            ->assertSee('quotation-sticky-total', false)
            ->assertSee('quotation-calculated', false)
            ->assertSee('mtc-file-input', false)
            ->assertSee('available_length_input', false)
            ->assertSee('offered_weight_per_unit', false)
            ->assertSee('offered_weight_manual_override', false)
            ->assertSee('Offer Qty cannot exceed the requested Qty', false)
            ->assertDontSee('Extra supply capacity belongs in Notes; Offer Qty cannot exceed Requested Qty.', false)
            ->assertSee('Accepted files: PDF, JPG, or PNG (maximum 5MB).', false)
            ->assertSee('aria-describedby="mtcFileHelp', false)
            ->assertSee('availability-toggle', false)
            ->assertSee('quotation-material-section', false)
            ->assertSee('Submit quotation with all requested items marked Not Available?', false);

        // The paired-row table styles moved from an inline <style> block into app.css tokens.
        $view = file_get_contents(resource_path('views/supplier/quotations/create.blade.php'));
        $this->assertStringNotContainsString('<style', $view);
        $this->assertStringNotContainsString('<script>', $view);
        $css = file_get_contents(resource_path('css/app.css'));
        $this->assertStringContainsString('border-right: 1px solid var(--md-outline) !important', $css);
        $this->assertStringContainsString('border-collapse: separate !important', $css);
        $this->assertStringContainsString('min-width: var(--q-table-width) !important', $css);
        $this->assertStringContainsString('height: 3.75rem;', $css);

        $this->actingAs($this->supplier)
            ->get(route('supplier.quotations.show', $quotation))
            ->assertOk()
            // D14: shared read-only detail uses the canonical comparison label.
            ->assertSee('Not Specified');

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.quotations.show', $quotation))
            ->assertNotFound();

        ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => now()->subDay(),
            'created_by' => $this->purchasing->id,
        ]);
        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), [
                ...$this->quotationPayload($pr),
                'action' => 'submitted',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Requested vs Offered')
            ->assertSee('Not Specified');
    }

    public function test_amount_uses_fresh_manual_weight_and_quantity_for_draft_and_revision(): void
    {
        $pr = $this->createRequisition([[
            'quantity' => 3,
            'weight_needed' => 4.125,
            'weight_calculation_status' => PrItem::WEIGHT_STATUS_MANUAL,
        ]]);

        $payload = $this->quotationPayload($pr);
        $payload['items'][0]['price_per_kg'] = 2.25;

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect();

        $quotationItem = Quotation::where('pr_id', $pr->id)
            ->where('supplier_id', $this->supplier->id)
            ->firstOrFail()
            ->items()
            ->firstOrFail();

        $this->assertSame('27.8438', $quotationItem->amount);

        // Simulate a PR quantity/weight update after the draft was first saved.
        // The quotation controller must not use a cached relation for the next save.
        $prItem = $pr->items->firstOrFail();
        $prItem->update([
            'quantity' => 4,
            'weight_needed' => 5.5,
        ]);
        $payload['items'][0]['price_per_kg'] = 3;

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect();

        $this->assertSame(
            '66.0000',
            Quotation::where('pr_id', $pr->id)
                ->where('supplier_id', $this->supplier->id)
                ->firstOrFail()
                ->items()
                ->firstOrFail()
                ->amount,
        );
    }

    public function test_submitted_amount_is_server_authoritative_and_idr_snapshot_is_available(): void
    {
        ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => now()->subDay(),
            'created_by' => $this->purchasing->id,
        ]);

        $pr = $this->createRequisition([[
            'quantity' => 2,
            'weight_needed' => 7.5,
            'weight_calculation_status' => PrItem::WEIGHT_STATUS_MANUAL,
        ]]);
        $payload = $this->quotationPayload($pr);
        $payload['action'] = 'submitted';
        $payload['items'][0]['price_per_kg'] = 4.2;

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect();

        $quotation = Quotation::where('pr_id', $pr->id)
            ->where('supplier_id', $this->supplier->id)
            ->firstOrFail();
        $item = $quotation->items()->firstOrFail();

        $this->assertSame('63.0000', $item->amount);
        $this->assertNotNull($quotation->submitted_at);
        $this->assertNotNull($quotation->exchange_rate_id);
        $this->assertSame(1008000.0, round((float) $item->amount * 16000, 1));
    }

    public function test_quotation_detail_recovers_an_eligible_legacy_zero_amount_for_display(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 2.5);
        $quotation->update(['status' => Quotation::STATUS_SUBMITTED, 'submitted_at' => now()]);
        $item = $quotation->items()->firstOrFail();
        $item->update(['amount' => 0]);

        $this->actingAs($this->supplier)
            ->get(route('supplier.quotations.show', $quotation))
            ->assertOk()
            ->assertSee('data-offer-amount="50"', false)
            ->assertDontSee('data-offer-amount="50.00"', false);

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.quotations.show', $quotation))
            ->assertOk()
            ->assertSee('data-offer-amount="50"', false)
            ->assertDontSee('data-offer-amount="50.00"', false);
    }

    public function test_zero_amount_repair_command_is_dry_run_until_explicitly_enabled(): void
    {
        $pr = $this->createRequisition([
            ['weight_needed' => 10],
            ['weight_needed' => 0],
        ]);
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 2.5);
        $quotation->items()->update(['amount' => 0]);

        $this->artisan('quotations:repair-zero-amounts')
            ->assertExitCode(0);

        $this->assertSame(['0.0000', '0.0000'], $quotation->items()->orderBy('id')->pluck('amount')->all());

        $this->artisan('quotations:repair-zero-amounts', ['--execute' => true])
            ->assertExitCode(0);

        $amounts = $quotation->items()->orderBy('id')->pluck('amount')->all();
        $this->assertSame('50.0000', $amounts[0]);
        $this->assertSame('0.0000', $amounts[1]);
    }

    public function test_zero_amount_repair_command_does_not_rewrite_offer_rows(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 2.5);
        $quotationItem = $quotation->items()->firstOrFail();
        $quotationItem->update([
            'amount' => 0,
            'is_available' => true,
            'available_qty' => 1,
            'offered_weight_per_unit' => 2.4,
            'offered_weight_source' => 'estimated',
        ]);

        $this->artisan('quotations:repair-zero-amounts', ['--execute' => true])
            ->assertExitCode(0);

        $this->assertSame('0.0000', $quotationItem->fresh()->amount);
    }

    public function test_supplier_cannot_submit_items_from_another_pr_or_replace_existing_items(): void
    {
        $pr = $this->createRequisition();
        $otherPr = $this->createRequisition();
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 7.5);
        $existingItem = $quotation->items()->firstOrFail();

        $payload = $this->quotationPayload($pr);
        $payload['items'][0]['pr_item_id'] = $otherPr->items->first()->id;
        $payload['items'][0]['price_per_kg'] = 99;

        $this->actingAs($this->supplier)
            ->from(route('supplier.quotations.create', $pr))
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect(route('supplier.quotations.create', $pr))
            ->assertSessionHasErrors('items.0.pr_item_id');

        $this->assertSame('7.5000', $existingItem->fresh()->price_per_kg);
        $this->assertCount(1, $quotation->fresh()->items);
    }

    public function test_duplicate_or_incomplete_item_sets_are_rejected_before_the_quotation_is_changed(): void
    {
        $pr = $this->createRequisition([[], []]);
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 3.5);
        $firstItemId = $pr->items[0]->id;

        $duplicatePayload = $this->quotationPayload($pr);
        $duplicatePayload['items'][1]['pr_item_id'] = $firstItemId;

        $this->actingAs($this->supplier)
            ->from(route('supplier.quotations.create', $pr))
            ->post(route('supplier.quotations.store', $pr), $duplicatePayload)
            ->assertRedirect(route('supplier.quotations.create', $pr))
            ->assertSessionHasErrors('items.1.pr_item_id');

        $incompletePayload = $this->quotationPayload($pr);
        array_pop($incompletePayload['items']);

        $this->actingAs($this->supplier)
            ->from(route('supplier.quotations.create', $pr))
            ->post(route('supplier.quotations.store', $pr), $incompletePayload)
            ->assertRedirect(route('supplier.quotations.create', $pr))
            ->assertSessionHasErrors('items');

        $this->assertCount(2, $quotation->fresh()->items);
    }

    public function test_supplier_submission_does_not_modify_another_suppliers_quotation(): void
    {
        $pr = $this->createRequisition();
        $pr->invitedSuppliers()->sync([$this->supplier->id, $this->otherSupplier->id]);
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 4.25);

        $payload = $this->quotationPayload($pr);
        $payload['items'][0]['available_qty'] = 2;

        $this->actingAs($this->otherSupplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect();

        $this->assertSame('4.2500', $quotation->items()->firstOrFail()->fresh()->price_per_kg);
        $this->assertDatabaseHas('quotations', [
            'pr_id' => $pr->id,
            'supplier_id' => $this->otherSupplier->id,
        ]);
    }

    public function test_purchasing_comparison_reports_independent_quantity_and_specification_statuses(): void
    {
        $pr = $this->createRequisition([[
            'shape' => PrItem::SHAPE_FLAT,
            'quantity' => 5,
            'thickness' => 1,
            'width' => 100,
            'length' => 200,
        ]]);
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 2.5);
        $item = $quotation->items()->firstOrFail();

        $item->update([
            'available_qty' => 3,
            'available_thickness' => 1.2,
            'available_width' => 100,
            'available_length' => 200,
        ]);
        $comparison = $item->fresh()->load('prItem')->availability_comparison;

        $this->assertSame('shortage', $comparison['quantity']['code']);
        $this->assertSame('different', $comparison['specification']['code']);

        $item->update([
            'available_qty' => 5,
            'available_thickness' => 1.0001,
            'available_width' => 100,
            'available_length' => 200,
        ]);
        $comparison = $item->fresh()->load('prItem')->availability_comparison;

        $this->assertSame('match', $comparison['quantity']['code']);
        $this->assertSame('exact', $comparison['specification']['code']);
    }

    public function test_explicit_available_offer_uses_auto_weight_and_offer_amount(): void
    {
        $material = MaterialMaster::create([
            'material_code' => 'OFFER-AUTO-'.uniqid(),
            'normalized_code' => 'OFFER-AUTO-'.uniqid(),
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'is_active' => true,
        ]);
        $pr = $this->createRequisition([[
            'quantity' => 2,
            'thickness' => 1,
            'width' => 100,
            'length' => 200,
            'material_master_id' => $material->id,
            'weight_needed' => 10,
        ]]);
        $item = $pr->items->firstOrFail();
        $payload = $this->quotationPayload($pr);
        $payload['items'][0] = [
            'pr_item_id' => $item->id,
            'is_available' => true,
            'available_qty' => 1,
            'available_thickness' => 1,
            'available_width' => 100,
            'available_length_input' => '200',
            'price_per_kg' => 100,
            'notes' => 'Offer note',
        ];

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect();

        $quotationItem = Quotation::where('pr_id', $pr->id)
            ->where('supplier_id', $this->supplier->id)
            ->firstOrFail()
            ->items()
            ->firstOrFail();

        $this->assertTrue($quotationItem->is_available);
        $this->assertSame('auto', $quotationItem->offered_weight_source);
        $this->assertSame('0.1570', $quotationItem->offered_weight_per_unit);
        $this->assertSame('0.1570', $quotationItem->offered_total_weight === null
            ? null
            : number_format($quotationItem->offered_total_weight, 4, '.', ''));
        $this->assertSame('15.7000', $quotationItem->amount);
        $this->assertSame(2000.0, $quotationItem->requested_amount);
    }

    public function test_range_length_requires_estimated_weight_and_persists_offer_amount(): void
    {
        $pr = $this->createRequisition([[
            'quantity' => 2,
            'length' => 2400,
            'weight_needed' => 10,
        ]]);
        $item = $pr->items->firstOrFail();
        $payload = $this->quotationPayload($pr);
        $payload['items'][0] = [
            'pr_item_id' => $item->id,
            'is_available' => true,
            'available_qty' => 2,
            'available_thickness' => 1,
            'available_width' => 100,
            'available_length_input' => '2300 - 2500',
            'offered_weight_per_unit' => 2.4,
            'price_per_kg' => 100,
            'notes' => 'Range offer',
        ];

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect();

        $quotationItem = Quotation::where('pr_id', $pr->id)
            ->where('supplier_id', $this->supplier->id)
            ->firstOrFail()
            ->items()
            ->with('prItem')
            ->firstOrFail();

        $this->assertNull($quotationItem->available_length);
        $this->assertSame('2300.0000', $quotationItem->available_length_min);
        $this->assertSame('2500.0000', $quotationItem->available_length_max);
        $this->assertSame('estimated', $quotationItem->offered_weight_source);
        $this->assertSame('480.0000', $quotationItem->amount);
        $this->assertSame('within_range', $quotationItem->availability_comparison['specification']['code']);
    }

    public function test_submitted_available_offer_requires_authoritative_weight(): void
    {
        ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => now()->subMinute(),
            'created_by' => $this->purchasing->id,
        ]);
        $pr = $this->createRequisition([['quantity' => 2]]);
        $payload = $this->quotationPayload($pr);
        $payload['action'] = 'submitted';
        $payload['items'][0] = [
            'pr_item_id' => $pr->items->firstOrFail()->id,
            'is_available' => true,
            'available_qty' => 2,
            'available_thickness' => 1,
            'available_width' => 100,
            'available_length_input' => '200',
            'price_per_kg' => 100,
        ];

        $this->actingAs($this->supplier)
            ->from(route('supplier.quotations.create', $pr))
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect(route('supplier.quotations.create', $pr))
            ->assertSessionHasErrors('items.0.offered_weight_per_unit');

        $this->assertDatabaseCount('quotations', 0);
    }

    public function test_manual_offer_weight_is_persisted_as_estimated(): void
    {
        $pr = $this->createRequisition([['quantity' => 2]]);
        $payload = $this->quotationPayload($pr);
        $payload['items'][0] = [
            'pr_item_id' => $pr->items->firstOrFail()->id,
            'is_available' => true,
            'available_qty' => 1,
            'offered_weight_per_unit' => 1.2345,
            'offered_weight_manual_override' => true,
            'price_per_kg' => 100,
        ];

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect();

        $item = Quotation::where('pr_id', $pr->id)
            ->where('supplier_id', $this->supplier->id)
            ->firstOrFail()
            ->items()
            ->firstOrFail();

        $this->assertSame('estimated', $item->offered_weight_source);
        $this->assertSame('1.2345', $item->offered_weight_per_unit);
        $this->assertSame('123.4500', $item->amount);
    }

    public function test_explicit_available_quantity_above_requested_is_rejected_without_writes(): void
    {
        $pr = $this->createRequisition([['quantity' => 2]]);
        $payload = $this->quotationPayload($pr);
        $payload['items'][0] = array_merge($payload['items'][0], [
            'is_available' => true,
            'available_qty' => 3,
            'offered_weight_per_unit' => 2,
        ]);

        $this->actingAs($this->supplier)
            ->from(route('supplier.quotations.create', $pr))
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect(route('supplier.quotations.create', $pr))
            ->assertSessionHasErrors('items.0.available_qty');

        $this->assertDatabaseCount('quotations', 0);
    }

    public function test_surplus_flag_without_the_write_path_still_rejects_surplus(): void
    {
        config(['procurement.allow_offer_surplus' => true, 'procurement.ordered_quantity_write_enabled' => false]);
        $pr = $this->createRequisition([['quantity' => 2]]);
        $payload = $this->quotationPayload($pr);
        $payload['items'][0] = array_merge($payload['items'][0], [
            'is_available' => true,
            'available_qty' => 3,
            'offered_weight_per_unit' => 2,
        ]);

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertSessionHasErrors('items.0.available_qty');

        $this->assertDatabaseCount('quotations', 0);
    }

    public function test_surplus_offer_is_saved_when_surplus_is_effective_and_pr_quantity_is_unchanged(): void
    {
        config(['procurement.allow_offer_surplus' => true, 'procurement.ordered_quantity_write_enabled' => true]);
        $pr = $this->createRequisition([['quantity' => 10]]);
        $payload = $this->quotationPayload($pr);
        $payload['items'][0] = array_merge($payload['items'][0], [
            'is_available' => true,
            'available_qty' => 15,
            'offered_weight_per_unit' => 2,
            'offered_weight_manual_override' => true,
            'price_per_kg' => 100,
        ]);

        $this->actingAs($this->supplier)
            ->get(route('supplier.quotations.create', $pr))
            ->assertOk()
            ->assertDontSee('max="10"', false);

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $quotation = Quotation::where('pr_id', $pr->id)->firstOrFail();
        $item = $quotation->items()->with('prItem')->firstOrFail();
        $this->assertSame(15, $item->available_qty);
        $this->assertSame(10, $item->prItem->fresh()->quantity_value);
        $this->assertSame('3000.0000', $item->amount);
        $this->assertSame('surplus', $item->availability_comparison['quantity']['code']);
        $this->assertSame(5, $item->availability_comparison['quantity']['delta']);

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.quotations.show', $quotation))
            ->assertNotFound();

        // Zero is still refused with the flag on.
        $invalidPayload = $payload;
        $invalidPayload['items'][0]['available_qty'] = 0;
        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $invalidPayload)
            ->assertSessionHasErrors('items.0.available_qty');

        ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => now()->subDay(),
            'created_by' => $this->purchasing->id,
        ]);
        $this->post(route('supplier.quotations.store', $pr), [...$payload, 'action' => 'submitted'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Surplus +5');
    }

    public function test_not_available_clears_offer_fields_and_can_be_submitted(): void
    {
        ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => now()->subMinute(),
            'created_by' => $this->purchasing->id,
        ]);
        $pr = $this->createRequisition([['quantity' => 2]]);
        $payload = $this->quotationPayload($pr);
        $payload['action'] = 'submitted';
        $payload['items'][0] = [
            'pr_item_id' => $pr->items->firstOrFail()->id,
            'is_available' => false,
            'available_qty' => 99,
            'available_length_input' => 'bad-range',
            'offered_weight_per_unit' => 99,
            'price_per_kg' => 99,
            'notes' => 'Not available note',
        ];

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect();

        $quotation = Quotation::where('pr_id', $pr->id)->where('supplier_id', $this->supplier->id)->firstOrFail();
        $item = $quotation->items()->firstOrFail();
        $this->assertSame('all_unavailable', $quotation->status);
        $this->assertFalse($item->is_available);
        $this->assertNull($item->price_per_kg);
        $this->assertSame('0.0000', $item->amount);
        $this->assertNull($item->available_qty);
        $this->assertNull($item->offered_weight_per_unit);
        $this->assertSame('Not available note', $item->notes);
        $this->assertSame('not_available', $item->availability_comparison['specification']['code']);

        $this->assertFalse($quotation->hasAvailableItems());

        $this->actingAs($this->supplier)
            ->get(route('supplier.quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Not Available');

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Not Available')
            ->assertSee('No available materials')
            ->assertDontSee('Create PO from Quotation')
            ->assertDontSee('Reject Quotation');

        // Purchasing cannot navigate to PO creation for an unavailable quotation
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.create', $quotation))
            ->assertRedirect()
            ->assertSessionHas('error');

        // Purchasing cannot accept a quotation with no available items
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.quotations.accept', $quotation), ['expected_offer_version' => 1])
            ->assertRedirect()
            ->assertSessionHas('error');

        // Purchasing cannot reject a quotation with no available items
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.quotations.reject', $quotation), [
                'expected_offer_version' => 1,
                'reviewer_notes' => 'Unavailable quotation rejection',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        // Purchasing cannot store a PO for an unavailable quotation
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.purchase-orders.store'), [
                'quotation_ids' => [$quotation->id],
                'estimated_arrival' => now()->addDays(10)->toDateString(),
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        // Purchasing CAN request revision for an all_unavailable quotation
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.quotations.request-revision', $quotation), [
                'expected_offer_version' => 1,
                'revision_note' => 'Please provide alternative specifications.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('revision_requested', $quotation->fresh()->status);
    }

    public function test_quotation_state_machine_transitions_between_all_unavailable_and_submitted_on_revision(): void
    {
        ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => now()->subMinute(),
            'created_by' => $this->purchasing->id,
        ]);

        $pr = $this->createRequisition([
            ['material_name' => 'Plate A', 'shape' => 'Flat', 'thickness' => 10, 'width' => 1000, 'length' => 2000, 'quantity' => 2, 'weight_needed' => 100],
            ['material_name' => 'Plate B', 'shape' => 'Flat', 'thickness' => 12, 'width' => 1000, 'length' => 2000, 'quantity' => 1, 'weight_needed' => 120],
        ]);
        $prItemA = $pr->items[0];
        $prItemB = $pr->items[1];

        // 1. Initial submit with all items NOT available -> status = all_unavailable
        $payloadUnavailable = $this->quotationPayload($pr);
        $payloadUnavailable['action'] = 'submitted';
        $payloadUnavailable['items'] = [
            [
                'pr_item_id' => $prItemA->id,
                'is_available' => false,
                'notes' => 'Out of stock',
            ],
            [
                'pr_item_id' => $prItemB->id,
                'is_available' => false,
                'notes' => 'Out of stock',
            ],
        ];

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payloadUnavailable)
            ->assertRedirect();

        $quotation = Quotation::where('pr_id', $pr->id)->where('supplier_id', $this->supplier->id)->firstOrFail();
        $this->assertSame('all_unavailable', $quotation->status);
        $this->assertSame('bidding', $pr->fresh()->status);

        // 2. Purchasing requests revision
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.quotations.request-revision', $quotation), [
                'expected_offer_version' => 1,
                'revision_note' => 'Please check if Plate A can be supplied.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('revision_requested', $quotation->fresh()->status);

        // 3. Supplier resubmits with Plate A available and Plate B unavailable -> status becomes 'submitted'
        $payloadPartial = $this->quotationPayload($pr);
        $payloadPartial['action'] = 'submitted';
        $payloadPartial['items'] = [
            [
                'pr_item_id' => $prItemA->id,
                'is_available' => true,
                'available_qty' => 2,
                'available_thickness' => 10,
                'available_width' => 1000,
                'available_length_input' => '2000',
                'offered_weight_per_unit' => 100,
                'price_per_kg' => 3.50,
            ],
            [
                'pr_item_id' => $prItemB->id,
                'is_available' => false,
                'notes' => 'Still out of stock',
            ],
        ];

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payloadPartial)
            ->assertRedirect();

        $this->assertSame('submitted', $quotation->fresh()->status);

        // 4. Purchasing requests another revision
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.quotations.request-revision', $quotation), [
                'expected_offer_version' => 2,
                'revision_note' => 'Please recheck Plate A stock.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('revision_requested', $quotation->fresh()->status);

        // 5. Supplier resubmits with all items unavailable again -> status transitions back to 'all_unavailable'
        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payloadUnavailable)
            ->assertRedirect();

        $this->assertSame('all_unavailable', $quotation->fresh()->status);
        $this->assertSame('bidding', $pr->fresh()->status);
    }

    public function test_revision_cannot_delete_awards_or_shipment_lineage(): void
    {
        $pr = $this->createRequisition([[], []]);
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 2.5);
        $quotation->update(['status' => 'submitted']);
        $item = $quotation->items()->firstOrFail();
        $award = app(PrItemAwardService::class)->awardItem($pr->items[0], $item, $this->purchasing);
        $po = app(PurchaseOrderGenerationService::class)->generateFromAwards([$award->id], $this->purchasing)->first();
        $shipment = Shipment::create([
            'supplier_id' => $this->supplier->id, 'shipment_number' => 'SHP/LOCK/001',
            'status' => 'draft', 'created_by' => $this->supplier->id,
        ]);
        $line = ShipmentItem::create([
            'shipment_id' => $shipment->id, 'purchase_order_id' => $po->id,
            'quotation_item_id' => $item->id, 'pr_item_award_id' => $award->id, 'shipped_qty' => 1, 'actual_weight_kg' => '1.0000',
        ]);
        $conversation = $this->quotationConversation($quotation);
        $this->actingAs($this->purchasing)->postJson(route('conversations.quick-action', $conversation), [
            'expected_offer_version' => 1,
            'action' => 'request_price_revision', 'note' => 'Stale revision attempt',
        ])->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->assertSame('accepted', $quotation->fresh()->status);
        $this->assertDatabaseCount('messages', 0);

        // Defense in depth for an old/inconsistent revision state with a PO link.
        $quotation->update(['status' => 'revision_requested']);
        $ids = $quotation->items()->pluck('id')->all();
        $this->actingAs($this->supplier)->post(route('supplier.quotations.store', $pr), $this->quotationPayload($pr))
            ->assertRedirect()->assertSessionHas('error');
        $this->assertSame($ids, $quotation->items()->pluck('id')->all());
        $this->assertDatabaseHas('pr_item_awards', ['id' => $award->id, 'purchase_order_id' => $po->id]);
        $this->assertDatabaseHas('shipment_items', ['id' => $line->id, 'quotation_item_id' => $item->id, 'pr_item_award_id' => $award->id]);
    }

    public function test_unassigned_award_also_blocks_destructive_supplier_revision(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 2.5);
        $quotation->update(['status' => 'submitted']);
        $item = $quotation->items()->firstOrFail();
        $award = app(PrItemAwardService::class)->awardItem($pr->items[0], $item, $this->purchasing);
        $quotation->update(['status' => 'revision_requested']);
        $this->actingAs($this->supplier)->post(route('supplier.quotations.store', $pr), $this->quotationPayload($pr))
            ->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseHas('quotation_items', ['id' => $item->id, 'quotation_id' => $quotation->id]);
        $this->assertDatabaseHas('pr_item_awards', ['id' => $award->id, 'quotation_item_id' => $item->id, 'purchase_order_id' => null]);
    }

    public function test_supplier_save_revalidates_a_quotation_changed_after_its_initial_read(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 2.5);
        $ids = $quotation->items()->pluck('id')->all();
        $changed = false;
        Quotation::retrieved(function (Quotation $loaded) use ($quotation, &$changed): void {
            if (! $changed && $loaded->id === $quotation->id) {
                $changed = true;
                DB::table('quotations')->where('id', $quotation->id)->update(['status' => 'accepted']);
            }
        });
        $this->actingAs($this->supplier)->post(route('supplier.quotations.store', $pr), $this->quotationPayload($pr))
            ->assertRedirect()->assertSessionHas('error');
        $this->assertTrue($changed);
        $this->assertSame('accepted', $quotation->fresh()->status);
        $this->assertSame($ids, $quotation->items()->pluck('id')->all());
    }

    /**
     * The Create Quotation page submits via resources/js/async-form-submit.js (fetch with
     * Accept: application/json), so Request::expectsJson() is true for every real submit.
     * A business-rule guard inside store() that throws a plain RuntimeException must still
     * surface as a 422 with a user-facing message here — not an unhandled 500, which the
     * client can only render as the generic "Action could not be completed" toast.
     */
    public function test_async_json_submit_surfaces_locked_quotation_error_instead_of_a_raw_500(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 2.5);
        $ids = $quotation->items()->pluck('id')->all();
        $changed = false;
        Quotation::retrieved(function (Quotation $loaded) use ($quotation, &$changed): void {
            if (! $changed && $loaded->id === $quotation->id) {
                $changed = true;
                DB::table('quotations')->where('id', $quotation->id)->update(['status' => 'accepted']);
            }
        });

        $response = $this->actingAs($this->supplier)
            ->postJson(route('supplier.quotations.store', $pr), $this->quotationPayload($pr));

        $response->assertStatus(422);
        $response->assertJsonStructure(['message', 'errors']);

        $this->assertTrue($changed);
        $this->assertSame('accepted', $quotation->fresh()->status);
        $this->assertSame($ids, $quotation->items()->pluck('id')->all());
    }

    public function test_quick_action_revalidates_after_the_initial_quotation_read(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createDraftQuotation($pr, $this->supplier, 2.5);
        $quotation->update(['status' => 'submitted']);
        $conversation = $this->quotationConversation($quotation);
        $changed = false;
        Quotation::retrieved(function (Quotation $loaded) use ($quotation, &$changed): void {
            if (! $changed && $loaded->id === $quotation->id) {
                $changed = true;
                DB::table('quotations')->where('id', $quotation->id)->update(['status' => 'accepted']);
            }
        });
        $this->actingAs($this->purchasing)->postJson(route('conversations.quick-action', $conversation), [
            'expected_offer_version' => 1,
            'action' => 'request_price_revision', 'note' => 'Please revise',
        ])->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->assertTrue($changed);
        $this->assertSame('accepted', $quotation->fresh()->status);
        $this->assertDatabaseCount('messages', 0);
    }

    public function test_single_item_all_unavailable_can_be_submitted_without_commercial_terms(): void
    {
        $pr = $this->createRequisition([['quantity' => 2]]);
        $prItem = $pr->items->firstOrFail();

        $payload = [
            'action' => 'submitted',
            'items' => [
                [
                    'pr_item_id' => $prItem->id,
                    'is_available' => false,
                    'notes' => 'Out of stock at mill',
                ],
            ],
        ];

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertRedirect();

        $quotation = Quotation::where('pr_id', $pr->id)->where('supplier_id', $this->supplier->id)->firstOrFail();
        $this->assertSame(Quotation::STATUS_ALL_UNAVAILABLE, $quotation->status);
        $this->assertNull($quotation->estimated_delivery);
        $this->assertNull($quotation->payment_terms);
        $this->assertNull($quotation->validity_period);
        $this->assertSame('USD', $quotation->currency);
        $this->assertNull($quotation->exchange_rate_id);

        $item = $quotation->items()->firstOrFail();
        $this->assertFalse($item->is_available);
        $this->assertNull($item->price_per_kg);
        $this->assertSame('0.0000', $item->amount);
    }

    public function test_all_unavailable_submission_succeeds_even_when_currency_has_no_exchange_rate(): void
    {
        ExchangeRate::query()->delete();
        $pr = $this->createRequisition([['quantity' => 1]]);
        $prItem = $pr->items->firstOrFail();

        $payload = [
            'action' => 'submitted',
            'currency' => 'CNY',
            'items' => [
                [
                    'pr_item_id' => $prItem->id,
                    'is_available' => false,
                ],
            ],
        ];

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertSessionDoesntHaveErrors()
            ->assertRedirect();

        $quotation = Quotation::where('pr_id', $pr->id)->where('supplier_id', $this->supplier->id)->firstOrFail();
        $this->assertSame(Quotation::STATUS_ALL_UNAVAILABLE, $quotation->status);
        $this->assertSame('CNY', $quotation->currency);
        $this->assertNull($quotation->exchange_rate_id);
    }

    public function test_multi_item_pr_all_unavailable_can_be_submitted_without_commercial_terms(): void
    {
        $pr = $this->createRequisition([
            ['quantity' => 1],
            ['quantity' => 2],
            ['quantity' => 3],
        ]);

        $payload = [
            'action' => 'submitted',
            'items' => $pr->items->map(fn (PrItem $item) => [
                'pr_item_id' => $item->id,
                'is_available' => false,
            ])->values()->all(),
        ];

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertSessionDoesntHaveErrors()
            ->assertRedirect();

        $quotation = Quotation::where('pr_id', $pr->id)->where('supplier_id', $this->supplier->id)->firstOrFail();
        $this->assertSame(Quotation::STATUS_ALL_UNAVAILABLE, $quotation->status);
        $this->assertCount(3, $quotation->items);
        $this->assertFalse($quotation->hasAvailableItems());
    }

    public function test_available_items_still_strictly_require_commercial_terms_and_valid_rate(): void
    {
        $pr = $this->createRequisition([
            ['quantity' => 1],
            ['quantity' => 2],
        ]);

        $payload = [
            'action' => 'submitted',
            'currency' => 'USD',
            // Missing estimated_delivery, payment_terms, validity_period
            'items' => [
                [
                    'pr_item_id' => $pr->items[0]->id,
                    'is_available' => true,
                    'price_per_kg' => 10,
                    'offered_weight_per_unit' => 5,
                    'available_qty' => 1,
                ],
                [
                    'pr_item_id' => $pr->items[1]->id,
                    'is_available' => false,
                ],
            ],
        ];

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertSessionHasErrors(['estimated_delivery', 'payment_terms', 'validity_period']);
    }

    public function test_quotation_draft_can_be_saved_with_partial_or_empty_commercial_terms(): void
    {
        $pr = $this->createRequisition([['quantity' => 1]]);
        $prItem = $pr->items->firstOrFail();

        $payload = [
            'action' => 'draft',
            // No currency, estimated_delivery, payment_terms, validity_period
            'items' => [
                [
                    'pr_item_id' => $prItem->id,
                    'is_available' => true,
                    'price_per_kg' => 12.5,
                ],
            ],
        ];

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertSessionDoesntHaveErrors()
            ->assertRedirect();

        $quotation = Quotation::where('pr_id', $pr->id)->where('supplier_id', $this->supplier->id)->firstOrFail();
        $this->assertSame(Quotation::STATUS_DRAFT, $quotation->status);
        $this->assertSame('USD', $quotation->currency);
    }

    public function test_all_unavailable_preserves_general_notes_while_commercial_terms_are_null_and_view_renders_disabled_notice(): void
    {
        $pr = $this->createRequisition([['quantity' => 1]]);
        $prItem = $pr->items->firstOrFail();

        $response = $this->actingAs($this->supplier)->get(route('supplier.quotations.create', $pr));
        $response->assertOk();
        $response->assertSee('allUnavailableTermsNotice', false);
        $response->assertSee('Delivery timeline, validity period, and payment terms are disabled', false);
        $response->assertSee('name="general_notes"', false);
        $response->assertSee('data-quotation-entry-config', false);
        $module = file_get_contents(resource_path('js/quotation-entry-form.js'));
        $this->assertStringContainsString('window.updateCommercialTermsState = api.updateCommercialTermsState', $module);
        $this->assertStringContainsString('window.isAllItemsUnavailable = api.isAllItemsUnavailable', $module);

        $payload = [
            'action' => 'submitted',
            'general_notes' => 'Currently experiencing supply chain delay from overseas mill',
            'items' => [
                [
                    'pr_item_id' => $prItem->id,
                    'is_available' => false,
                ],
            ],
        ];

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertSessionDoesntHaveErrors()
            ->assertRedirect();

        $quotation = Quotation::where('pr_id', $pr->id)->where('supplier_id', $this->supplier->id)->firstOrFail();
        $this->assertSame(Quotation::STATUS_ALL_UNAVAILABLE, $quotation->status);
        $this->assertNull($quotation->estimated_delivery);
        $this->assertNull($quotation->payment_terms);
        $this->assertNull($quotation->validity_period);
        $this->assertSame('Currently experiencing supply chain delay from overseas mill', $quotation->general_notes);
    }

    private function quotationConversation(Quotation $quotation): Conversation
    {
        return Conversation::create([
            'conversable_type' => PurchaseRequisition::class, 'conversable_id' => $quotation->pr_id,
            'purchasing_user_id' => $this->purchasing->id, 'supplier_user_id' => $this->supplier->id,
            'status' => Conversation::STATUS_OPEN,
        ]);
    }

    private function createRequisition(array $items = [[]]): PurchaseRequisition
    {
        $period = Period::create([
            'name' => 'Availability Test '.$this->requisitionSequence,
            'month' => 8,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/08/2026/'.str_pad((string) $this->requisitionSequence++, 3, '0', STR_PAD_LEFT),
            'status' => 'submitted',
            'notes' => 'Availability test requisition',
        ]);

        foreach ($items as $index => $item) {
            PrItem::create(array_merge([
                'pr_id' => $pr->id,
                'hs_code' => '7209.16.00',
                'material_name' => 'Material '.($index + 1),
                'quantity' => 2,
                'shape' => PrItem::SHAPE_FLAT,
                'thickness' => 1,
                'width' => 100,
                'length' => 200,
                'weight_needed' => 10,
            ], $item));
        }

        return $pr->fresh(['items', 'invitedSuppliers']);
    }

    private function quotationPayload(PurchaseRequisition $pr): array
    {
        return [
            'action' => 'draft',
            'currency' => 'USD',
            'estimated_delivery' => now()->addDays(14)->toDateString(),
            'validity_period' => now()->addDays(30)->toDateString(),
            'payment_terms' => 'TT 30 Days',
            'general_notes' => 'Availability test',
            'items' => $pr->items->map(fn (PrItem $item) => [
                'pr_item_id' => $item->id,
                'price_per_kg' => 2.5,
                'notes' => 'Item note',
            ])->values()->all(),
        ];
    }

    private function createDraftQuotation(PurchaseRequisition $pr, User $supplier, float $price): Quotation
    {
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'status' => Quotation::STATUS_DRAFT,
            'estimated_delivery' => now()->addDays(14),
            'payment_terms' => 'TT 30 Days',
            'validity_period' => now()->addDays(30),
        ]);

        foreach ($pr->items as $item) {
            $quotation->items()->create([
                'pr_item_id' => $item->id,
                'price_per_kg' => $price,
                'amount' => $price * $item->total_weight,
            ]);
        }

        return $quotation;
    }
}

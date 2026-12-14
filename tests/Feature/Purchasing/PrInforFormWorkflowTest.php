<?php

namespace Tests\Feature\Purchasing;

use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Support\Procurement\LogisticsTerms;
use Database\Seeders\MaterialHsCodeMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrInforFormWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private Period $period;

    private MaterialMaster $material;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MaterialHsCodeMasterSeeder::class);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->period = Period::create([
            'name' => 'December 2026',
            'month' => 12,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $this->material = MaterialMaster::where('material_code', 'SCM440')->firstOrFail();
    }

    public function test_create_pr_renders_infor_tdpur2600m000_three_tab_layout_and_lines_toolbar(): void
    {
        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.requisitions.create'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-pr-infor-form', $html);
        $this->assertStringContainsString('data-pr-tab="requisition"', $html);
        $this->assertStringContainsString('data-pr-tab="details"', $html);
        $this->assertStringContainsString('data-pr-tab="remarks"', $html);
        $this->assertStringContainsString('data-pr-splitter', $html);
        $this->assertStringContainsString('data-pr-select-all', $html);
        $this->assertStringContainsString('data-pr-line-filter-row', $html);
        $this->assertStringContainsString('data-pr-line-filter-toggle', $html);
        $this->assertStringContainsString('data-pr-cmd="save-exit"', $html);
        $this->assertStringContainsString('data-pr-cmd="save"', $html);
        $this->assertStringContainsString('data-pr-cmd="revert"', $html);
        $this->assertStringNotContainsString('pr-sticky-action', $html);
        $this->assertStringNotContainsString('ui-table--bordered', $html);
        $this->assertStringNotContainsString('hs-status-badge', $html);
        $this->assertStringNotContainsString('<span class="ui-input-group-text">kg</span>', $html);
        $this->assertStringContainsString('colspan="2"', $html);
        $this->assertStringContainsString('data-lookup-entity="units"', $html);
        $this->assertStringContainsString('data-pr-col-filter="quantity"', $html);
        $this->assertStringContainsString('data-pr-col-filter="unit"', $html);
    }

    public function test_store_draft_with_save_mode_stay_redirects_to_edit_while_exit_returns_to_index(): void
    {
        $payload = [
            'period_id' => $this->period->id,
            'action' => 'draft',
            'save_mode' => 'stay',
            'notes' => 'Stay on edit form',
            'items' => [[
                'material_master_id' => $this->material->id,
                'material_name' => $this->material->material_code,
                'quantity' => 5,
            ]],
        ];

        $stayResponse = $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $payload);

        $created = PurchaseRequisition::latest('id')->firstOrFail();
        $stayResponse->assertRedirect(route('purchasing.requisitions.edit', $created));

        $exitResponse = $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), array_merge($payload, [
                'save_mode' => 'exit',
                'notes' => 'Return to list',
            ]));

        $exitResponse->assertRedirect(route('purchasing.requisitions.index'));
    }

    public function test_update_draft_with_save_mode_stay_keeps_operator_on_edit_form(): void
    {
        $pr = PurchaseRequisition::create([
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'draft',
        ]);

        $response = $this->actingAs($this->purchasing)
            ->put(route('purchasing.requisitions.update', $pr), [
                'period_id' => $this->period->id,
                'action' => 'draft',
                'save_mode' => 'stay',
                'notes' => 'Updated while staying',
                'items' => [[
                    'material_master_id' => $this->material->id,
                    'material_name' => $this->material->material_code,
                    'quantity' => 3,
                ]],
            ]);

        $response->assertRedirect(route('purchasing.requisitions.edit', $pr));
        $this->assertSame('Updated while staying', $pr->fresh()->notes);
    }

    public function test_submit_validation_still_requires_delivery_logistics_terms_and_duplicate_prefills_create(): void
    {
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), [
                'period_id' => $this->period->id,
                'action' => 'submitted',
                'items' => [[
                    'material_master_id' => $this->material->id,
                    'material_name' => $this->material->material_code,
                    'quantity' => 2,
                ]],
            ])
            ->assertSessionHasErrors(['port_of_discharge', 'incoterm']);

        $source = PurchaseRequisition::create([
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'notes' => 'Source PR copy note',
            'status' => 'draft',
        ]);
        $source->items()->create([
            'material_master_id' => $this->material->id,
            'material_name' => $this->material->material_code,
            'quantity' => 4,
            'weight_needed' => '12.5000',
        ]);

        $dupHtml = $this->actingAs($this->purchasing)
            ->get(route('purchasing.requisitions.create', ['duplicate' => $source->getRouteKey()]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Source PR copy note', $dupHtml);
        $this->assertStringContainsString($this->material->material_code, $dupHtml);
        $this->assertStringNotContainsString('name="items[0][id]"', $dupHtml);
    }

    public function test_pr_persists_normalizes_validates_and_displays_item_unit_through_draft_edit_submit_and_detail(): void
    {
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), [
                'period_id' => $this->period->id,
                'action' => 'draft',
                'save_mode' => 'stay',
                'items' => [[
                    'material_master_id' => $this->material->id,
                    'material_name' => $this->material->material_code,
                    'quantity' => 5,
                    'unit' => 'invalid_uom',
                ]],
            ])
            ->assertSessionHasErrors(['items.0.unit']);

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), [
                'period_id' => $this->period->id,
                'action' => 'draft',
                'save_mode' => 'stay',
                'items' => [
                    [
                        'material_master_id' => $this->material->id,
                        'material_name' => $this->material->material_code,
                        'shape' => 'Flat',
                        'thickness' => 10,
                        'width' => 100,
                        'length' => 1000,
                        'quantity' => 4,
                        'unit' => ' SET ',
                    ],
                    [
                        'material_master_id' => $this->material->id,
                        'material_name' => $this->material->material_code,
                        'shape' => 'Flat',
                        'thickness' => 12,
                        'width' => 120,
                        'length' => 1000,
                        'quantity' => 2,
                        'unit' => '',
                    ],
                ],
            ]);

        $pr = PurchaseRequisition::latest('id')->firstOrFail();
        $pr->load('items');
        $this->assertSame('set', $pr->items[0]->unit);
        $this->assertSame('pcs', $pr->items[1]->unit);

        $editHtml = $this->actingAs($this->purchasing)
            ->get(route('purchasing.requisitions.edit', $pr))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('ui-table--bordered', $editHtml);
        $this->assertStringNotContainsString('hs-status-badge', $editHtml);
        $this->assertStringContainsString('value="set"', $editHtml);

        $this->actingAs($this->purchasing)
            ->put(route('purchasing.requisitions.update', $pr), [
                'period_id' => $this->period->id,
                'action' => 'draft',
                'save_mode' => 'exit',
                'port_of_discharge' => LogisticsTerms::ports()[0],
                'incoterm' => LogisticsTerms::incoterms()[0],
                'items' => [[
                    'id' => $pr->items[0]->id,
                    'material_master_id' => $this->material->id,
                    'material_name' => $this->material->material_code,
                    'shape' => 'Flat',
                    'thickness' => 10,
                    'width' => 100,
                    'length' => 1000,
                    'quantity' => 7,
                    'unit' => 'kg',
                ]],
            ])
            ->assertRedirect(route('purchasing.requisitions.index'));

        $pr->refresh()->load('items');
        $this->assertSame('kg', $pr->items[0]->unit);

        $this->actingAs($this->purchasing)
            ->put(route('purchasing.requisitions.submit', $pr))
            ->assertRedirect();
        $this->assertSame('kg', $pr->items()->firstOrFail()->unit);

        $showHtml = $this->actingAs($this->purchasing)
            ->get(route('purchasing.requisitions.show', $pr))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('7 kg', $showHtml);
    }
}

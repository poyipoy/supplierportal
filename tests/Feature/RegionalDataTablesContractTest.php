<?php

namespace Tests\Feature;

use App\Models\ExchangeRate;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ShipmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RegionalDataTablesContractTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $supplierA;

    private User $supplierB;

    private Period $period;

    private ExchangeRate $rate;

    private ShipmentService $shipments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purchasing = User::factory()->create(['role' => 'purchasing']);
        $this->supplierA = User::factory()->create(['role' => 'supplier']);
        $this->supplierB = User::factory()->create(['role' => 'supplier']);
        $this->period = Period::create(['name' => 'Shipment Regional', 'month' => 9, 'year' => 2026, 'status' => 'open', 'created_by' => $this->purchasing->id]);
        $this->rate = ExchangeRate::create(['currency' => 'USD', 'rate_to_idr' => 1, 'valid_from' => '2026-09-01', 'created_by' => $this->purchasing->id]);
        $this->shipments = app(ShipmentService::class);
    }

    public function test_system_grid_keeps_legacy_shipment_contract_and_supplier_scope(): void
    {
        $early = $this->shipment($this->supplierA, 'SH-REG-001', '2026-09-30', '2026-10-03', '2026-10-02', 1250, '1234.5678');
        $late = $this->shipment($this->supplierA, 'SH-REG-002', '2026-10-02', '2026-10-05', null, 25, '0.1250');
        $foreign = $this->shipment($this->supplierB, 'SH-REG-003', '2026-10-01', '2026-10-04', null, 5, '4.2500');
        $queries = $this->watchPreferences();
        $response = $this->shipmentGrid($this->supplierA, 'supplier', ['date_from' => '2026-09-01', 'date_to' => '2026-10-31'])
            ->assertOk()
            ->assertJsonPath('pagination.total', 2);
        $rows = collect($response->json('data'))->keyBy(fn (array $row): string => (string) ($row['cells']['shipment_number']['raw'] ?? ''));
        $this->assertSame(
            [$late->shipment_number, $early->shipment_number],
            array_map(fn (array $row): string => (string) ($row['cells']['shipment_number']['raw'] ?? ''), $response->json('data'))
        );
        $this->assertSame('2026-09-30', $rows[$early->shipment_number]['cells']['shipment_date']['raw']);
        $this->assertSame('30 Sep 2026', $rows[$early->shipment_number]['cells']['shipment_date']['formatted']);
        $this->assertSame('2026-10-02', $rows[$late->shipment_number]['cells']['shipment_date']['raw']);
        $this->assertSame('02 Oct 2026', $rows[$late->shipment_number]['cells']['shipment_date']['formatted']);
        $this->assertSame('1234.57 Kg', $rows[$early->shipment_number]['cells']['actual_weight']['formatted']);
        $this->assertSame('1234.5678', $rows[$early->shipment_number]['cells']['actual_weight']['raw']);
        $this->assertStringNotContainsString($foreign->shipment_number, $response->getContent());
        $this->assertLessThanOrEqual(1, $queries->count);
        $this->assertSame('2026-09-30', $early->fresh()->shipment_date->toDateString());
        $this->assertSame('2026-10-02', $early->fresh()->actual_arrival_date->toDateString());
    }

    public function test_regional_grid_shipment_keeps_requested_sort_filter_and_precision(): void
    {
        $late = $this->shipment($this->supplierA, 'SH-REG-004', '2026-10-02', '2026-10-05', null, 25, '0.1250');
        $early = $this->shipment($this->supplierA, 'SH-REG-005', '2026-09-30', '2026-10-03', '2026-10-02', 1250, '1234.5678');
        $foreign = $this->shipment($this->supplierB, 'SH-REG-006', '2026-10-01', '2026-10-04', null, 5, '4.2500');
        $this->preference($this->supplierA);
        $queries = $this->watchPreferences();
        // Client-requested sort on shipment_date overrides defaultOrder() in both directions.
        $ascending = $this->shipmentGrid($this->supplierA, 'supplier', [
            'date_from' => '2026-09-01',
            'date_to' => '2026-10-31',
            'sort' => [['col' => 'shipment_date', 'dir' => 'asc']],
        ])->assertOk();
        $this->assertLessThanOrEqual(1, $queries->count);
        $rowsAsc = $ascending->json('data');
        $this->assertSame(
            [$early->shipment_number, $late->shipment_number],
            array_map(fn (array $row): string => (string) ($row['cells']['shipment_number']['raw'] ?? ''), $rowsAsc)
        );
        $this->assertSame('2026-09-30', $rowsAsc[0]['cells']['shipment_date']['raw']);
        $this->assertSame('30/09/2026', $rowsAsc[0]['cells']['shipment_date']['formatted']);
        $this->assertSame('02/10/2026', $rowsAsc[1]['cells']['shipment_date']['formatted']);
        $this->assertSame('1.250 pcs', $rowsAsc[0]['cells']['total_qty']['formatted']);
        $this->assertSame('1.234,57 Kg', $rowsAsc[0]['cells']['actual_weight']['formatted']);
        $this->assertSame('1234.5678', $rowsAsc[0]['cells']['actual_weight']['raw']);
        $this->assertSame('25 pcs', $rowsAsc[1]['cells']['total_qty']['formatted']);
        $this->assertSame('0,13 Kg', $rowsAsc[1]['cells']['actual_weight']['formatted']);
        $this->assertSame('0.1250', $rowsAsc[1]['cells']['actual_weight']['raw']);
        $this->assertSame('2026-10-02', $early->fresh()->actual_arrival_date->toDateString());
        $this->assertStringNotContainsString($foreign->shipment_number, $ascending->getContent());

        $queries->count = 0;
        $descending = $this->shipmentGrid($this->supplierA, 'supplier', [
            'date_from' => '2026-09-01',
            'date_to' => '2026-10-31',
            'sort' => [['col' => 'shipment_date', 'dir' => 'desc']],
        ])->assertOk();
        $this->assertLessThanOrEqual(1, $queries->count);
        $rowsDesc = $descending->json('data');
        $this->assertSame(
            [$late->shipment_number, $early->shipment_number],
            array_map(fn (array $row): string => (string) ($row['cells']['shipment_number']['raw'] ?? ''), $rowsDesc)
        );
        $this->assertSame('2026-10-02', $rowsDesc[0]['cells']['shipment_date']['raw']);
        $this->assertSame('02/10/2026', $rowsDesc[0]['cells']['shipment_date']['formatted']);

        $filtered = $this->shipmentGrid($this->supplierA, 'supplier', ['date_from' => '2026-10-01', 'status' => 'draft'])->assertOk();
        $this->assertSame(
            [$late->shipment_number],
            array_map(fn (array $row): string => (string) ($row['cells']['shipment_number']['raw'] ?? ''), $filtered->json('data'))
        );
        $this->assertSame('2026-09-30', $early->fresh()->shipment_date->toDateString());
    }

    public function test_purchasing_grid_and_page_shell_share_regional_date_text(): void
    {
        $shipment = $this->shipment($this->supplierA, 'SH-REG-004', '2026-09-30', '2026-10-03', '2026-10-02', 1250, '1234.5678');
        $this->preference($this->purchasing);

        $queries = $this->watchPreferences();
        $html = $this->actingAs($this->purchasing)->get(route('purchasing.shipments.index'))->assertOk()->getContent();
        $this->assertLessThanOrEqual(1, $queries->count);
        $this->assertStringContainsString('data-adasi-ag-grid', $html);
        $this->assertStringContainsString(route('purchasing.shipments.grid-data'), $html);
        $this->assertStringNotContainsString('30 Sep 2026', $html);

        $queries->count = 0;
        $grid = $this->shipmentGrid($this->purchasing, 'purchasing', [
            'supplier_id' => $this->supplierA->hash,
            'date_from' => '2026-09-30',
            'date_to' => '2026-10-02',
            'sort' => [['col' => 'shipment_date', 'dir' => 'desc']],
        ])
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);
        $this->assertLessThanOrEqual(1, $queries->count);
        $row = $grid->json('data.0');
        $this->assertSame($shipment->shipment_number, $row['cells']['shipment_number']['raw']);
        $this->assertSame('2026-09-30', $row['cells']['shipment_date']['raw']);
        $this->assertSame('30/09/2026', $row['cells']['shipment_date']['formatted']);
        $this->assertSame('02/10/2026', $row['cells']['actual_arrival']['formatted']);
        $this->assertSame('1.234,57 Kg', $row['cells']['actual_weight']['formatted']);
        $this->assertStringContainsString(
            route('purchasing.shipments.show', $shipment, false),
            json_encode($row['actions'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
        );
    }

    public function test_shipment_tables_render_the_display_alias_but_keep_the_original_sql_name(): void
    {
        foreach ([
            'purchasing/shipments/index.blade.php' => 'purchasing.shipments.grid-data',
            'supplier/shipments/index.blade.php' => 'supplier.shipments.grid-data',
        ] as $view => $gridRouteName) {
            $source = file_get_contents(resource_path('views/'.$view));
            $this->assertStringContainsString('<x-ui.ag-grid', $source);
            $this->assertStringContainsString($gridRouteName, $source);
        }

        // Supplier AG Grid sorts on SQL shipment_date in both directions while keeping regional display formatting
        $early = $this->shipment($this->supplierA, 'SH-REG-AG-1', '2026-09-30', '2026-10-03', null, 20, '10.2500');
        $late = $this->shipment($this->supplierA, 'SH-REG-AG-2', '2026-10-02', '2026-10-05', null, 30, '20.5000');
        $this->preference($this->supplierA);

        $asc = $this->actingAs($this->supplierA)
            ->getJson(route('supplier.shipments.grid-data', [
                'sort' => [['col' => 'shipment_date', 'dir' => 'asc']],
            ]))
            ->assertOk();
        $this->assertSame([$early->shipment_number, $late->shipment_number], array_map(fn ($r) => $r['cells']['shipment_number']['raw'], $asc->json('data')));
        $this->assertSame('30/09/2026', $asc->json('data.0.cells.shipment_date.formatted'));
        $this->assertSame('02/10/2026', $asc->json('data.1.cells.shipment_date.formatted'));

        $desc = $this->actingAs($this->supplierA)
            ->getJson(route('supplier.shipments.grid-data', [
                'sort' => [['col' => 'shipment_date', 'dir' => 'desc']],
            ]))
            ->assertOk();
        $this->assertSame([$late->shipment_number, $early->shipment_number], array_map(fn ($r) => $r['cells']['shipment_number']['raw'], $desc->json('data')));
    }

    private function shipmentGrid(User $user, string $portal, array $extra = [])
    {
        $url = route($portal === 'supplier' ? 'supplier.shipments.grid-data' : 'purchasing.shipments.grid-data');
        $parameters = $extra + ['page' => 1, 'per_page' => 25];

        return $this->actingAs($user)->getJson($url.'?'.http_build_query($parameters));
    }

    private function preference(User $user): void
    {
        $defaults = config('user_preferences.defaults');
        unset($defaults['sidebar_revision']);
        $user->preference()->create([...$defaults, 'timezone' => 'Asia/Jakarta', 'date_format' => 'dmy', 'time_format' => '12h', 'number_format' => 'indonesian']);
    }

    private function watchPreferences(): object
    {
        $counter = (object) ['count' => 0];
        DB::listen(function ($query) use ($counter): void {
            if (str_contains(strtolower($query->sql), 'user_preferences')) {
                $counter->count++;
            }
        });

        return $counter;
    }

    private function shipment(User $supplier, string $number, string $date, string $eta, ?string $arrival, int $quantity, string $weight): Shipment
    {
        $requisition = PurchaseRequisition::create(['period_id' => $this->period->id, 'created_by' => $this->purchasing->id, 'pr_number' => 'REQ-'.$number, 'status' => 'completed']);
        $prItem = $requisition->items()->create(['hs_code' => '7209.16.00', 'material_name' => 'Regional Plate', 'quantity' => 2, 'shape' => 'Flat', 'thickness' => 2.5, 'width' => 1000, 'length' => 2000, 'weight_needed' => 100]);
        $quotation = Quotation::create(['pr_id' => $requisition->id, 'supplier_id' => $supplier->id, 'exchange_rate_id' => $this->rate->id, 'currency' => 'USD', 'status' => 'accepted', 'submitted_at' => '2026-09-28 23:35:00']);
        $quotationItem = $quotation->items()->create(['pr_item_id' => $prItem->id, 'price_per_kg' => 2.5, 'amount' => '1250000.5']);
        $po = PurchaseOrder::create(['supplier_id' => $supplier->id, 'currency' => 'USD', 'exchange_rate_id' => $this->rate->id, 'po_number' => 'PO-'.$number, 'status' => 'active', 'created_by' => $this->purchasing->id, 'estimated_arrival' => $eta]);
        $po->quotations()->attach($quotation->id);
        $shipment = $this->shipments->createDraft($supplier, [
            'notes' => $number,
            'shipment_date' => $date,
            'estimated_arrival_date' => $eta,
            'items' => [['purchase_order_id' => $po->id, 'quotation_item_id' => $quotationItem->id, 'shipped_qty' => $quantity, 'actual_weight_kg' => $weight]],
        ]);
        if ($arrival !== null) {
            $shipment->forceFill(['actual_arrival_date' => $arrival])->save();
        }

        return $shipment->fresh(['items']);
    }
}

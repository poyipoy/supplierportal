<?php

namespace Tests\Feature\Procurement;

use App\Models\ExchangeRate;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The PO list sums per quotation and applies the rate once. The line-by-line subquery is the reference:
 * both must give the same rupiah total for every kind of PO the portal has ever stored.
 */
class PurchaseOrderTotalIdrTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $supplier;

    private Period $period;

    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purchasing = User::factory()->create(['role' => 'purchasing']);
        $this->supplier = User::factory()->create(['role' => 'supplier']);
        $this->period = Period::create(['name' => 'December 2026', 'month' => 12, 'year' => 2026, 'status' => 'open', 'created_by' => $this->purchasing->id]);
    }

    private function rate(string $currency, string $rate): ExchangeRate
    {
        return ExchangeRate::create(['currency' => $currency, 'rate_to_idr' => $rate, 'valid_from' => '2026-12-01', 'created_by' => $this->purchasing->id]);
    }

    /**
     * @param  list<array{currency: string, rate?: ?ExchangeRate, linked?: bool, deleted?: bool, lines: list<array<string, mixed>>}>  $quotations
     *                                                                                                                                             a line's `award` holds the ordered_* values; without it the line was not awarded
     */
    private function po(array $quotations, ?User $supplier = null): PurchaseOrder
    {
        $supplier ??= $this->supplier;
        $po = PurchaseOrder::create(['supplier_id' => $supplier->id, 'currency' => $quotations[0]['currency'], 'po_number' => 'PO/'.(++$this->number), 'status' => 'active', 'created_by' => $this->purchasing->id]);

        foreach ($quotations as $data) {
            $pr = PurchaseRequisition::create(['period_id' => $this->period->id, 'created_by' => $this->purchasing->id, 'pr_number' => 'PR/'.(++$this->number), 'status' => 'completed']);
            $quotation = Quotation::create(['pr_id' => $pr->id, 'supplier_id' => $supplier->id, 'exchange_rate_id' => ($data['rate'] ?? null)?->id, 'currency' => $data['currency'], 'status' => 'accepted', 'submitted_at' => now()]);

            foreach ($data['lines'] as $line) {
                $prItem = $pr->items()->create(['hs_code' => '7209.16.00', 'material_name' => 'S45C', 'quantity' => $line['quantity'] ?? 1, 'shape' => 'Flat', 'thickness' => 2, 'width' => 1000, 'length' => 2000, 'weight_needed' => $line['weight_needed'] ?? 100]);
                $item = $quotation->items()->create(['pr_item_id' => $prItem->id, 'price_per_kg' => $line['price_per_kg'] ?? null, 'amount' => $line['amount'] ?? 0, 'is_available' => $line['is_available'] ?? true, 'offered_weight_per_unit' => $line['offered_weight_per_unit'] ?? null]);
                if (isset($line['award'])) {
                    DB::table('pr_item_awards')->insert(['pr_id' => $pr->id, 'pr_item_id' => $prItem->id, 'quotation_id' => $quotation->id, 'quotation_item_id' => $item->id, 'supplier_id' => $supplier->id, 'purchase_order_id' => $po->id, 'awarded_by' => $this->purchasing->id, 'awarded_at' => now(), ...$line['award']]);
                }
            }
            if ($data['linked'] ?? true) {
                $po->quotations()->attach($quotation->id);
            }
            if ($data['deleted'] ?? false) {
                $quotation->delete();
            }
        }

        return $po;
    }

    public function test_totals_match_the_line_by_line_reference_for_every_kind_of_purchase_order(): void
    {
        $usd = $this->rate('USD', '16123.4567');
        $jpy = $this->rate('JPY', '105.3391');
        $zero = $this->rate('CNY', '0');
        $other = User::factory()->create(['role' => 'supplier']);

        $expected = [
            'without awards, every line counts' => [$this->po([['currency' => 'USD', 'rate' => $usd, 'lines' => [
                ['amount' => '100.1234'],
                ['amount' => '50.5555', 'is_available' => false],
                ['amount' => 0, 'price_per_kg' => '1.2345', 'weight_needed' => '33.3333', 'quantity' => 3],
            ]]]), '3604774.42182611'],
            'rupiah needs no rate' => [$this->po([['currency' => 'IDR', 'lines' => [['amount' => '2500000.5000']]]]), '2500000.5'],
            'frozen amounts, other lines of the quotation left out' => [$this->po([['currency' => 'USD', 'rate' => $usd, 'lines' => [
                ['amount' => '999.0000', 'award' => ['ordered_qty' => 2, 'ordered_amount' => '10.0001']],
                ['amount' => '777.0000'],
            ]]]), '161236.17934567'],
            'a selected quantity that is not frozen yet' => [$this->po([['currency' => 'USD', 'rate' => $usd, 'lines' => [
                ['price_per_kg' => '2.5000', 'offered_weight_per_unit' => '10.1234', 'award' => ['ordered_qty' => 3]],
                ['price_per_kg' => '1.1111', 'weight_needed' => '7.7777', 'award' => ['ordered_qty' => 2]],
            ]]]), '1502852.88789597'],
            'an award from before ordered quantities' => [$this->po([['currency' => 'JPY', 'rate' => $jpy, 'lines' => [
                ['amount' => '1234.5678', 'award' => []],
            ]]]), '130048.26094098'],
            'two currencies in one PO' => [$this->po([
                ['currency' => 'USD', 'rate' => $usd, 'lines' => [['award' => ['ordered_amount' => '1.0000']]]],
                ['currency' => 'IDR', 'lines' => [['award' => ['ordered_amount' => '0.2500']]]],
            ], $other), '16123.7067'],
            'one line without a rate hides the whole total' => [$this->po([
                ['currency' => 'USD', 'rate' => $usd, 'lines' => [['award' => ['ordered_amount' => '1.0000']]]],
                ['currency' => 'JPY', 'rate' => null, 'lines' => [['is_available' => false, 'award' => []]]],
            ]), null],
            'a rate of zero is no rate' => [$this->po([['currency' => 'CNY', 'rate' => $zero, 'lines' => [['amount' => '5.0000']]]]), null],
            'a deleted quotation does not count' => [$this->po([['currency' => 'USD', 'rate' => $usd, 'deleted' => true, 'lines' => [['amount' => '5.0000']]]]), '0'],
            'an award whose quotation is not on the PO does not count' => [$this->po([
                ['currency' => 'USD', 'rate' => $usd, 'linked' => false, 'lines' => [['award' => ['ordered_amount' => '9.0000']]]],
                ['currency' => 'USD', 'rate' => $usd, 'lines' => [['amount' => '5.0000']]],
            ]), '0'],
            'no quotation at all' => [PurchaseOrder::create(['supplier_id' => $this->supplier->id, 'currency' => 'USD', 'po_number' => 'PO/EMPTY', 'status' => 'active', 'created_by' => $this->purchasing->id]), '0'],
        ];

        $reference = PurchaseOrder::query()->select('id')->selectSub(PurchaseOrder::resolvedTotalIdrSubquery(), 'reference_total')->pluck('reference_total', 'id');
        $list = PurchaseOrder::query()->withResolvedTotalIdr()->get()->keyBy('id');
        $page = PurchaseOrder::query()->get();
        PurchaseOrder::hydrateResolvedTotalIdr($page);
        $page = $page->keyBy('id');

        foreach ($expected as $case => [$po, $total]) {
            $bySupplier = PurchaseOrder::query()->withResolvedTotalIdr($po->supplier_id)->findOrFail($po->id);
            foreach (['reference' => $reference[$po->id], 'list' => $list[$po->id]->resolved_total_idr, 'page' => $page[$po->id]->resolved_total_idr, 'supplier' => $bySupplier->resolved_total_idr] as $source => $value) {
                $total === null
                    ? $this->assertNull($value, "{$case} ({$source})")
                    : $this->assertSame(0, bccomp($total, (string) $value, 12), "{$case} ({$source}): expected {$total}, got {$value}");
            }
        }
    }

    public function test_a_supplier_total_reads_only_that_suppliers_purchase_orders(): void
    {
        $other = User::factory()->create(['role' => 'supplier']);
        $mine = $this->po([['currency' => 'IDR', 'lines' => [['amount' => '10.0000']]]]);
        $this->po([['currency' => 'IDR', 'lines' => [['award' => ['ordered_amount' => '20.0000']]]]], $other);
        $this->po([['currency' => 'IDR', 'lines' => [['amount' => '30.0000']]]], $other);

        $this->assertSame([$mine->id], PurchaseOrder::resolvedTotalIdrDerivedTable($this->supplier->id)->pluck('po_id')->all());
        $this->assertSame([$mine->id], PurchaseOrder::resolvedTotalIdrDerivedTable(poIds: [$mine->id])->pluck('po_id')->all());
        $this->assertCount(3, PurchaseOrder::resolvedTotalIdrDerivedTable()->get());
    }
}

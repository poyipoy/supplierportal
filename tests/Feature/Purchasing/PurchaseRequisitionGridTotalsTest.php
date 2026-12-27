<?php

namespace Tests\Feature\Purchasing;

use App\Models\Period;
use App\Models\PurchaseRequisition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PurchaseRequisitionGridTotalsTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private Period $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->period = Period::create([
            'name' => 'Dec 2026',
            'month' => 12,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
    }

    public function test_grid_totals_match_exact_decimal_sums_and_invalidate_on_pr_or_item_writes(): void
    {
        $prA = PurchaseRequisition::create([
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'PR/TOT/001',
            'status' => 'submitted',
        ]);
        $itemA = $prA->items()->create([
            'material_name' => 'SKD11',
            'quantity' => 3,
            'shape' => 'Flat',
            'thickness' => 10,
            'width' => 100,
            'length' => 200,
            'weight_needed' => '12.3456',
        ]);

        $prB = PurchaseRequisition::create([
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'PR/TOT/002',
            'status' => 'draft',
        ]);
        $prB->items()->create([
            'material_name' => 'S45C',
            'quantity' => 2,
            'shape' => 'Round',
            'd_outer' => 50,
            'length' => 300,
            'weight_needed' => '5.5001',
        ]);

        // 3 * 12.3456 + 2 * 5.5001 = 37.0368 + 11.0002 = 48.0370
        $first = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.requisitions.grid-data', ['page' => 1, 'per_page' => 25]))
            ->assertOk();

        $this->assertSame('2', $first->json('totals.item_count.raw'));
        $this->assertSame('48.0370', $first->json('totals.total_kg.raw'));

        // Warm call reuses versioned cache (0 pr_items aggregate queries).
        DB::enableQueryLog();
        try {
            $warm = $this->actingAs($this->purchasing)
                ->getJson(route('purchasing.requisitions.grid-data', ['page' => 1, 'per_page' => 25]))
                ->assertOk();
            $warmQueries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame('48.0370', $warm->json('totals.total_kg.raw'));
        $this->assertSame([], array_values(array_filter($warmQueries, static fn (string $sql): bool => str_contains($sql, 'as total_items'))));

        // Editing a PrItem invalidates the cache immediately.
        $itemA->update(['quantity' => 4]);
        // 4 * 12.3456 + 2 * 5.5001 = 49.3824 + 11.0002 = 60.3826
        $afterItemEdit = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.requisitions.grid-data', ['page' => 1, 'per_page' => 25]))
            ->assertOk();
        $this->assertSame('60.3826', $afterItemEdit->json('totals.total_kg.raw'));

        // Soft-deleting a PR excludes its items immediately.
        $prB->delete();
        $afterDelete = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.requisitions.grid-data', ['page' => 1, 'per_page' => 25]))
            ->assertOk();
        $this->assertSame('1', $afterDelete->json('totals.item_count.raw'));
        $this->assertSame('49.3824', $afterDelete->json('totals.total_kg.raw'));

        // Filtered query computes only matching rows.
        $filtered = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.requisitions.grid-data', ['page' => 1, 'per_page' => 25, 'status' => 'submitted']))
            ->assertOk();
        $this->assertSame('1', $filtered->json('totals.item_count.raw'));
        $this->assertSame('49.3824', $filtered->json('totals.total_kg.raw'));
    }
}

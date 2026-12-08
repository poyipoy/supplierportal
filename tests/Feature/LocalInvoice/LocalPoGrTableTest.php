<?php

namespace Tests\Feature\LocalInvoice;

use App\Models\LocalGoodsReceipt;
use App\Models\LocalInvoice;
use App\Models\LocalPurchaseOrder;
use App\Models\SupplierScope;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LocalPoGrTableTest extends TestCase
{
    use RefreshDatabase;

    private User $supplier;

    private LocalPurchaseOrder $po;

    protected function setUp(): void
    {
        parent::setUp();
        $this->supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::create(['supplier_id' => $this->supplier->id, 'scope' => 'local']);
        $this->po = LocalPurchaseOrder::create(['supplier_id' => $this->supplier->id, 'po_number' => 'TABLE-PO',
            'po_date' => '2026-10-01', 'total_amount' => '1000000.00', 'currency' => 'IDR', 'status' => 'OPEN']);
        foreach (range(1, 125) as $number) {
            LocalGoodsReceipt::create(['local_purchase_order_id' => $this->po->id, 'gr_number' => 'TABLE-GR-'.str_pad($number, 3, '0', STR_PAD_LEFT),
                'gr_date' => '2026-10-01', 'qty' => '1.000', 'uom' => 'pcs', 'description' => $number === 1 ? '<img src=x onerror=alert(1)>' : 'Material '.$number,
                'status' => $number === 125 ? 'CANCELLED' : 'AVAILABLE']);
        }
    }

    public static function audiences(): array
    {
        return [['finance', 'finance.local-procurement'], ['purchasing', 'purchasing.local-procurement'], ['supplier', 'local-supplier.purchase-orders']];
    }

    #[DataProvider('audiences')]
    public function test_paging_is_bounded_numbered_and_preserves_full_totals(string $role, string $prefix): void
    {
        $actor = $role === 'supplier' ? $this->supplier : User::factory()->create(['role' => $role, 'is_active' => true]);
        $url = route($prefix.'.goods-receipts.grid-data', $this->po);
        $first = $this->actingAs($actor)->getJson($url.'?page=1&per_page=25');
        $first->assertOk()
            ->assertJsonCount(25, 'data')
            ->assertJsonPath('pagination.from', 1)
            ->assertJsonPath('pagination.total', $role === 'supplier' ? 124 : 125);
        $second = $this->getJson($url.'?page=2&per_page=25');
        $second->assertOk()->assertJsonPath('pagination.from', 26)->assertJsonCount(25, 'data');
        $this->assertNotSame($first->json('data.0.cells.gr_number.raw'), $second->json('data.0.cells.gr_number.raw'));
        $last = $this->getJson($url.'?page=5&per_page=25');
        $last->assertOk()->assertJsonCount($role === 'supplier' ? 24 : 25, 'data');
        $this->get(route($prefix.'.show', $this->po))->assertOk()->assertSee('poGoodsReceiptsTable')
            ->assertViewHas('purchaseOrder', fn ($order) => (int) $order->active_gr_count === 124 && $order->goodsReceipts->count() === 25);
        $this->getJson($url.'?per_page=100')->assertOk()->assertJsonCount(100, 'data');
        // GridRequest defensively clamps out-of-range page sizes to the allowed [10,25,50,100] set.
        $this->getJson($url.'?per_page=-1')->assertOk()->assertJsonPath('pagination.per_page', 25);
        $this->getJson($url.'?per_page=101')->assertOk()->assertJsonPath('pagination.per_page', 25);
        if ($role === 'supplier') {
            $this->assertArrayNotHasKey('edit_data', $first->json('data.0.meta'));
            $this->getJson($url.'?status=CANCELLED')->assertUnprocessable();
        }
    }

    public function test_search_filter_order_and_output_escaping_are_server_controlled(): void
    {
        $actor = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $url = route('finance.local-procurement.goods-receipts.grid-data', $this->po);
        $searchRes = $this->actingAs($actor)->getJson($url.'?search=TABLE-GR-001')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('pagination.from', 1)
            ->assertJsonPath('data.0.cells.description.type', 'text')
            ->assertJsonPath('data.0.cells.description.formatted', '<img src=x onerror=alert(1)>');
        $this->assertStringNotContainsString('<img', $searchRes->getContent());
        $this->getJson($url.'?status=CANCELLED')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson($url.'?sort[0][col]=password&sort[0][dir]=asc')
            ->assertOk()
            ->assertJsonPath('pagination.total', 125);
        $this->getJson($url.'?search=not-found')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_financial_summary_uses_all_invoices_and_preserves_exact_money(): void
    {
        LocalInvoice::create(['supplier_id' => $this->supplier->id, 'submission_number' => 'GR-TABLE-SUBMISSION', 'invoice_number' => 'GR-TABLE-INVOICE',
            'invoice_date' => '2026-10-01', 'local_purchase_order_id' => $this->po->id, 'po_number' => $this->po->po_number,
            'po_source' => 'INTERNAL', 'invoice_amount' => '250000.00', 'tax_amount' => '0.00', 'status' => 'PAID',
            'payment_term_days_snapshot' => 30, 'revision_number' => 1, 'submitted_at' => now()]);
        foreach (['finance', 'purchasing'] as $role) {
            $actor = User::factory()->create(['role' => $role, 'is_active' => true]);
            $response = $this->actingAs($actor)->get(route($role.'.local-procurement.show', $this->po))->assertOk();
            $response->assertSee('250.000,00')->assertSee('750.000,00');
        }
    }

    public function test_edit_metadata_can_be_saved_unchanged_without_invalid_decimal_padding(): void
    {
        $actor = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $response = $this->actingAs($actor)->getJson(route('finance.local-procurement.goods-receipts.grid-data', $this->po).'?status=AVAILABLE')->assertOk();
        $edit = $response->json('data.0.meta.edit_data');
        $this->assertSame('1', $edit['qty']);
        $this->put($edit['update_url'], $edit)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(125, LocalGoodsReceipt::count());
    }

    public function test_po_and_role_isolation_and_raw_identifier_rejection(): void
    {
        $other = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::create(['supplier_id' => $other->id, 'scope' => 'local']);
        $this->actingAs($other)->getJson(route('local-supplier.purchase-orders.goods-receipts.grid-data', $this->po))->assertForbidden();
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true]);
        $this->actingAs($qc)->getJson(route('finance.local-procurement.goods-receipts.grid-data', $this->po))->assertForbidden();
        $this->actingAs($this->supplier)->getJson('/local-supplier/purchase-orders/'.$this->po->id.'/goods-receipts/grid-data')->assertNotFound();
        $empty = LocalPurchaseOrder::create(['supplier_id' => $this->supplier->id, 'po_number' => 'EMPTY-PO', 'po_date' => '2026-10-01',
            'total_amount' => '1.00', 'currency' => 'IDR', 'status' => 'OPEN']);
        $this->getJson(route('local-supplier.purchase-orders.goods-receipts.grid-data', $empty))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_add_gr_modal_uses_wide_scrollable_bootstrap_hierarchy_and_accessible_labels(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);

        $response = $this->actingAs($finance)->get(route('finance.local-procurement.show', $this->po));
        $response->assertOk();

        $html = $response->getContent();
        $modalStart = strpos($html, 'id="addGrModal"');
        $this->assertNotFalse($modalStart);
        $modalEnd = strpos($html, 'id="closePoModal"', $modalStart);
        $this->assertNotFalse($modalEnd);
        $modalHtml = substr($html, $modalStart - 40, $modalEnd - $modalStart + 40);

        $this->assertStringContainsString('local-po-gr-modal', $modalHtml);
        $this->assertStringContainsString('aria-labelledby="addGrModalTitle"', $modalHtml);
        $this->assertStringContainsString('id="addGrModalTitle"', $modalHtml);
        // .modal-content must be the direct flex child of .modal-dialog so Bootstrap preserves dialog width.
        $this->assertMatchesRegularExpression(
            '/<div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">\s*<div class="modal-content">\s*<form/s',
            $modalHtml
        );
        $this->assertStringContainsString('tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-3', $modalHtml);
        $this->assertStringContainsString('ui-calendar--sm', $modalHtml);
        $this->assertStringContainsString('for="add_gr_number"', $modalHtml);
        $this->assertStringContainsString('id="add_gr_number"', $modalHtml);
        $this->assertStringContainsString('for="add_gr_qty"', $modalHtml);
        $this->assertStringContainsString('id="add_gr_qty"', $modalHtml);
        $this->assertStringContainsString('for="gr_uom_new"', $modalHtml);
        $this->assertStringContainsString('for="add_gr_description"', $modalHtml);
        $this->assertStringContainsString('id="add_gr_description"', $modalHtml);
        $this->assertStringContainsString('for="add_gr_notes"', $modalHtml);
        $this->assertStringContainsString('id="add_gr_notes"', $modalHtml);
    }
}
